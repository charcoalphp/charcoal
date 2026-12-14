<?php

namespace Charcoal\App\Console\Command;

use Charcoal\App\Console\Application;
use Charcoal\App\Console\Script\ScriptDefinition;
use LogicException;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exposes a legacy script route (`routes.scripts`) as a console command.
 *
 * By default, the command is named after the route, with colons
 * (`admin/user/create` becomes `admin:user:create`). A script can set a nicer
 * name with the `command` key of its route config.
 *
 * The other names (the default name and the route) still work, as hidden
 * commands made with {@see self::createOldName()}. They are not aliases,
 * so `charcoal list` stays readable.
 *
 * `bin/charcoal` runs these commands without Symfony's input parsing,
 * so the script's CLImate arguments keep working.
 *
 * The command's definition (arguments and options) is read from the script
 * the first time Symfony needs it (`help`, `--help`, `list --format=json`,
 * completion), through {@see Application::loadScriptDefinition()}.
 * It only describes the script: the script still parses its own arguments.
 * Arguments a script adds while it runs are not shown.
 */
class ScriptProxyCommand extends Command
{
    /**
     * Help text when the script's arguments could not be read.
     */
    private const HELP = 'This command runs a legacy script. Its options are parsed by the script itself.' . "\n\n"
        . 'To see them, run: <info>%command.full_name% --help</info>';

    /**
     * Help text when the script's arguments are shown.
     */
    private const DEFINITION_HELP = 'This command runs a legacy script. Its options are read by the script itself.';

    /**
     * The script route, without a leading slash (for example `admin/user/create`).
     *
     * @var string
     */
    private $scriptRoute;

    /**
     * The script's route config (`ident`, `controller`, …).
     *
     * @var array|\ArrayAccess
     */
    private $scriptConfig;

    /**
     * The main command, if this is an old name.
     *
     * @var self|null
     */
    private $mainCommand;

    /**
     * The old names, listed in the help text.
     *
     * @var string[]
     */
    private $oldNames = [];

    /**
     * The script's definition: NULL if not loaded yet, FALSE if it could not be loaded.
     *
     * @var ScriptDefinition|false|null
     */
    private $scriptDefinition;

    /**
     * Whether the script's definition was applied to this command (or failed to load).
     *
     * @var boolean
     */
    private $definitionApplied = false;

    /**
     * Whether the definition must not be loaded now (see {@see self::getDefinition()}).
     *
     * @var boolean
     */
    private $deferDefinition = false;

    /**
     * @param string             $scriptRoute  The script route.
     * @param string|null        $description  The command description.
     * @param string|null        $name         The command name. Defaults to {@see self::commandName()}.
     * @param array|\ArrayAccess $scriptConfig The script's route config.
     */
    public function __construct(
        string $scriptRoute,
        ?string $description = null,
        ?string $name = null,
        $scriptConfig = []
    ) {
        $this->scriptRoute  = trim($scriptRoute, '/');
        $this->scriptConfig = $scriptConfig;

        parent::__construct(($name ?? self::commandName($this->scriptRoute)));

        $this->setDescription(($description ?? sprintf('Runs the "%s" script.', $this->scriptRoute)));
        $this->setHelp(self::HELP);

        // The script parses its own arguments.
        $this->ignoreValidationErrors();
    }

    /**
     * Create a hidden command that runs the same script under an old name.
     *
     * @param  string $name The old name (for example `admin/user/create`).
     * @return self
     */
    public function createOldName(string $name): self
    {
        $command = new self($this->scriptRoute, $this->getDescription(), $name, $this->scriptConfig);
        $command->mainCommand = $this;
        $command->setHidden(true);
        $command->updateHelp();

        return $command;
    }

    /**
     * List the old names in the help text.
     *
     * @param  string[] $names The old names.
     * @return self
     */
    public function setOldNames(array $names): self
    {
        $this->oldNames = array_values($names);
        $this->updateHelp();

        return $this;
    }

    /**
     * Whether this command is an old name (see {@see self::createOldName()}).
     *
     * @return boolean
     */
    public function isOldName(): bool
    {
        return ($this->mainCommand !== null);
    }

    /**
     * The command this old name stands for (see {@see self::createOldName()}).
     *
     * @return self|null NULL if this command is not an old name.
     */
    public function getMainCommand(): ?self
    {
        return $this->mainCommand;
    }

    /**
     * @return array|\ArrayAccess
     */
    public function getScriptConfig()
    {
        return $this->scriptConfig;
    }

    /**
     * Get the script's definition, loading it on first use.
     *
     * Old names share the main command's definition.
     *
     * @return ScriptDefinition|null NULL if it could not be loaded.
     */
    public function getScriptDefinition(): ?ScriptDefinition
    {
        if ($this->mainCommand !== null) {
            return $this->mainCommand->getScriptDefinition();
        }

        if ($this->scriptDefinition === null) {
            $application = $this->getApplication();
            if (!$application instanceof Application) {
                return null;
            }

            $this->scriptDefinition = ($application->loadScriptDefinition($this) ?? false);
        }

        return ($this->scriptDefinition ?: null);
    }

    /**
     * Whether `--help` (or `-h`) in the given arguments should show the Symfony help
     * instead of being passed to the script.
     *
     * Only for the new name, and only if the script's definition can be loaded.
     * `-h` stays with the script when the script uses it for something else.
     *
     * @param  string[] $args The arguments after the command name.
     * @return boolean
     */
    public function wantsConsoleHelp(array $args): bool
    {
        if ($this->isOldName()) {
            return false;
        }

        $help = false;
        $short = false;
        foreach ($args as $arg) {
            if ($arg === '--') {
                break;
            }

            if ($arg === '--help') {
                $help = true;
            } elseif ($arg === '-h') {
                $short = true;
            }
        }

        if (!$help && !$short) {
            return false;
        }

        $definition = $this->getScriptDefinition();
        if ($definition === null) {
            return false;
        }

        return ($help || !$definition->usesShortcut('h'));
    }

    /**
     * Symfony reads each command's definition when it is added to the application
     * (`Application::add()`). The script's definition is not loaded then,
     * only when it is needed.
     *
     * @return InputDefinition
     */
    public function getDefinition(): InputDefinition
    {
        $caller = (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? []);
        $adding = (isset($caller['class'], $caller['function'])
            && is_a($caller['class'], SymfonyApplication::class, true)
            && in_array($caller['function'], [ 'add', 'addCommand' ], true));

        if (!$adding) {
            $this->applyScriptDefinition();
            return parent::getDefinition();
        }

        // The parent method also reads the native definition.
        $this->deferDefinition = true;
        try {
            return parent::getDefinition();
        } finally {
            $this->deferDefinition = false;
        }
    }

    /**
     * @return InputDefinition
     */
    public function getNativeDefinition(): InputDefinition
    {
        $this->applyScriptDefinition();

        return parent::getNativeDefinition();
    }

    /**
     * @param  boolean $mergeArgs Whether to merge the application's arguments.
     * @return void
     */
    public function mergeApplicationDefinition(bool $mergeArgs = true): void
    {
        $this->applyScriptDefinition();

        parent::mergeApplicationDefinition($mergeArgs);
    }

    /**
     * @param  boolean $short Whether to show the short version.
     * @return string
     */
    public function getSynopsis(bool $short = false): string
    {
        $this->applyScriptDefinition();

        return parent::getSynopsis($short);
    }

    /**
     * Convert a script route to a command name (`admin/user/create` → `admin:user:create`).
     *
     * @param  string $scriptRoute The script route.
     * @return string
     */
    public static function commandName(string $scriptRoute): string
    {
        return str_replace('/', ':', trim($scriptRoute, '/'));
    }

    /**
     * Collect the script routes from a `routes.scripts` config.
     *
     * Works out each route the same way `RouteManager` does (`route` option,
     * or the script's key), and adds the given prefix (for example `admin`).
     * Routes with placeholders (`{id}`) are skipped: they have no fixed name.
     *
     * @param  mixed  $scripts The `routes.scripts` config.
     * @param  string $prefix  The route group (for example `admin`).
     * @return array<string, array|\ArrayAccess> The script configs, keyed by route (without leading slash).
     */
    public static function routesFromConfig($scripts, string $prefix = ''): array
    {
        if (!is_iterable($scripts)) {
            return [];
        }

        $prefix = trim($prefix, '/');
        $routes = [];
        foreach ($scripts as $ident => $config) {
            if (!is_array($config) && !$config instanceof \ArrayAccess) {
                continue;
            }

            $route = (isset($config['route']) && is_string($config['route']))
                ? $config['route']
                : (string)$ident;
            $route = trim($route, '/');
            if ($prefix !== '') {
                $route = $prefix . '/' . $route;
            }

            if ($route === '' || strpos($route, '{') !== false) {
                continue;
            }

            $routes[$route] = $config;
        }

        return $routes;
    }

    /**
     * @return string
     */
    public function getScriptRoute(): string
    {
        return $this->scriptRoute;
    }

    /**
     * Use the script's definition and help text, once it is loaded.
     *
     * @return void
     */
    private function applyScriptDefinition(): void
    {
        // Already applied, failed, or being added to the application.
        if ($this->definitionApplied || $this->deferDefinition) {
            return;
        }

        if (!$this->getApplication() instanceof Application) {
            return;
        }

        $this->definitionApplied = true;

        $scriptDefinition = $this->getScriptDefinition();
        if ($scriptDefinition === null) {
            return;
        }

        // A copy, so each name merges the global options into its own.
        $definition = new InputDefinition();
        $definition->setArguments($scriptDefinition->getDefinition()->getArguments());
        $definition->setOptions($scriptDefinition->getDefinition()->getOptions());
        $this->setDefinition($definition);

        $this->updateHelp();
    }

    /**
     * Set the help text: the intro, the script notes and the old names.
     *
     * @return void
     */
    private function updateHelp(): void
    {
        $scriptDefinition = ($this->definitionApplied ? $this->getScriptDefinition() : null);

        $help = ($scriptDefinition === null ? self::HELP : self::DEFINITION_HELP);

        if ($scriptDefinition !== null && $scriptDefinition->getNotes()) {
            $help .= "\n\n" . '<comment>Script notes:</comment>';
            foreach ($scriptDefinition->getNotes() as $note) {
                $help .= "\n  " . OutputFormatter::escape($note);
            }
        }

        if ($this->mainCommand !== null) {
            $help = 'Old name of <info>' . $this->mainCommand->getName() . '</info>.' . "\n\n" . $help;
        } elseif ($this->oldNames) {
            $help .= "\n\n" . 'Old names: <info>' . implode('</info>, <info>', $this->oldNames) . '</info>';
        }

        $this->setHelp($help);
    }

    /**
     * Run the script through the Charcoal application.
     *
     * Only used when the command is run through Symfony
     * (`bin/charcoal` calls {@see Application::runScript()} directly).
     *
     * @param  InputInterface  $input  The input.
     * @param  OutputInterface $output The output.
     * @throws LogicException If the command is not part of a Charcoal console application.
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $application = $this->getApplication();
        if (!$application instanceof Application) {
            throw new LogicException(sprintf(
                'The "%s" command needs a %s.',
                $this->getName(),
                Application::class
            ));
        }

        return $application->runScript($this->scriptRoute);
    }
}
