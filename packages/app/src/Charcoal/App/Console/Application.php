<?php

namespace Charcoal\App\Console;

use Charcoal\App\AppConfig;
use Charcoal\App\AppContainer;
use Composer\InstalledVersions;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Application as BaseApplication;
use Symfony\Component\Console\Command\Command;

/**
 * Charcoal Console Application
 *
 * Boots the Charcoal config and container only when they are first needed,
 * the same way `bin/charcoal` does for legacy scripts.
 *
 * Commands are registered from:
 *
 * - the `console.commands` config key (merged from packages and the project);
 * - the `console/commands` container service, which service providers can extend.
 *
 * Both accept a list of class names, or a map of class names to booleans
 * (`false` disables a command). The service also accepts command instances.
 */
class Application extends BaseApplication
{
    public const NAME = 'Charcoal';

    /**
     * The project's base path.
     *
     * @var string
     */
    private $basePath;

    /**
     * @var AppConfig|null
     */
    private $appConfig;

    /**
     * @var AppContainer|null
     */
    private $container;

    /**
     * @param string $basePath The project's base path (the folder that holds `config/` and `vendor/`).
     */
    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\');

        parent::__construct(self::NAME, self::resolveVersion());
    }

    /**
     * @return string
     */
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    /**
     * Get the application config, loading it on first use.
     *
     * @throws RuntimeException If the config file does not exist.
     * @return AppConfig
     */
    public function getAppConfig(): AppConfig
    {
        if ($this->appConfig === null) {
            $this->appConfig = $this->createAppConfig();
        }

        return $this->appConfig;
    }

    /**
     * Get the application container, creating it on first use.
     *
     * @return AppContainer
     */
    public function getContainer(): AppContainer
    {
        if ($this->container === null) {
            $this->container = new AppContainer([
                'config' => $this->getAppConfig(),
            ]);
        }

        return $this->container;
    }

    /**
     * Adds the Charcoal commands to Symfony's default commands.
     *
     * Symfony calls this on first access to the command list,
     * which is when the container gets booted.
     *
     * @return Command[]
     */
    protected function getDefaultCommands(): array
    {
        return array_merge(parent::getDefaultCommands(), $this->resolveCommands());
    }

    /**
     * Load the config the same way `bin/charcoal` always has.
     *
     * @throws RuntimeException If the config file does not exist.
     * @return AppConfig
     */
    protected function createAppConfig(): AppConfig
    {
        $configFile = $this->basePath . '/config/config.php';
        if (!file_exists($configFile)) {
            throw new RuntimeException('Charcoal configuration file not found.');
        }

        $config = new AppConfig([
            'base_path' => $this->basePath,
        ]);
        $config->addFile($configFile);
        // The base path from the autoloader always wins, as before.
        $config->set('base_path', $this->basePath);

        // Run from the public directory, as before.
        // Some scripts rely on relative paths from the public directory.
        $publicPath = $config['public_path'];
        if (is_string($publicPath) && is_dir($publicPath)) {
            chdir($publicPath);
        }

        return $config;
    }

    /**
     * Collect the commands from the config and the container.
     *
     * @throws InvalidArgumentException If an entry is not a valid command.
     * @return Command[]
     */
    protected function resolveCommands(): array
    {
        $container = $this->getContainer();

        // The config comes last, so the project can disable any command.
        $entries = [];
        $this->collectEntries(($container['console/commands'] ?? []), $entries);
        $this->collectEntries(($container['config']['console.commands'] ?? []), $entries);

        $commands = [];
        foreach ($entries as $entry) {
            if (is_string($entry)) {
                if (!class_exists($entry)) {
                    throw new InvalidArgumentException(sprintf(
                        'Console command class "%s" not found.',
                        $entry
                    ));
                }

                $entry = new $entry();
            }

            if (!$entry instanceof Command) {
                throw new InvalidArgumentException(sprintf(
                    'Console command must be an instance of %s, received %s.',
                    Command::class,
                    is_object($entry) ? get_class($entry) : gettype($entry)
                ));
            }

            $commands[] = $entry;
        }

        return $commands;
    }

    /**
     * Add a list or a map of commands to the given list, without duplicates.
     *
     * - `[ 'App\\FooCommand' ]` adds the class.
     * - `[ 'App\\FooCommand' => true ]` adds the class.
     * - `[ 'App\\FooCommand' => false ]` removes the class.
     *
     * @param  mixed $entries The registered commands.
     * @param  array $list    The list to add to.
     * @return void
     */
    private function collectEntries($entries, array &$list): void
    {
        if (!is_iterable($entries)) {
            return;
        }

        foreach ($entries as $key => $value) {
            if (is_string($key)) {
                $class = ltrim($key, '\\');
                if ($value === false) {
                    unset($list[$class]);
                } else {
                    $list[$class] = $class;
                }
            } elseif (is_string($value)) {
                $class = ltrim($value, '\\');
                $list[$class] = $class;
            } elseif ($value instanceof Command) {
                $list[spl_object_hash($value)] = $value;
            } else {
                $list[] = $value;
            }
        }
    }

    /**
     * @return string
     */
    private static function resolveVersion(): string
    {
        if (!class_exists(InstalledVersions::class)) {
            return 'UNKNOWN';
        }

        foreach ([ 'charcoal/app', 'charcoal/charcoal' ] as $package) {
            try {
                if (InstalledVersions::isInstalled($package)) {
                    $version = InstalledVersions::getPrettyVersion($package);
                    if (is_string($version) && $version !== '') {
                        return $version;
                    }
                }
            } catch (\OutOfBoundsException $e) {
                continue;
            }
        }

        return 'UNKNOWN';
    }
}
