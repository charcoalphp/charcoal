<?php

namespace Charcoal\App\Console\Command;

use Charcoal\App\Console\Application;
use Composer\InstalledVersions;
use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Show information about the project: versions, paths, database, cache, modules and metadata.
 */
class AboutCommand extends AbstractCommand
{
    private const SECTION_TITLES = [
        'php' => 'PHP',
    ];

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('about')
            ->setDescription('Show information about the project')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the information as JSON')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command shows the PHP and Charcoal versions, the project
paths, the database (and whether it can connect), the cache, the modules and
the metadata paths.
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
        $sections = $this->collect();

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode(
                $sections,
                (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ));
            return self::SUCCESS;
        }

        $application = $this->getApplication();
        if ($application instanceof Application) {
            $header = $application->getHeader($output);
            if ($header !== null) {
                $output->writeln([ '', $header, '' ]);
            }
        }

        $rows = [];
        foreach ($sections as $section => $values) {
            if ($rows) {
                $rows[] = new TableSeparator();
            }
            $rows[] = [ sprintf('<info>%s</info>', (self::SECTION_TITLES[$section] ?? ucfirst($section))) ];
            $rows[] = new TableSeparator();
            foreach ($values as $label => $value) {
                $rows[] = [ $label, $this->formatValue($value) ];
            }
        }

        $this->io($input, $output)->table([], $rows);

        return self::SUCCESS;
    }

    /**
     * Collect the information, by section.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function collect(): array
    {
        $config = $this->getAppConfig();

        $application = $this->getApplication();

        return [
            'charcoal' => [
                'Version'      => ($application ? $application->getVersion() : $this->packageVersion('charcoal/app')),
                'Project name' => ((string)$config['project_name'] ?: null),
                'Dev mode'     => (bool)$config['dev_mode'],
                'Base URL'     => (isset($config['base_url']) ? (string)$config['base_url'] : null),
                'Timezone'     => (string)$config['timezone'],
            ],
            'php' => [
                'Version'    => PHP_VERSION,
                'SAPI'       => PHP_SAPI,
                'Extensions' => $this->extensions([ 'pdo_mysql', 'pdo_sqlite', 'intl', 'mbstring', 'gd', 'imagick' ]),
            ],
            'paths' => [
                'Base path'   => $this->getBasePath(),
                'Public path' => $this->getPublicPath(),
                'Cache path'  => (isset($config['cache_path']) ? (string)$config['cache_path'] : null),
                'Logs path'   => (isset($config['logs_path']) ? (string)$config['logs_path'] : null),
            ],
            'database' => $this->databaseInfo(),
            'cache'    => $this->cacheInfo(),
            'modules'  => [
                'Modules' => array_keys((array)$config['modules']),
            ],
            'metadata' => [
                'Paths' => $this->metadataPaths(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseInfo(): array
    {
        $config = $this->getAppConfig();
        $ident  = (string)($config['default_database'] ?? 'default');
        $dbs    = (array)($config['databases'] ?? []);

        if (!isset($dbs[$ident])) {
            return [
                'Default' => $ident,
                'Status'  => 'not configured',
            ];
        }

        // The database config service fills in the defaults (for example `type`: mysql).
        try {
            $db = $this->getContainer()['database/config'];
        } catch (Throwable $e) {
            $db = $dbs[$ident];
        }

        try {
            $this->getDatabase()->query('SELECT 1');
            $status = 'connected';
        } catch (Throwable $e) {
            $status = sprintf('not connected (%s)', $e->getMessage());
        }

        return [
            'Default'  => $ident,
            'Driver'   => ($db['type'] ?? null),
            'Host'     => ($db['hostname'] ?? null),
            'Database' => ($db['database'] ?? null),
            'Status'   => $status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cacheInfo(): array
    {
        $container = $this->getContainer();

        try {
            $cacheConfig = $container['cache/config'];
            $active      = (bool)$cacheConfig['active'];
            $types       = (array)$cacheConfig['types'];
        } catch (Throwable $e) {
            return [ 'Status' => sprintf('not available (%s)', $e->getMessage()) ];
        }

        $driver = null;
        if ($active) {
            try {
                $class  = get_class($container['cache/driver']);
                $driver = substr((string)strrchr('\\' . $class, '\\'), 1);
            } catch (Throwable $e) {
                $driver = sprintf('not available (%s)', $e->getMessage());
            }
        }

        return [
            'Active' => $active,
            'Types'  => $types,
            'Driver' => $driver,
        ];
    }

    /**
     * @return string[]
     */
    private function metadataPaths(): array
    {
        $container = $this->getContainer();

        try {
            if (isset($container['metadata/config'])) {
                return array_values((array)$container['metadata/config']['paths']);
            }
        } catch (Throwable $e) {
            // Fall back to the app config.
        }

        return array_values((array)($this->getAppConfig()['metadata.paths'] ?? []));
    }

    /**
     * @param  string[] $names Extension names.
     * @return string[] The ones that are loaded.
     */
    private function extensions(array $names): array
    {
        return array_values(array_filter($names, 'extension_loaded'));
    }

    /**
     * @param  string $package A Composer package name.
     * @return string|null
     */
    private function packageVersion(string $package): ?string
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled($package)) {
            return null;
        }

        return InstalledVersions::getPrettyVersion($package);
    }

    /**
     * @param  mixed $value A value to show.
     * @return string
     */
    private function formatValue($value): string
    {
        if ($value === null || $value === [] || $value === '') {
            return '<muted>-</muted>';
        }

        if (is_bool($value)) {
            return $value ? '<info>yes</info>' : 'no';
        }

        if (is_array($value)) {
            // One per line, so long lists (metadata paths) keep the table narrow.
            return implode("\n", array_map('strval', $value));
        }

        if (is_string($value) && strpos($value, 'not ') === 0) {
            return sprintf('<comment>%s</comment>', $value);
        }

        if ($value === 'connected') {
            return '<info>connected</info>';
        }

        return (string)$value;
    }
}
