<?php

namespace Charcoal\App\Console;

use Charcoal\App\App;
use Charcoal\App\AppConfig;
use Charcoal\App\AppContainer;
use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Command\ScriptProxyCommand;
use Charcoal\App\Console\Script\ClimateDefinitionMapper;
use Charcoal\App\Console\Script\ScriptDefinition;
use Charcoal\App\Console\Style\CharcoalStyle;
use Charcoal\App\Console\Style\Header;
use Charcoal\App\Module\ConsoleModuleInterface;
use Charcoal\App\Script\AbstractScript;
use Composer\InstalledVersions;
use InvalidArgumentException;
use League\CLImate\CLImate;
use ReflectionMethod;
use RuntimeException;
use Slim\Http\Environment as SlimEnvironment;
use Symfony\Component\Console\Application as BaseApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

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
 *
 * Legacy scripts (`routes.scripts`, collected in the `console/scripts` service)
 * are added as {@see ScriptProxyCommand} commands, unless a command already
 * uses their name or route.
 *
 * Modules that implement {@see ConsoleModuleInterface} can add to both services.
 *
 * A script's arguments are read only when its definition is needed (help,
 * `list --format=json`, completion), in a separate container, so reading them
 * does not change the container the script runs with.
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
     * The container used to create scripts to read their arguments.
     *
     * @var AppContainer|null
     */
    private $definitionContainer;

    /**
     * The script setups already run (see `console/script-setups`).
     *
     * @var array<string, true>
     */
    private $scriptSetupsDone = [];

    /**
     * @var ClimateDefinitionMapper|null
     */
    private $definitionMapper;

    /**
     * The output of the current run (see {@see self::configureIO()}).
     *
     * @var OutputInterface|null
     */
    private $runOutput;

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
     * Read a script's arguments and convert them to a Symfony definition.
     *
     * The script is created with the route's `controller` (or `ident`), through
     * `script/factory`, in a separate container (see {@see self::getDefinitionContainer()})
     * with its own CLImate instance. Its arguments are read after `init()`.
     *
     * @param  ScriptProxyCommand $command The script's command.
     * @return ScriptDefinition|null NULL if the script could not be created or read.
     */
    public function loadScriptDefinition(ScriptProxyCommand $command): ?ScriptDefinition
    {
        try {
            $arguments = $this->readScriptArguments($command->getScriptRoute(), $command->getScriptConfig());
            if ($arguments === null) {
                return null;
            }

            return $this->getDefinitionMapper()->map($arguments);
        } catch (Throwable $e) {
            // The help must never fail because of a script.
            return null;
        }
    }

    /**
     * Create the script and read its arguments.
     *
     * @param  string             $route  The script route.
     * @param  array|\ArrayAccess $config The script's route config.
     * @return array|null The CLImate arguments, or NULL if there are none to read.
     */
    protected function readScriptArguments(string $route, $config): ?array
    {
        if (isset($config['controller']) && is_string($config['controller'])) {
            $controller = $config['controller'];
        } elseif (isset($config['ident']) && is_string($config['ident'])) {
            $controller = $config['ident'];
        } else {
            return null;
        }

        $container = $this->getDefinitionContainer();
        $this->runScriptSetups($route, $container);

        // Same arguments as `script/factory`, with a CLImate instance of its own.
        $factory = $container['script/factory'];
        $args = $factory->arguments();
        $args[0]['climate'] = new CLImate();

        $script = $factory->create($controller, $args);

        if ($script instanceof AbstractScript) {
            // `init()` sets the arguments (and some scripts add more there).
            $init = new ReflectionMethod($script, 'init');
            $init->setAccessible(true);
            $init->invoke($script);

            return (array)$script->arguments();
        }

        if (method_exists($script, 'defaultArguments')) {
            return (array)$script->defaultArguments();
        }

        return null;
    }

    /**
     * Get the container used to read script arguments, creating it on first use.
     *
     * It is separate from {@see self::getContainer()}, so services that a module
     * registers to read its scripts (see `console/script-setups`) do not clash
     * with the ones it registers when the script runs in the same process.
     *
     * @return AppContainer
     */
    protected function getDefinitionContainer(): AppContainer
    {
        if ($this->definitionContainer === null) {
            $this->definitionContainer = new AppContainer([
                // Some services add files to the config (for example `admin/config`).
                'config' => clone $this->getAppConfig(),
            ]);
        }

        return $this->definitionContainer;
    }

    /**
     * @return ClimateDefinitionMapper
     */
    protected function getDefinitionMapper(): ClimateDefinitionMapper
    {
        if ($this->definitionMapper === null) {
            $this->definitionMapper = new ClimateDefinitionMapper($this->getDefinition());
        }

        return $this->definitionMapper;
    }

    /**
     * Run the setups (from `console/script-setups`) that match the route, at most once each.
     *
     * @param  string       $route     The script route.
     * @param  AppContainer $container The container the script will be created with.
     * @return void
     */
    private function runScriptSetups(string $route, AppContainer $container): void
    {
        $setups = ($this->getContainer()['console/script-setups'] ?? []);
        if (!is_iterable($setups)) {
            return;
        }

        foreach ($setups as $prefix => $setup) {
            $prefix = (is_string($prefix) ? trim($prefix, '/') : '');
            if (isset($this->scriptSetupsDone[$prefix]) || !is_callable($setup)) {
                continue;
            }

            if ($prefix !== '' && $route !== $prefix && strpos($route, $prefix . '/') !== 0) {
                continue;
            }

            $this->scriptSetupsDone[$prefix] = true;
            $setup($container);
        }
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
        $commands = array_merge(parent::getDefaultCommands(), $this->resolveCommands());
        $commands = array_merge($commands, $this->resolveOldNames($commands));

        return array_merge($commands, $this->resolveScriptCommands($commands));
    }

    /**
     * Create a hidden copy of each command for each of its old names
     * (see {@see AbstractCommand::getOldNames()}).
     *
     * @param  Command[] $commands The commands.
     * @return Command[] The copies.
     */
    protected function resolveOldNames(array $commands): array
    {
        $copies = [];
        foreach ($commands as $command) {
            if (!$command instanceof AbstractCommand) {
                continue;
            }

            foreach ($command->getOldNames() as $oldName) {
                $copy = clone $command;
                $copy->setName($oldName);
                $copy->setAliases([]);
                $copy->setHidden(true);
                $copy->setHelp(sprintf(
                    'Old name of <info>%s</info>.' . "\n\n" . '%s',
                    $command->getName(),
                    $command->getHelp()
                ));
                $copies[] = $copy;
            }
        }

        return $copies;
    }

    /**
     * Add the Charcoal tags (`<flame>`, `<muted>`) to the output.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return void
     */
    protected function configureIO(InputInterface $input, OutputInterface $output): void
    {
        parent::configureIO($input, $output);

        CharcoalStyle::registerStyles($output);

        $this->runOutput = $output;
    }

    /**
     * Show the Charcoal header above the command list, when the output allows it.
     *
     * Only the text format of `list` uses it (not `--raw` or `--format=json`).
     *
     * @return string
     */
    public function getHelp(): string
    {
        if ($this->runOutput !== null) {
            $header = $this->getHeader($this->runOutput);
            if ($header !== null) {
                return $header;
            }
        }

        return parent::getHelp();
    }

    /**
     * Add the train to the version line (`charcoal --version`), in a terminal.
     *
     * @return string
     */
    public function getLongVersion(): string
    {
        $version = parent::getLongVersion();

        if ($this->runOutput !== null && self::allowsDecoration($this->runOutput) && CharcoalStyle::supportsUnicode()) {
            $version .= ' 🚂';
        }

        return $version;
    }

    /**
     * Get the Charcoal header (flame, versions, project name and byline).
     *
     * @param  OutputInterface $output The console output.
     * @return string|null NULL when the output does not allow it
     *     (see {@see self::allowsDecoration()}) or `console.banner` is false.
     */
    public function getHeader(OutputInterface $output): ?string
    {
        if (!self::allowsDecoration($output)) {
            return null;
        }

        $projectName = null;
        try {
            $config = $this->getAppConfig();
            if ($config['console.banner'] === false) {
                return null;
            }
            $projectName = (is_string($config['project_name']) ? $config['project_name'] : null);
        } catch (Throwable $e) {
            // The header must never fail: show it without the project name.
        }

        return Header::render($this->getVersion(), $projectName, CharcoalStyle::supportsUnicode());
    }

    /**
     * Whether the output is a terminal that can show decorations (header, emoji).
     *
     * Not with `--no-ansi`, `-q`, piped output, `NO_COLOR` or in CI.
     *
     * @param  OutputInterface $output The console output.
     * @return boolean
     */
    public static function allowsDecoration(OutputInterface $output): bool
    {
        if (!$output->isDecorated() || $output->isQuiet()) {
            return false;
        }

        foreach ([ 'NO_COLOR', 'CI' ] as $name) {
            $value = ($_SERVER[$name] ?? getenv($name));
            if (is_string($value) && $value !== '' && $value !== 'false' && $value !== '0') {
                return false;
            }
        }

        return true;
    }

    /**
     * Run a legacy script route with Slim, the way `bin/charcoal` always has.
     *
     * The response is sent to the output by Slim.
     *
     * @param  string $route The script route (for example `admin/user/create`).
     * @return int The exit code: 1 if the script was not found or failed.
     */
    public function runScript(string $route): int
    {
        $path = '/' . ltrim($route, '/');

        $container = $this->getContainer();

        // Convert HTTP 404 Not Found to CLI-friendly error
        $container['notFoundHandler'] = function ($container) {
            return function ($request, $response) use ($container) {
                $path = $container['request']->getUri()->getPath();

                return $container['response']
                    ->withStatus(404)
                    ->write(sprintf('Script "%s" not found' . "\n", $path)
                        . $this->formatAlternatives($this->findAlternatives($path)));
            };
        };

        // Convert HTTP 500 Server Error to CLI-friendly error
        $container['errorHandler'] = function ($container) {
            return function ($request, $response, $exception) use ($container) {
                return $container['response']
                    ->withStatus(500)
                    ->write(sprintf(
                        'Something went wrong! [%s]' . "\n",
                        $exception->getMessage()
                    ));
            };
        };

        // Create a fake HTTP environment from the script route
        $container['environment'] = function () use ($path) {
            return SlimEnvironment::mock([
                'PATH_INFO'   => $path,
                'REQUEST_URI' => $path,
            ]);
        };

        // Charcoal / Slim is the main app
        $app = App::instance($container);
        $response = $app->run();

        // Map HTTP error statuses (404 not found, 500 error) to a non-zero exit code
        return ($response->getStatusCode() >= 400 ? 1 : 0);
    }

    /**
     * Find the commands whose name is close to the given name.
     *
     * The name is compared in its slash form (`admin/user/create`) and its colon
     * form (`admin:user:create`) with every name, old names included. An old name
     * is suggested as its current name. Hidden commands are never suggested.
     *
     * @param  string  $name  A command name or script route, as typed.
     * @param  integer $limit The most names to return.
     * @return string[] The closest names first.
     */
    public function findAlternatives(string $name, int $limit = 5): array
    {
        $name = trim($name, '/');
        if ($name === '') {
            return [];
        }

        $needles = array_unique([ $name, ScriptProxyCommand::commandName($name) ]);

        $scores = [];
        foreach ($this->all() as $commandName => $command) {
            if ($command instanceof ScriptProxyCommand && $command->getMainCommand() !== null) {
                $command = $command->getMainCommand();
            }
            if ($command->isHidden()) {
                continue;
            }

            $target = (string)$command->getName();
            foreach ($needles as $needle) {
                $distance = levenshtein($needle, (string)$commandName);
                if ($distance <= (strlen($needle) / 3) || strpos((string)$commandName, $needle) !== false) {
                    $scores[$target] = min(($scores[$target] ?? PHP_INT_MAX), $distance);
                }
            }
        }

        // Closest first, then by name.
        uksort($scores, function ($a, $b) use ($scores) {
            return ([ $scores[$a], $a ] <=> [ $scores[$b], $b ]);
        });

        return array_slice(array_keys($scores), 0, $limit);
    }

    /**
     * @param  string[] $alternatives Command names.
     * @return string The "Did you mean" lines, or an empty string.
     */
    private function formatAlternatives(array $alternatives): string
    {
        if (!$alternatives) {
            return '';
        }

        $title = (count($alternatives) === 1 ? 'Did you mean this?' : 'Did you mean one of these?');

        return "\n" . $title . "\n" . implode('', array_map(function ($name) {
            return '    ' . $name . "\n";
        }, $alternatives));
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
        $this->registerModuleConsoles($container);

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
     * Create a proxy command for each legacy script.
     *
     * The command is named after the script's `command` key, or its route.
     * The other names are kept as hidden commands (see {@see ScriptProxyCommand}).
     * The description is the script's `description` key, or its ident.
     *
     * A command always wins over a script: if a command uses the script's
     * route, the script is skipped; if it uses one of the script's other
     * names, the script keeps the names that are left.
     *
     * @param  Command[] $commands The commands already registered.
     * @return ScriptProxyCommand[]
     */
    protected function resolveScriptCommands(array $commands): array
    {
        $taken = [];
        foreach ($commands as $command) {
            $taken[(string)$command->getName()] = true;
            foreach ($command->getAliases() as $alias) {
                $taken[$alias] = true;
            }
        }

        $scripts = ($this->getContainer()['console/scripts'] ?? []);
        if (!is_iterable($scripts)) {
            return [];
        }

        $proxies = [];
        foreach ($scripts as $route => $config) {
            $route = trim((string)$route, '/');

            // A command that uses the route runs instead of the script.
            if (isset($taken[$route])) {
                continue;
            }

            // The `command` name first, then the default name, then the route.
            $names = [];
            if (isset($config['command']) && is_string($config['command']) && $config['command'] !== '') {
                $names[] = $config['command'];
            }
            $names[] = ScriptProxyCommand::commandName($route);
            $names[] = $route;

            // Names already used by a command (or an earlier script) are left to it.
            $names = array_values(array_unique(array_filter($names, function ($name) use ($taken) {
                return !isset($taken[$name]);
            })));

            if (isset($config['description']) && is_string($config['description'])) {
                $description = $config['description'];
            } elseif (isset($config['ident']) && is_string($config['ident'])) {
                $description = $config['ident'];
            } else {
                $description = null;
            }

            $command = new ScriptProxyCommand($route, $description, $names[0], $config);
            $command->setOldNames(array_slice($names, 1));
            $proxies[] = $command;

            foreach (array_slice($names, 1) as $oldName) {
                $proxies[] = $command->createOldName($oldName);
            }

            foreach ($names as $name) {
                $taken[$name] = true;
            }
        }

        return $proxies;
    }

    /**
     * Let modules add their commands and scripts.
     *
     * @param  AppContainer $container The application container.
     * @return void
     */
    private function registerModuleConsoles(AppContainer $container): void
    {
        if (empty($container['config']['modules']) || !isset($container['module/classes'])) {
            return;
        }

        foreach ($container['module/classes'] as $module) {
            if (is_string($module) && is_subclass_of($module, ConsoleModuleInterface::class)) {
                $module::registerConsole($container);
            }
        }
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
