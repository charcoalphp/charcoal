<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Helper\Loader;
use Charcoal\App\Console\Helper\Progress;
use Charcoal\Model\ModelInterface;
use Charcoal\Model\Service\ModelFinder;
use Charcoal\Source\DatabaseSource;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Create or update the database tables of models from their metadata.
 *
 * Existing tables: only the columns that differ from the metadata are added
 * or changed ({@see DatabaseSource::tableDiff()}). Columns are never removed.
 *
 * Missing tables are created for the types named on the command line, or,
 * without any, for the types with a metadata file in the project (not under
 * `vendor/`). The tables of package models the project does not use are not
 * created: `db:install` creates the ones Charcoal needs.
 *
 * Types that share a table (for example attachments) are synced together.
 * A column is skipped when:
 *
 * - the change can lose data (a smaller type, or NOT NULL), unless `--force` is set;
 * - the types that share the table define it differently.
 */
class DbSyncCommand extends AbstractCommand
{
    /**
     * @var array<string, integer> Counts by result.
     */
    private $counts = [];

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('db:sync')
            ->setDescription('Create or update the database tables of models from their metadata')
            ->addArgument(
                'types',
                (InputArgument::OPTIONAL | InputArgument::IS_ARRAY),
                'Object types to sync (default: every model with a database table, see model:list --database)'
            )
            ->addOption('create-only', null, InputOption::VALUE_NONE, 'Only create the missing tables')
            ->addOption(
                'force',
                null,
                InputOption::VALUE_NONE,
                'Also make the changes that can lose data (smaller types, NOT NULL)'
            );

        $this->addSyncOptions();

        $this->setHelp(<<<'EOF'
The <info>%command.name%</info> command adds or changes the columns that differ from
the metadata (type, NULL, default value), and creates the missing tables.
Columns are never removed.

Without types, every model with a database table is checked, but missing tables
are only created for the types with a metadata file in the project (not under
<comment>vendor/</comment>). Name a package type to create its table, or use <info>db:install</info>.

Changes that can lose data (a smaller type such as <comment>mediumtext</comment> to <comment>text</comment>,
or a column that no longer allows NULL) are skipped unless <info>--force</info> is set.
Types that share a table (attachments, for example) are synced together; a column
that they define differently is skipped.

  <info>%command.full_name% --dry-run</info>
  <info>%command.full_name% app/object/news app/object/event</info>
  <info>%command.full_name% --sql</info>
EOF
        );
    }

    /**
     * @return void
     */
    protected function addSyncOptions(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the changes without making them')
            ->addOption('sql', null, InputOption::VALUE_NONE, 'Show the SQL statements');
    }

    /**
     * @param  CompletionInput       $input       The completion input.
     * @param  CompletionSuggestions $suggestions The suggestions to fill.
     * @return void
     */
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('types')) {
            try {
                $finder = $this->getModelFinder();
                $types  = array_keys($finder->databaseModels());

                // Models cannot be created without their services (for example, the
                // database is only reachable inside the project's container), so
                // suggest every metadata type instead.
                if (!$types) {
                    $types = array_values(array_filter($finder->metadataTypes(), function ($type) {
                        return (strpos($type, 'admin/') !== 0);
                    }));
                }

                $suggestions->suggestValues($types);
            } catch (Throwable $e) {
                // No suggestions if the project cannot be loaded.
            }
        }
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $models = $this->getModels($input, $output);
        if ($models === null) {
            return self::INVALID;
        }

        if (empty($models)) {
            $this->writeError($output, 'No models with a database table were found.');
            return self::FAILURE;
        }

        $options = [
            'dry_run'     => (bool)$input->getOption('dry-run'),
            'sql'         => (bool)$input->getOption('sql'),
            'create_only' => $this->isCreateOnly($input),
            'force'       => ($input->hasOption('force') && $input->getOption('force')),
        ];

        if ($options['dry_run']) {
            $output->writeln('<comment>Dry run: no changes will be made.</comment>');
            $output->writeln('');
        }

        $this->counts = [
            'created'   => 0,
            'updated'   => 0,
            'unchanged' => 0,
            'missing'   => 0,
            'skipped'   => 0,
            'failed'    => 0,
        ];

        $finder = $this->getModelFinder();
        $tables = [];
        foreach ($models as $type => $model) {
            $source = $finder->databaseSource($model);
            $tables[$source->table()][$type] = $source;
        }

        $sync = function (Progress $progress) use ($input, $output, $tables, $options): void {
            foreach ($tables as $table => $sources) {
                $progress->setDetail((string)$table);
                // The table's own output starts on a clean line.
                $progress->clear();

                $this->startTimer();
                $options['create'] = false;
                foreach (array_keys($sources) as $type) {
                    if ($this->canCreateTable($input, $type)) {
                        $options['create'] = true;
                        break;
                    }
                }

                try {
                    $this->syncTable($table, $sources, $output, $options);
                } catch (Throwable $e) {
                    $this->counts['failed']++;
                    $this->writeError($output, sprintf('Failed to sync table %s: %s', $table, $e->getMessage()));
                }

                $progress->advance();
            }
        };
        $this->io($input, $output)->progress('Syncing tables', count($tables), $sync);

        $output->writeln('');
        $output->writeln($this->summary($options['dry_run']));

        return ($this->counts['failed'] > 0) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Get the models to sync, keyed by type.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return array<string, ModelInterface>|null NULL if a type is invalid (the error is written).
     */
    protected function getModels(InputInterface $input, OutputInterface $output): ?array
    {
        $types = (array)$input->getArgument('types');
        if (empty($types)) {
            return array_filter($this->readModels($input, $output), [ $this->getModelFinder(), 'hasDatabaseSource' ]);
        }

        return $this->createModels($input, $types, $output);
    }

    /**
     * Read every model in the metadata, with a loader shown while it runs.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return array<string, ModelInterface>
     */
    protected function readModels(InputInterface $input, OutputInterface $output): array
    {
        $finder = $this->getModelFinder();

        return $this->io($input, $output)->loader('Reading metadata', function (Loader $loader) use ($finder): array {
            return $finder->models([ $loader, 'tick' ]);
        });
    }

    /**
     * Create the models of the given types.
     *
     * @param  InputInterface  $input  The console input.
     * @param  string[]        $types  Object types.
     * @param  OutputInterface $output The console output.
     * @return array<string, ModelInterface>|null NULL if a type is invalid (the error is written).
     */
    protected function createModels(InputInterface $input, array $types, OutputInterface $output): ?array
    {
        $finder = $this->getModelFinder();
        $found  = $this->readModels($input, $output);

        $models = [];
        $valid  = true;
        foreach ($types as $type) {
            $model = ($found[$type] ?? $finder->createModel($type));
            if ($model === null) {
                $this->writeError($output, sprintf('Unknown object type "%s".', $type));
                $valid = false;
            } elseif (!$finder->hasDatabaseSource($model)) {
                $this->writeError($output, sprintf('"%s" is not stored in a database table.', $type));
                $valid = false;
            } else {
                $models[$type] = $model;
            }
        }

        return $valid ? $models : null;
    }

    /**
     * Whether a missing table can be created for a type.
     *
     * @param  InputInterface $input The console input.
     * @param  string         $type  The object type.
     * @return boolean TRUE for the types named on the command line, or the project's types.
     */
    protected function canCreateTable(InputInterface $input, string $type): bool
    {
        if (!empty($input->getArgument('types'))) {
            return true;
        }

        return $this->getModelFinder()->isProjectType($type);
    }

    /**
     * @param  InputInterface $input The console input.
     * @return boolean
     */
    protected function isCreateOnly(InputInterface $input): bool
    {
        return (bool)$input->getOption('create-only');
    }

    /**
     * @return ModelFinder
     */
    protected function getModelFinder(): ModelFinder
    {
        return $this->getContainer()['model/finder'];
    }

    /**
     * Sync one table, for every type stored in it.
     *
     * @param  string                         $table   The table name.
     * @param  array<string, DatabaseSource>  $sources The sources of the types stored in the table, by type.
     * @param  OutputInterface                $output  The console output.
     * @param  array<string, boolean>         $options The `dry_run`, `sql`, `create_only`, `force`
     *     and `create` options.
     * @return void
     */
    private function syncTable(string $table, array $sources, OutputInterface $output, array $options): void
    {
        $title = sprintf('table <comment>%s</comment> (%s)', $table, $this->typesLabel(array_keys($sources), $output));
        $first = reset($sources);

        $created = false;
        if (!$first->tableExists() && !$options['create']) {
            $output->writeln('Missing (package type, not created): ' . $title, OutputInterface::VERBOSITY_VERBOSE);
            $this->counts['missing']++;
            return;
        } elseif (!$first->tableExists()) {
            $output->writeln('<info>Create</info> ' . $title);
            if ($options['sql']) {
                $output->writeln($first->createTableSql());
            }

            $this->counts['created']++;
            if ($options['dry_run']) {
                return;
            }

            $first->createTable();
            $created = true;
            if (count($sources) === 1) {
                $this->writeDone($output);
                return;
            }
        } elseif ($options['create_only']) {
            $output->writeln('Exists: ' . $title, OutputInterface::VERBOSITY_VERBOSE);
            $this->counts['unchanged']++;
            return;
        }

        // A new table only gets the columns of the other types that share it.
        $onlyMissing = ($created && $options['create_only']);

        [ $rows, $owners ] = $this->collectChanges($sources, $onlyMissing, $options['force']);
        if (empty($rows)) {
            if ($created) {
                $this->writeDone($output);
            } else {
                $output->writeln('Up to date: ' . $title, OutputInterface::VERBOSITY_VERBOSE);
                $this->counts['unchanged']++;
            }
            return;
        }

        if (!$created) {
            $output->writeln((empty($owners) ? '<comment>Not updated</comment> ' : '<info>Update</info> ') . $title);
        }

        $changes = new Table($output);
        $changes->setHeaders([ 'Column', 'Change', 'Current', 'Metadata', '' ]);
        foreach ($rows as $row) {
            $changes->addRow([
                $row['column'],
                ($row['aspect'] === 'column') ? 'missing' : $row['aspect'],
                ($row['old'] ?? '-'),
                ($row['new'] ?? '-'),
                $row['note'],
            ]);
        }
        $changes->render();

        foreach ($rows as $row) {
            if (isset($row['conflict'])) {
                $output->writeln(sprintf('  <comment>%s</comment> is defined differently by:', $row['column']));
                foreach ($row['conflict'] as $definition => $types) {
                    $output->writeln(sprintf('    %s: %s', $definition, $this->typesLabel($types, $output)));
                }
            }
        }

        $skipped = count(array_filter($rows, function (array $row) {
            return ($row['note'] !== '');
        }));
        $this->counts['skipped'] += $skipped;

        if (empty($owners)) {
            if (!$created) {
                $this->counts['unchanged']++;
            }
            return;
        }

        if ($options['sql']) {
            foreach ($owners as $type => $columns) {
                foreach ($sources[$type]->alterTableQueries($columns) as $query) {
                    $output->writeln($query . ';');
                }
            }
        }

        if (!$created) {
            $this->counts['updated']++;
        }

        if (!$options['dry_run']) {
            foreach ($owners as $type => $columns) {
                $sources[$type]->alterTable($columns);
            }
            $this->writeDone($output);
        }
    }

    /**
     * Compare the table with the metadata of each type stored in it.
     *
     * @param  array<string, DatabaseSource> $sources     The sources, by type.
     * @param  boolean                       $onlyMissing Only add missing columns.
     * @param  boolean                       $force       Also apply unsafe changes.
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, string[]>}
     *     The changes to show (with a `note` when skipped), and the columns to apply, by type.
     */
    private function collectChanges(array $sources, bool $onlyMissing, bool $force): array
    {
        $rows        = [];
        $columnOwner = [];
        $definitions = [];
        foreach ($sources as $type => $source) {
            foreach ($source->columnDefinitions() as $column => $definition) {
                $definitions[$column][$definition][] = $type;
            }

            foreach ($source->tableDiff() as $row) {
                if ($onlyMissing && $row['aspect'] !== 'column') {
                    continue;
                }

                $column = $row['column'];
                if (!isset($columnOwner[$column])) {
                    $columnOwner[$column] = $type;
                }

                // Keep the rows of the type that owns the column (the others are the same, or a conflict).
                if ($columnOwner[$column] === $type) {
                    $rows[] = $row;
                }
            }
        }

        $owners = [];
        foreach ($rows as $i => $row) {
            $column = $row['column'];

            $rows[$i]['note'] = '';
            if (count(($definitions[$column] ?? [])) > 1) {
                $rows[$i]['note']     = 'skipped: types differ';
                $rows[$i]['conflict'] = $definitions[$column];
            } elseif (!$row['safe'] && !$force) {
                $rows[$i]['note'] = 'skipped: can lose data (--force)';
            }
        }

        // A column is applied only if none of its changes is skipped.
        $skippedColumns = [];
        foreach ($rows as $row) {
            if ($row['note'] !== '') {
                $skippedColumns[$row['column']] = true;
            }
        }
        foreach ($rows as $row) {
            $column = $row['column'];
            if (!isset($skippedColumns[$column])) {
                $owners[$columnOwner[$column]][$column] = $column;
            }
        }

        // Only show conflict details once per column.
        $seen = [];
        foreach ($rows as $i => $row) {
            if (isset($row['conflict'])) {
                if (isset($seen[$row['column']])) {
                    unset($rows[$i]['conflict']);
                }
                $seen[$row['column']] = true;
            }
        }

        return [ $rows, array_map('array_values', $owners) ];
    }

    /**
     * @param  string[]        $types  Object types.
     * @param  OutputInterface $output The console output.
     * @return string The type, or the first type and the number of others (all of them with -v).
     */
    private function typesLabel(array $types, OutputInterface $output): string
    {
        if (count($types) === 1 || $output->isVerbose()) {
            return implode(', ', $types);
        }

        $others = (count($types) - 1);

        return sprintf('%s and %d other %s', reset($types), $others, ($others === 1) ? 'type' : 'types');
    }

    /**
     * @param  OutputInterface $output The console output.
     * @return void
     */
    private function writeDone(OutputInterface $output): void
    {
        $output->writeln(sprintf('  Done in %s', $this->formatElapsedTime()), OutputInterface::VERBOSITY_VERBOSE);
    }

    /**
     * @param  boolean $dryRun Whether nothing was changed.
     * @return string
     */
    private function summary(bool $dryRun): string
    {
        $tables = function (int $count): string {
            return sprintf('%d %s', $count, ($count === 1) ? 'table' : 'tables');
        };

        $parts = [
            sprintf('%s %s', ($dryRun ? 'To create:' : 'Created:'), $tables($this->counts['created'])),
            sprintf('%s %s', ($dryRun ? 'to update:' : 'updated:'), $tables($this->counts['updated'])),
            sprintf('unchanged: %s', $tables($this->counts['unchanged'])),
        ];

        if ($this->counts['missing'] > 0) {
            $parts[] = sprintf('not created: %s (package types, see -v)', $tables($this->counts['missing']));
        }

        if ($this->counts['skipped'] > 0) {
            $parts[] = sprintf('<comment>skipped changes: %d</comment>', $this->counts['skipped']);
        }

        if ($this->counts['failed'] > 0) {
            $parts[] = sprintf('<error>failed: %d</error>', $this->counts['failed']);
        }

        return implode(', ', $parts) . '.';
    }

    /**
     * @return boolean
     */
    protected function showsClosingLine(): bool
    {
        return true;
    }
}
