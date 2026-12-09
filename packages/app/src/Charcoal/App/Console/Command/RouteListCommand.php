<?php

namespace Charcoal\App\Console\Command;

use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * List the template, action and script routes.
 *
 * Routes come from the `console/routes` container service: the app's `routes`
 * config, plus the routes that modules add (see `ConsoleModuleInterface`).
 */
class RouteListCommand extends AbstractCommand
{
    public const TYPES = [ 'template', 'action', 'script' ];

    /**
     * The group name of the app's own routes (routes without a module).
     */
    public const APP_GROUP = 'app';

    /**
     * The `--module` value that shows every group.
     */
    public const ALL_GROUPS = 'all';

    /**
     * The config key and the default HTTP methods of each route type.
     */
    private const CONFIG_KEYS = [
        'template' => [ 'templates', [ 'GET' ] ],
        'action'   => [ 'actions', [ 'POST' ] ],
        'script'   => [ 'scripts', [] ],
    ];

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('route:list')
            ->setDescription('List the template, action and script routes')
            ->addArgument(
                'filter',
                InputArgument::OPTIONAL,
                'Only show the routes whose path or controller contains this text'
            )
            ->addOption(
                'type',
                't',
                InputOption::VALUE_REQUIRED,
                'Only show one type of route: template, action or script'
            )
            ->addOption(
                'module',
                'm',
                InputOption::VALUE_REQUIRED,
                'Show the routes of one module ("admin"), the app\'s own routes ("app") or all of them ("all")',
                self::APP_GROUP
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the routes as JSON')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command lists the routes of the app config
(<comment>routes.templates</comment>, <comment>routes.actions</comment>, <comment>routes.scripts</comment>)
and of the modules that add theirs to the console (for example the admin
routes under <comment>/admin</comment>).

Only the app's own routes are shown by default. Use <comment>--module</comment> to show
a module's routes, or all of them, each group in its own table:

  <info>%command.full_name% --type=action</info>
  <info>%command.full_name% contact</info>
  <info>%command.full_name% --module=admin</info>
  <info>%command.full_name% --module=all</info>

Scripts run from the command line; <info>list</info> shows their command names.
EOF
            );
    }

    /**
     * Read the routes of a `routes` config.
     *
     * @param  array|\ArrayAccess $routes The routes config (`templates`, `actions`, `scripts`).
     * @param  string             $prefix A path to add in front of each route (for example "admin").
     * @param  string|null        $module The module the routes belong to, if any.
     * @return array<int, array<string, mixed>> Each route: type, path, methods, controller, redirect and module.
     */
    public static function routesFromConfig($routes, string $prefix = '', ?string $module = null): array
    {
        $prefix = trim($prefix, '/');
        $list   = [];

        foreach (self::CONFIG_KEYS as $type => [ $key, $defaultMethods ]) {
            $entries = ($routes[$key] ?? []);
            if (!is_iterable($entries)) {
                continue;
            }

            foreach ($entries as $ident => $config) {
                if (!is_array($config) && !$config instanceof \ArrayAccess) {
                    continue;
                }

                $pattern = (isset($config['route']) && is_string($config['route']))
                    ? $config['route']
                    : '/' . ltrim((string)$ident, '/');

                if ($type === 'script') {
                    // Scripts are called by their route, without the leading slash.
                    $path = trim($pattern, '/');
                    if ($prefix !== '') {
                        $path = ($path === '') ? $prefix : $prefix . '/' . $path;
                    }
                } else {
                    // Same as a Slim route group: the prefix, then the pattern
                    // (which can start with an optional segment, like "[/home]").
                    if ($pattern !== '' && $pattern[0] !== '/' && $pattern[0] !== '[') {
                        $pattern = '/' . $pattern;
                    }
                    $path = (($prefix === '') ? '' : '/' . $prefix) . $pattern;
                    if ($path === '') {
                        $path = '/';
                    }
                }

                if (isset($config['controller']) && is_string($config['controller'])) {
                    $controller = $config['controller'];
                } elseif (isset($config['ident']) && is_string($config['ident'])) {
                    $controller = $config['ident'];
                } else {
                    $controller = trim((string)$ident, '/');
                }

                // A template can redirect instead of rendering (see `TemplateRoute`).
                $redirect = null;
                if (!empty($config['redirect'])) {
                    $redirect = $config['redirect'];
                    if (is_array($redirect) || $redirect instanceof \Traversable) {
                        // A translated redirect: show the first language.
                        $redirect = current(is_array($redirect) ? $redirect : iterator_to_array($redirect));
                    }
                    $redirect = is_scalar($redirect) ? (string)$redirect : null;
                }

                $methods = (isset($config['methods']) && is_array($config['methods']))
                    ? array_map('strtoupper', array_values($config['methods']))
                    : $defaultMethods;

                $list[] = [
                    'type'       => $type,
                    'path'       => $path,
                    'methods'    => $methods,
                    'controller' => ($redirect !== null || $controller === '') ? null : $controller,
                    'redirect'   => $redirect,
                    'module'     => $module,
                ];
            }
        }

        return $list;
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Registers the `<muted>` style when the command runs outside the console application.
        $this->io($input, $output);

        $type = $input->getOption('type');
        if ($type !== null) {
            $type = rtrim(strtolower((string)$type), 's');
            if (!in_array($type, self::TYPES, true)) {
                $this->writeError($output, sprintf(
                    'Unknown route type "%s". Use one of: %s.',
                    $input->getOption('type'),
                    implode(', ', self::TYPES)
                ));
                return self::INVALID;
            }
        }

        $allRoutes = $this->getRoutes();

        $modules = $this->moduleNames($allRoutes);
        $module  = strtolower((string)($input->getOption('module') ?? self::APP_GROUP));
        if ($module === self::ALL_GROUPS) {
            $module = null;
        } elseif (!in_array($module, $modules, true)) {
            $this->writeError($output, sprintf(
                'Unknown module "%s". Use one of: %s.',
                $input->getOption('module'),
                implode(', ', array_merge($modules, [ self::ALL_GROUPS ]))
            ));
            return self::INVALID;
        }

        $filter = (string)$input->getArgument('filter');
        $routes = array_values(array_filter($allRoutes, function (array $route) use ($type, $module, $filter) {
            if ($type !== null && $route['type'] !== $type) {
                return false;
            }
            if ($module !== null && $this->groupName($route) !== $module) {
                return false;
            }

            return ($filter === ''
                || stripos($route['path'], $filter) !== false
                || stripos((string)$route['controller'], $filter) !== false);
        }));

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode(
                $routes,
                (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ));
            return self::SUCCESS;
        }

        // Point to the routes left out by the default (app only).
        $hidden = array_values(array_diff($modules, [ self::APP_GROUP ]));
        $hint   = ($module === self::APP_GROUP && $hidden)
            ? sprintf(
                ' <muted>(%s routes not shown: use --module=%s or --module=all)</muted>',
                implode(', ', array_map('ucfirst', $hidden)),
                implode('|', $hidden)
            )
            : '';

        if (!$routes) {
            $output->writeln('<comment>No routes found.</comment>' . $hint);
            return self::SUCCESS;
        }

        // One table per group: the app's routes first, then each module's.
        $groups = [];
        foreach ($routes as $route) {
            $groups[$this->groupName($route)][] = [
                $route['type'],
                ($route['methods'] ? implode('|', $route['methods']) : '<muted>CLI</muted>'),
                OutputFormatter::escape($route['path']),
                $this->formatTarget($route),
            ];
        }

        foreach ($groups as $group => $rows) {
            $table = new Table($output);
            $table->setHeaderTitle(sprintf('%s (%d)', ucfirst($group), count($rows)));
            $table->setHeaders([ 'Type', 'Methods', 'Path', 'Controller' ]);
            $table->setRows($rows);
            $table->render();
        }

        $output->writeln(sprintf(
            '<muted>%d %s</muted>%s',
            count($routes),
            (count($routes) === 1 ? 'route' : 'routes'),
            $hint
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed> $route A route from {@see self::routesFromConfig()}.
     * @return string The route's module, or "app" for the app's own routes.
     */
    private function groupName(array $route): string
    {
        return isset($route['module']) ? strtolower((string)$route['module']) : self::APP_GROUP;
    }

    /**
     * @param  array<int, array<string, mixed>> $routes The routes.
     * @return string[] The group names, the app first.
     */
    private function moduleNames(array $routes): array
    {
        $names = [ self::APP_GROUP => true ];
        foreach ($routes as $route) {
            $names[$this->groupName($route)] = true;
        }

        return array_keys($names);
    }

    /**
     * @param  array<string, mixed> $route A route from {@see self::routesFromConfig()}.
     * @return string The controller, or the redirect target.
     */
    private function formatTarget(array $route): string
    {
        if (isset($route['redirect'])) {
            return sprintf('<muted>redirect to</muted> %s', OutputFormatter::escape((string)$route['redirect']));
        }

        return isset($route['controller']) ? (string)$route['controller'] : '<muted>-</muted>';
    }

    /**
     * @param  CompletionInput       $input       The input to complete.
     * @param  CompletionSuggestions $suggestions The suggestions.
     * @return void
     */
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('type')) {
            $suggestions->suggestValues(self::TYPES);
        }

        if ($input->mustSuggestOptionValuesFor('module')) {
            $suggestions->suggestValues(array_merge($this->moduleNames($this->getRoutes()), [ self::ALL_GROUPS ]));
        }
    }

    /**
     * @return array<int, array<string, mixed>> Each route: type, path, methods, controller, redirect and module.
     */
    protected function getRoutes(): array
    {
        $container = $this->getContainer();

        if (isset($container['console/routes']) && is_iterable($container['console/routes'])) {
            $routes = $container['console/routes'];
            return is_array($routes) ? $routes : iterator_to_array($routes, false);
        }

        return self::routesFromConfig(($this->getAppConfig()['routes'] ?? []));
    }
}
