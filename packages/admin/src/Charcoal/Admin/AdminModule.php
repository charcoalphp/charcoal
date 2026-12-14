<?php

namespace Charcoal\Admin;

// From PSR-7
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
// From Pimple
use Pimple\Container;
// From 'charcoal-config'
use Charcoal\Config\GenericConfig;
// From 'charcoal-app'
use Charcoal\App\Console\Command\RouteListCommand;
use Charcoal\App\Console\Command\ScriptProxyCommand;
use Charcoal\App\Handler\HandlerInterface;
use Charcoal\App\Module\AbstractModule;
use Charcoal\App\Module\ConsoleModuleInterface;
// From 'charcoal-admin'
use Charcoal\Admin\Console\Command\CacheClearCommand;
use Charcoal\Admin\Console\Command\DbInstallCommand;
use Charcoal\Admin\Console\Command\DbSyncCommand;
use Charcoal\Admin\Console\Command\MakeModelCommand;
use Charcoal\Admin\Console\Command\MetadataValidateCommand;
use Charcoal\Admin\Console\Command\ModelDescribeCommand;
use Charcoal\Admin\Console\Command\ModelListCommand;
use Charcoal\Admin\Console\Command\UserListCommand;
use Charcoal\Admin\Console\Command\UserRoleListCommand;
use Charcoal\Admin\ServiceProvider\AdminServiceProvider;

/**
 * Charcoal Administration Module
 */
class AdminModule extends AbstractModule implements
    ConsoleModuleInterface
{
    /**
     * Charcoal Administration Setup.
     *
     * This module is bound to the `/admin` URL.
     *
     * ## Provides
     *
     * - `charcoal/admin/module` An instance of this module
     *   - Exact type: `\Charcoal\Admin\AdminModule`
     *   - which implements `\Charcoal\Module\ModuleInterface`
     *
     * ## Dependencies
     * - `charcoal/config` Provided by \Charcoal\CharcoalModule
     *
     * @return AdminModule Chainable
     */
    public function setUp()
    {
        $container = $this->app()->getContainer();

        // Registered unconditionally, unlike the rest of AdminServiceProvider
        // below: App::setupMiddlewares() requires every "active" middleware
        // ident in config to be registered on the container for *every*
        // request, regardless of path, so this can't wait behind the
        // is-this-an-admin-request check the heavier services below do.
        (new AdminServiceProvider())->registerMiddlewareServices($container);

        // Hack: skip if the request does not start with '/admin'
        if ($this->isPathAdmin($container['request']->getUri()->getPath()) !== true) {
            return $this;
        }

        // A session is necessary for the admin module
        if (session_id() === '') {
            session_start();
        }
        $container->register(new AdminServiceProvider());

        $module = $this;
        $container['charcoal/admin/module'] = function () use ($module) {
            return $module;
        };

        $adminConfig = $container['admin/config'];

        $this->setConfig($adminConfig);

        $groupIdent = '/' . trim($adminConfig['base_path'], '/');

        // Add the route group
        $this->app()->group($groupIdent, 'charcoal/admin/module:setupRoutes')
                    ->add('charcoal/admin/module:setupHandlers');

        return $this;
    }

    /**
     * Add the admin scripts (`admin.routes.scripts`), routes (for `route:list`) and commands (`db:sync`,
     * `db:install`, `make:model`, `model:list`) to the console, and the `admin/install-types`
     * service (the admin config's `install_types`, read by `db:install`).
     *
     * The console does not set up this module, so the admin config is read
     * without registering {@see AdminServiceProvider}. The services are only
     * registered when an admin script is created to read its arguments
     * (see {@see self::setUpConsoleServices()}).
     *
     * @param  Container $container The application container.
     * @return void
     */
    public static function registerConsole(Container $container): void
    {
        // Same prefix as `isPathAdmin()`, which is where admin scripts can run.
        $container->extend('console/script-setups', function (array $setups) {
            $setups['admin'] = [ static::class, 'setUpConsoleServices' ];
            return $setups;
        });

        $container->extend('console/commands', function (array $commands) {
            $commands[] = CacheClearCommand::class;
            $commands[] = DbInstallCommand::class;
            $commands[] = DbSyncCommand::class;
            $commands[] = MakeModelCommand::class;
            $commands[] = MetadataValidateCommand::class;
            $commands[] = ModelDescribeCommand::class;
            $commands[] = ModelListCommand::class;
            $commands[] = UserListCommand::class;
            $commands[] = UserRoleListCommand::class;
            return $commands;
        });

        $container->extend('console/scripts', function (array $scripts, Container $container) {
            $adminConfig = static::getConsoleAdminConfig($container);

            $routes = ScriptProxyCommand::routesFromConfig(
                ($adminConfig['routes']['scripts'] ?? []),
                $adminConfig->basePath()
            );

            return array_merge($scripts, $routes);
        });

        $container->extend('console/routes', function (array $routes, Container $container) {
            $adminConfig = static::getConsoleAdminConfig($container);

            return array_merge($routes, RouteListCommand::routesFromConfig(
                ($adminConfig['routes'] ?? []),
                $adminConfig->basePath(),
                'admin'
            ));
        });

        if (!isset($container['admin/install-types'])) {
            /**
             * The object types whose tables `db:install` creates, from the admin config's
             * `install_types`: a list of types, or a map of type => bool (`false` skips one).
             *
             * @return string[]
             */
            $container['admin/install-types'] = function (Container $container) {
                $adminConfig = static::getConsoleAdminConfig($container);

                $types = [];
                foreach ((array)($adminConfig['install_types'] ?? []) as $key => $value) {
                    if (is_int($key)) {
                        $types[(string)$value] = true;
                    } else {
                        $types[$key] = (bool)$value;
                    }
                }

                return array_keys(array_filter($types));
            };
        }
    }

    /**
     * Get the admin config: the `admin/config` service if it is defined,
     * otherwise {@see self::createConsoleAdminConfig()}.
     *
     * @param  Container $container The application container.
     * @return Config
     */
    public static function getConsoleAdminConfig(Container $container): Config
    {
        return isset($container['admin/config'])
            ? $container['admin/config']
            : static::createConsoleAdminConfig($container);
    }

    /**
     * Register the admin services that admin scripts need, as {@see self::setUp()} does,
     * without the session, routes or handlers.
     *
     * Used by the console to create an admin script and read its arguments,
     * in a container of its own (the console runs it once).
     *
     * @param  Container $container The container the script is created with.
     * @return void
     */
    public static function setUpConsoleServices(Container $container): void
    {
        // Always registered, as in `setUp()`: a project can define `admin/config` itself.
        $container->register(new AdminServiceProvider());
    }

    /**
     * Build the admin config the same way the `admin/config` service does,
     * without merging the extra admin config files into the app config.
     *
     * @param  Container $container The application container.
     * @return Config
     */
    protected static function createConsoleAdminConfig(Container $container): Config
    {
        $appConfig = $container['config'];

        $adminConfig = $appConfig['admin'];
        $adminConfig = ($adminConfig instanceof Config)
            ? clone $adminConfig
            : new Config(is_array($adminConfig) ? $adminConfig : null);

        $extraConfigs = [];

        if (isset($container['module/classes'])) {
            foreach ($container['module/classes'] as $module) {
                if (defined(sprintf('%s::ADMIN_CONFIG', $module))) {
                    array_push($extraConfigs, ...(array)$module::ADMIN_CONFIG);
                }
            }
        }

        if (!empty($appConfig['admin_config'])) {
            $appAdminConfigs = $appConfig->resolveValues((array)$appConfig['admin_config']);
            array_push($extraConfigs, ...$appAdminConfigs);
        }

        foreach ($extraConfigs as $path) {
            $extra = new GenericConfig();
            $extra->addFile($appConfig['base_path'] . DIRECTORY_SEPARATOR . ltrim($path, '/'));
            if (isset($extra['admin'])) {
                $adminConfig->merge($extra['admin']);
            }
        }

        return $adminConfig;
    }

    /**
     * Set up the module's routes and handlers.
     *
     * @return AdminModule Chainable
     */
    public function setupRoutes()
    {
        if ($this->routeManager === null) {
            parent::setupRoutes();

            // Serve the Admin's "Not Found" handler for the Admin's route group.
            $this->app()->any('{catchall:.*}', 'notFoundHandler');
        }

        return $this;
    }

    /**
     * Set up the module's handlers, via group middleware.
     *
     * @param  RequestInterface  $request  A PSR7 request object.
     * @param  ResponseInterface $response A PSR7 response object.
     * @param  callable          $next     The next callable middleware.
     * @return ResponseInterface A PSR7 response object.
     */
    public function setupHandlers(
        RequestInterface $request,
        ResponseInterface $response,
        callable $next
    ) {
        $container = $this->app()->getContainer();

        /**
         * HTTP 404 (Not Found) handler.
         *
         * @param  object|HandlerInterface $handler An error handler instance.
         * @return HandlerInterface
         */
        $container->extend('notFoundHandler', function ($handler, $container) {
            $appConfig = $container['config'];
            $adminConfig = $container['admin/config'];
            if ($handler instanceof HandlerInterface) {
                $config = $handler->createConfig($appConfig['handlers.defaults']);
                $config->merge($adminConfig['handlers.defaults']);

                if (!empty($adminConfig['handlers.notFound'])) {
                    $config->merge($adminConfig['handlers.notFound']);
                }

                $handler->setConfig($config)->init();
            }

            return $handler;
        });

        /**
         * HTTP 405 (Not Allowed) handler.
         *
         * @param  object|HandlerInterface $handler An error handler instance.
         * @return HandlerInterface
         */
        $container->extend('notAllowedHandler', function ($handler, $container) {
            $appConfig = $container['config'];
            $adminConfig = $container['admin/config'];
            if ($handler instanceof HandlerInterface) {
                $config = $handler->createConfig($appConfig['handlers.defaults']);
                $config->merge($adminConfig['handlers.defaults']);

                if (!empty($adminConfig['handlers.notAllowed'])) {
                    $config->merge($adminConfig['handlers.notAllowed']);
                }

                $handler->setConfig($config)->init();
            }

            return $handler;
        });

        /**
         * HTTP 500 (Error) handler for PHP 7+ Throwables.
         *
         * @param  object|HandlerInterface $handler An error handler instance.
         * @return HandlerInterface
         */
        $container->extend('phpErrorHandler', function ($handler, $container) {
            $appConfig = $container['config'];
            $adminConfig = $container['admin/config'];
            if ($handler instanceof HandlerInterface) {
                $config = $handler->createConfig($appConfig['handlers.defaults']);
                $config->merge($adminConfig['handlers.defaults']);

                if (!empty($adminConfig['handlers.phpError'])) {
                    $config->merge($adminConfig['handlers.phpError']);
                }

                $handler->setConfig($config)->init();
            }

            return $handler;
        });

        /**
         * HTTP 500 (Error) handler.
         *
         * @param  object|HandlerInterface $handler An error handler instance.
         * @return HandlerInterface
         */
        $container->extend('errorHandler', function ($handler, $container) {
            $appConfig = $container['config'];
            $adminConfig = $container['admin/config'];
            if ($handler instanceof HandlerInterface) {
                $config = $handler->createConfig($appConfig['handlers.defaults']);
                $config->merge($adminConfig['handlers.defaults']);

                if (!empty($adminConfig['handlers.error'])) {
                    $config->merge($adminConfig['handlers.error']);
                }

                $handler->setConfig($config)->init();
            }

            return $handler;
        });

        /**
         * HTTP 503 (Service Unavailable) handler.
         *
         * This handler is not part of Slim.
         *
         * @param  object|HandlerInterface $handler An error handler instance.
         * @return HandlerInterface
         */
        $container->extend('maintenanceHandler', function ($handler, $container) {
            $appConfig = $container['config'];
            $adminConfig = $container['admin/config'];
            if ($handler instanceof HandlerInterface) {
                $config = $handler->createConfig($appConfig['handlers.defaults']);
                $config->merge($adminConfig['handlers.defaults']);

                if (!empty($adminConfig['handlers.maintenance'])) {
                    $config->merge($adminConfig['handlers.maintenance']);
                }

                $handler->setConfig($config)->init();
            }

            return $handler;
        });

        return $next($request, $response);
    }

    /**
     * @param string $path The path to check.
     * @return boolean
     */
    private function isPathAdmin($path)
    {
        $path = ltrim($path, '/');
        if ($path === 'admin') {
            return true;
        }

        if (substr($path, 0, 6) === 'admin/') {
            return true;
        }

        return false;
    }
}
