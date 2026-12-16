<?php

namespace Charcoal\Admin\Console\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Create the tables that Charcoal itself needs (admin users, permissions,
 * object routes, attachments…).
 *
 * The types come from the `admin/install-types` service, filled from the
 * admin config's `install_types` (see {@see \Charcoal\Admin\AdminModule::registerConsole()}).
 * Existing tables are not changed: use `db:sync` for that.
 */
class DbInstallCommand extends DbSyncCommand
{
    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('db:install')
            ->setDescription('Create the database tables that Charcoal needs (users, roles, routes, attachments…)');

        $this->addSyncOptions();

        $this->setHelp(<<<'EOF'
The <info>%command.name%</info> command creates the tables of the core Charcoal models
(admin users and roles, object routes, revisions, attachments…).
Existing tables are not changed: use <info>db:sync</info> to update them.

The types are listed in the admin config, under <comment>install_types</comment>
(a map of object type => true, or false to skip one).
EOF
        );
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return array<string, \Charcoal\Model\ModelInterface>|null
     */
    protected function getModels(InputInterface $input, OutputInterface $output): ?array
    {
        $container = $this->getContainer();
        $types     = isset($container['admin/install-types']) ? $container['admin/install-types'] : [];

        return $this->createModels($input, $types, $output);
    }

    /**
     * @param  InputInterface $input The console input.
     * @param  string         $type  The object type.
     * @return boolean
     */
    protected function canCreateTable(InputInterface $input, string $type): bool
    {
        return true;
    }

    /**
     * @param  InputInterface $input The console input.
     * @return boolean
     */
    protected function isCreateOnly(InputInterface $input): bool
    {
        return true;
    }
}
