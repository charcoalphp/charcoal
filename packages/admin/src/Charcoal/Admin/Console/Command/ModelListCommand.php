<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Helper\Loader;
use Charcoal\Model\ModelInterface;
use Charcoal\Model\Service\ModelFinder;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * List the models (object types) found in the metadata.
 */
class ModelListCommand extends AbstractCommand
{
    private const ATTACHMENT_CLASS = 'Charcoal\\Attachment\\Object\\Attachment';

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('model:list')
            ->setDescription('List the model types found in the metadata')
            ->addArgument('filter', InputArgument::OPTIONAL, 'Only show the types that contain this text')
            ->addOption('database', null, InputOption::VALUE_NONE, 'Only show the models stored in a database table')
            ->addOption('existing', null, InputOption::VALUE_NONE, 'Only show the models whose table exists')
            ->addOption('all', 'a', InputOption::VALUE_NONE, 'Also show the package models the project does not use')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command lists the models found in the metadata
folders (<comment>metadata.paths</comment>), with their class and database table.

A type is a model when it has a metadata file of its own and the model factory
can create it. By default, only the models the project uses are listed: its own
models (with a metadata file outside <comment>vendor/</comment>), the package models whose table
exists, and the models named in the <comment>obj_type</comment> of those. Use <info>--all</info> to also list
the models of installed packages that the project does not use.

The <comment>Status</comment> column says whether the table exists; <info>db:sync</info> creates
the missing ones. Several types can share a table (all attachments use one).
Attachments are listed separately.

To list the objects of one type, use <info>object:list</info>.
EOF
            );
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var ModelFinder $finder */
        $finder = $this->getContainer()['model/finder'];

        $io     = $this->io($input, $output);
        $all    = (bool)$input->getOption('all');
        $models = $io->loader('Reading metadata', function (Loader $loader) use ($finder, $all): array {
            return $all ? $finder->models([ $loader, 'tick' ]) : $finder->projectModels([ $loader, 'tick' ]);
        });
        $skipped = $all ? 0 : (count($finder->models()) - count($models));
        if ($input->getOption('database')) {
            $models = array_filter($models, [ $finder, 'hasDatabaseSource' ]);
        }

        $filter = (string)$input->getArgument('filter');
        if ($filter !== '') {
            $models = array_filter($models, function ($type) use ($filter) {
                return (stripos($type, $filter) !== false);
            }, ARRAY_FILTER_USE_KEY);
        }

        $groups  = [ 'Models' => [], 'Attachments' => [] ];
        $missing = [];
        foreach ($models as $type => $model) {
            $source = $finder->databaseSource($model);
            $table  = $source ? $source->table() : null;
            $status = $this->tableStatus($finder, $model);

            if ($input->getOption('existing') && $status !== 'exists') {
                continue;
            }
            if ($status === 'missing') {
                $missing[$table] = true;
            }

            $group = is_a($model, self::ATTACHMENT_CLASS) ? 'Attachments' : 'Models';
            $groups[$group][] = [
                $type,
                get_class($model),
                ($table ?? '-'),
                $this->formatStatus($status),
            ];
        }

        $groups = array_filter($groups);
        if (empty($groups)) {
            $output->writeln('<comment>No models found.</comment>');
            $this->writeSkipped($output, $skipped);
            return self::SUCCESS;
        }

        foreach ($groups as $title => $rows) {
            $table = new Table($output);
            $table->setHeaderTitle(sprintf('%s (%d)', $title, count($rows)));
            $table->setHeaders([ 'Type', 'Class', 'Table', 'Status' ]);
            $table->setRows($rows);
            $table->render();
        }

        if ($missing) {
            $output->writeln(sprintf(
                '<comment>%d %s not created yet.</comment> Create one with <info>db:sync <type></info>.',
                count($missing),
                (count($missing) === 1 ? 'table is' : 'tables are')
            ));
        }
        $this->writeSkipped($output, $skipped);

        return self::SUCCESS;
    }

    /**
     * @param  OutputInterface $output  The console output.
     * @param  integer         $skipped The number of package models not shown.
     * @return void
     */
    private function writeSkipped(OutputInterface $output, int $skipped): void
    {
        if ($skipped > 0) {
            $output->writeln(sprintf(
                '<muted>%d package %s not used by the project %s not shown (use --all).</muted>',
                $skipped,
                ($skipped === 1 ? 'model' : 'models'),
                ($skipped === 1 ? 'is' : 'are')
            ));
        }
    }

    /**
     * @param  ModelFinder    $finder The model finder.
     * @param  ModelInterface $model  The model.
     * @return string "exists", "missing", "none" (no database table) or "unknown" (the database is not reachable).
     */
    private function tableStatus(ModelFinder $finder, ModelInterface $model): string
    {
        $source = $finder->databaseSource($model);
        if ($source === null) {
            return 'none';
        }

        try {
            return $source->tableExists() ? 'exists' : 'missing';
        } catch (Throwable $e) {
            return 'unknown';
        }
    }

    /**
     * @param  string $status A status from {@see self::tableStatus()}.
     * @return string
     */
    private function formatStatus(string $status): string
    {
        switch ($status) {
            case 'exists':
                return '<info>exists</info>';
            case 'missing':
                return '<comment>missing</comment>';
            case 'unknown':
                return '?';
        }

        return '-';
    }
}
