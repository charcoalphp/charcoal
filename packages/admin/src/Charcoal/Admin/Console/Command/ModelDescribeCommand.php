<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Style\CharcoalStyle;
use Charcoal\Model\ModelInterface;
use Charcoal\Model\Service\MetadataLoader;
use Charcoal\Model\Service\ModelFinder;
use Charcoal\Property\PropertyInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Show the merged metadata of a model: its properties, table and metadata files.
 */
class ModelDescribeCommand extends AbstractCommand
{
    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('model:describe')
            ->setDescription('Show the properties, table and metadata files of a model')
            ->addArgument('type', InputArgument::REQUIRED, 'The object type, for example charcoal/admin/user')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the description as JSON')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command shows a model as Charcoal sees it, after its
metadata files are merged: its class, database table, key, properties and the
metadata files it comes from.

For each property: its type (with the object type of <comment>object</comment> properties),
whether it is translated (<comment>l10n</comment>), required or multiple, and its columns.
Properties that are not stored have no column.

The files are listed in the order they are merged: a later file replaces the
values of an earlier one. Use <info>--json</info> for the column definitions.

To list the models, use <info>model:list</info>.
EOF
            );
    }

    /**
     * @param  CompletionInput       $input       The completion input.
     * @param  CompletionSuggestions $suggestions The suggestions.
     * @return void
     */
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('type')) {
            try {
                $suggestions->suggestValues($this->knownTypes($this->getModelFinder()));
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
        CharcoalStyle::registerStyles($output);

        $type   = (string)$input->getArgument('type');
        $finder = $this->getModelFinder();
        $model  = $finder->createModel($type);
        if ($model === null) {
            $this->writeError($output, sprintf('Unknown model type "%s".', $type));
            $this->writeSuggestions($output, $finder, $type);
            return 2;
        }

        $data = $this->describe($finder, $model, $type);

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode($data, (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
            return self::SUCCESS;
        }

        $this->writeSummary($output, $data);
        $this->writeProperties($output, $data['properties']);
        $this->writeFiles($output, $data['files']);

        return self::SUCCESS;
    }

    /**
     * @param  ModelFinder    $finder The model finder.
     * @param  ModelInterface $model  The model.
     * @param  string         $type   The type given by the user.
     * @return array<string, mixed>
     */
    private function describe(ModelFinder $finder, ModelInterface $model, string $type): array
    {
        $source      = $finder->databaseSource($model);
        $definitions = [];
        $table       = null;
        $tableStatus = null;
        if ($source !== null) {
            $table = $source->table();
            try {
                $definitions = $source->columnDefinitions();
                $tableStatus = $source->tableExists() ? 'exists' : 'missing';
            } catch (Throwable $e) {
                $tableStatus = 'unknown';
            }
        }

        $properties = [];
        foreach (array_keys($model->metadata()->properties()) as $ident) {
            $property = $model->property($ident);
            if ($property instanceof PropertyInterface) {
                $properties[] = $this->describeProperty($property, $definitions);
            }
        }

        return [
            'type'         => $type,
            'class'        => get_class($model),
            'key'          => $model->key(),
            'table'        => $table,
            'table_status' => $tableStatus,
            'properties'   => $properties,
            'files'        => $this->metadataFiles($model),
        ];
    }

    /**
     * @param  PropertyInterface     $property    The property.
     * @param  array<string, string> $definitions Column name => SQL definition.
     * @return array<string, mixed>
     */
    private function describeProperty(PropertyInterface $property, array $definitions): array
    {
        $columns = [];
        if ($property['active'] && $property['storable'] && method_exists($property, 'fieldNames')) {
            foreach ($property->fieldNames() as $column) {
                $columns[$column] = ($definitions[$column] ?? null);
            }
        }

        return [
            'ident'    => strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $property->ident())),
            'type'     => $property->type(),
            'obj_type' => (method_exists($property, 'getObjType') ? $property->getObjType() : null),
            'l10n'     => (bool)$property->getL10n(),
            'required' => (bool)$property->getRequired(),
            'multiple' => (bool)$property->getMultiple(),
            'active'   => (bool)$property['active'],
            'storable' => (bool)$property['storable'],
            'columns'  => $columns,
        ];
    }

    /**
     * @param  ModelInterface $model The model.
     * @return array<int, array{key: string, file: string}> Paths relative to the base path.
     */
    private function metadataFiles(ModelInterface $model): array
    {
        $container = $this->getContainer();
        if (!isset($container['metadata/loader'])) {
            return [];
        }

        /** @var MetadataLoader $loader */
        $loader   = $container['metadata/loader'];
        $basePath = rtrim($this->getBasePath(), '/\\') . DIRECTORY_SEPARATOR;
        $realBase = realpath($basePath);

        $files = [];
        foreach ($loader->metadataFiles((string)$model->metadataIdent()) as $file) {
            $path = (string)(realpath($file['file']) ?: $file['file']);
            foreach (array_filter([ $basePath, ($realBase ? $realBase . DIRECTORY_SEPARATOR : null) ]) as $base) {
                if (strpos($path, $base) === 0) {
                    $path = substr($path, strlen($base));
                    break;
                }
            }

            $files[] = [ 'key' => $file['key'], 'file' => $path ];
        }

        return $files;
    }

    /**
     * @param  OutputInterface      $output The console output.
     * @param  array<string, mixed> $data   The description.
     * @return void
     */
    private function writeSummary(OutputInterface $output, array $data): void
    {
        $status = [
            'exists'  => '<info>exists</info>',
            'missing' => '<comment>missing</comment>, create it with <info>db:sync ' . $data['type'] . '</info>',
            'unknown' => '<comment>database not reachable</comment>',
        ];

        $output->writeln(sprintf('<flame>%s</>', $data['type']));
        $output->writeln(sprintf('  Class  %s', $data['class']));
        $output->writeln(sprintf(
            '  Table  %s',
            ($data['table'] === null)
                ? '<muted>none (not stored in a database table)</muted>'
                : sprintf('%s (%s)', $data['table'], ($status[$data['table_status']] ?? '?'))
        ));
        $output->writeln(sprintf('  Key    %s', $data['key']));
        $output->writeln('');
    }

    /**
     * @param  OutputInterface            $output     The console output.
     * @param  array<int, array<string, mixed>> $properties The properties.
     * @return void
     */
    private function writeProperties(OutputInterface $output, array $properties): void
    {
        $table = new Table($output);
        $table->setHeaderTitle(sprintf('Properties (%d)', count($properties)));
        $table->setHeaders([ 'Property', 'Type', 'L10n', 'Required', 'Multiple', 'Columns' ]);

        foreach ($properties as $property) {
            $type = $property['type'];
            if ($property['obj_type']) {
                $type .= sprintf(' <muted>(%s)</muted>', $property['obj_type']);
            }
            if (!$property['active']) {
                $type .= ' <comment>inactive</comment>';
            }

            $table->addRow([
                $property['ident'],
                $type,
                ($property['l10n'] ? 'yes' : ''),
                ($property['required'] ? 'yes' : ''),
                ($property['multiple'] ? 'yes' : ''),
                ($property['columns'] ? implode("\n", array_keys($property['columns'])) : '<muted>-</muted>'),
            ]);
        }

        $table->render();
    }

    /**
     * @param  OutputInterface                         $output The console output.
     * @param  array<int, array{key: string, file: string}> $files  The metadata files.
     * @return void
     */
    private function writeFiles(OutputInterface $output, array $files): void
    {
        if (empty($files)) {
            return;
        }

        $output->writeln('');
        $output->writeln('Metadata files, in the order they are merged:');
        foreach ($files as $i => $file) {
            $output->writeln(sprintf('  %d. %s', ($i + 1), $file['file']));
        }
    }

    /**
     * Suggest the known types that contain the given text.
     *
     * @param  OutputInterface $output The console output.
     * @param  ModelFinder     $finder The model finder.
     * @param  string          $type   The type given by the user.
     * @return void
     */
    private function writeSuggestions(OutputInterface $output, ModelFinder $finder, string $type): void
    {
        $needle  = (string)preg_replace('#^.*/#', '', $type);
        $matches = array_filter($this->knownTypes($finder), function ($known) use ($needle) {
            return ($needle !== '' && stripos($known, $needle) !== false);
        });
        if (empty($matches)) {
            return;
        }

        $output->writeln('Did you mean one of these?');
        foreach (array_slice($matches, 0, 10) as $match) {
            $output->writeln('  ' . $match);
        }
    }

    /**
     * The metadata types, without the admin metadata (`admin/…`), which are not models.
     *
     * @param  ModelFinder $finder The model finder.
     * @return string[]
     */
    private function knownTypes(ModelFinder $finder): array
    {
        return array_values(array_filter($finder->metadataTypes(), function ($type) {
            return (strpos($type, 'admin/') !== 0);
        }));
    }

    /**
     * @return ModelFinder
     */
    private function getModelFinder(): ModelFinder
    {
        return $this->getContainer()['model/finder'];
    }
}
