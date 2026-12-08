<?php

namespace Charcoal\App\Console\Command;

use Charcoal\App\Console\Application;
use LogicException;
use Symfony\Component\Console\Command\Command;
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
 * so the script's CLImate arguments (including `--help`) keep working.
 */
class ScriptProxyCommand extends Command
{
    private const HELP = 'This command runs a legacy script. Its options are parsed by the script itself.' . "\n\n"
        . 'To see them, run: <info>%command.full_name% --help</info>';

    /**
     * The script route, without a leading slash (for example `admin/user/create`).
     *
     * @var string
     */
    private $scriptRoute;

    /**
     * @param string      $scriptRoute The script route.
     * @param string|null $description The command description.
     * @param string|null $name        The command name. Defaults to {@see self::commandName()}.
     */
    public function __construct(string $scriptRoute, ?string $description = null, ?string $name = null)
    {
        $this->scriptRoute = trim($scriptRoute, '/');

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
        $command = new self($this->scriptRoute, $this->getDescription(), $name);
        $command->setHidden(true);
        $command->setHelp('Old name of <info>' . $this->getName() . '</info>.' . "\n\n" . self::HELP);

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
        $help = self::HELP;
        if ($names) {
            $help .= "\n\n" . 'Old names: <info>' . implode('</info>, <info>', $names) . '</info>';
        }

        $this->setHelp($help);

        return $this;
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
