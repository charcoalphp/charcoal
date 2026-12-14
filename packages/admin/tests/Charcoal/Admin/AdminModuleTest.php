<?php

namespace Charcoal\Tests\Admin;

use Charcoal\Admin\AdminModule;
use Charcoal\Admin\Console\Command\CacheClearCommand;
use Charcoal\Admin\Console\Command\DbInstallCommand;
use Charcoal\Admin\Console\Command\DbSyncCommand;
use Charcoal\Admin\Console\Command\MakeModelCommand;
use Charcoal\Admin\Console\Command\MetadataValidateCommand;
use Charcoal\Admin\Console\Command\ModelDescribeCommand;
use Charcoal\Admin\Console\Command\ModelListCommand;
use Charcoal\Admin\Console\Command\UserListCommand;
use Charcoal\Admin\Console\Command\UserRoleListCommand;
use Charcoal\App\AppConfig;
use Charcoal\Tests\AbstractTestCase;
use Pimple\Container;

/**
 * @coversDefaultClass \Charcoal\Admin\AdminModule
 */
class AdminModuleTest extends AbstractTestCase
{
    /**
     * @param  array $config The app config data.
     * @return Container
     */
    private function createContainer(array $config = []): Container
    {
        $container = new Container();
        $container['config'] = new AppConfig(array_replace([
            'base_path' => dirname(__DIR__, 3),
        ], $config));
        $container['console/scripts'] = function () {
            return [ 'app/script' => [ 'ident' => 'app/script' ] ];
        };
        $container['console/script-setups'] = function () {
            return [];
        };
        $container['console/commands'] = function () {
            return [];
        };
        $container['console/routes'] = function () {
            return [];
        };

        return $container;
    }

    /**
     * @covers ::registerConsole
     * @return void
     */
    public function testRegisterConsoleAddsAdminScripts()
    {
        $container = $this->createContainer();
        AdminModule::registerConsole($container);

        $scripts = $container['console/scripts'];

        $this->assertArrayHasKey('app/script', $scripts);
        $this->assertArrayHasKey('admin/user/create', $scripts);
        $this->assertArrayHasKey('admin/object/table/alter', $scripts);
        $this->assertArrayHasKey('admin/notification/minute', $scripts);
        $this->assertSame('charcoal/admin/script/user/create', $scripts['admin/user/create']['ident']);
        $this->assertSame('Create an admin user.', $scripts['admin/user/create']['description']);
        $this->assertSame('user:create', $scripts['admin/user/create']['command']);
        $this->assertSame('object:list', $scripts['admin/objects']['command']);
    }

    /**
     * @covers ::registerConsole
     * @return void
     */
    public function testRegisterConsoleReadsExtraAdminConfigs()
    {
        $container = $this->createContainer([
            'admin' => [
                'routes' => [
                    'scripts' => [
                        'project/run' => [ 'ident' => 'project/script/run' ],
                    ],
                ],
            ],
            // Relative to the base path (packages/admin).
            'admin_config' => [ '../attachment/config/admin.json' ],
        ]);
        AdminModule::registerConsole($container);

        $scripts = $container['console/scripts'];

        $this->assertArrayHasKey('admin/project/run', $scripts);
        $this->assertArrayHasKey('admin/attachment/migrate', $scripts);
        $this->assertArrayHasKey('admin/attachment/cleanup', $scripts);
        $this->assertArrayHasKey('admin/user/create', $scripts);

        // The app config is left as is.
        $this->assertArrayNotHasKey('attachment/migrate', ($container['config']['admin.routes.scripts'] ?? []));
    }

    /**
     * @covers ::registerConsole
     * @return void
     */
    public function testRegisterConsoleAddsAdminSetup()
    {
        $container = $this->createContainer();
        AdminModule::registerConsole($container);

        $setups = $container['console/script-setups'];
        $this->assertArrayHasKey('admin', $setups);
        $this->assertSame([ AdminModule::class, 'setUpConsoleServices' ], $setups['admin']);
        $this->assertIsCallable($setups['admin']);

        // The admin services are only registered when the setup runs.
        $this->assertFalse(isset($container['admin/config']));
    }

    /**
     * @covers ::registerConsole
     * @return void
     */
    public function testRegisterConsoleAddsAdminRoutes()
    {
        $container = $this->createContainer();
        AdminModule::registerConsole($container);

        $routes = [];
        foreach ($container['console/routes'] as $route) {
            $routes[$route['type'] . ' ' . $route['path']] = $route;
        }

        $this->assertArrayHasKey('template /admin/login', $routes);
        $this->assertSame('charcoal/admin/template/login', $routes['template /admin/login']['controller']);
        $this->assertSame([ 'GET' ], $routes['template /admin/login']['methods']);
        $this->assertSame('admin', $routes['template /admin/login']['module']);
        $this->assertArrayHasKey('template /admin[/[home]]', $routes);
        $this->assertArrayHasKey('action /admin/login', $routes);
        $this->assertSame([ 'POST' ], $routes['action /admin/login']['methods']);
        $this->assertArrayHasKey('script admin/user/create', $routes);
    }

    /**
     * @covers ::registerConsole
     * @return void
     */
    public function testRegisterConsoleAddsCommands()
    {
        $container = $this->createContainer();
        AdminModule::registerConsole($container);

        $this->assertSame([
            CacheClearCommand::class,
            DbInstallCommand::class,
            DbSyncCommand::class,
            MakeModelCommand::class,
            MetadataValidateCommand::class,
            ModelDescribeCommand::class,
            ModelListCommand::class,
            UserListCommand::class,
            UserRoleListCommand::class,
        ], $container['console/commands']);
    }

    /**
     * @covers ::registerConsole
     * @return void
     */
    public function testRegisterConsoleAddsInstallTypes()
    {
        $container = $this->createContainer([
            'admin' => [
                'install_types' => [
                    'charcoal/object/object-revision' => false,
                    'project/object/thing'            => true,
                ],
            ],
            // Relative to the base path (packages/admin).
            'admin_config' => [ '../attachment/config/admin.json' ],
        ]);
        AdminModule::registerConsole($container);

        $types = $container['admin/install-types'];

        $this->assertContains('charcoal/admin/user', $types);
        $this->assertContains('charcoal/object/object-route', $types);
        $this->assertContains('charcoal/attachment/object/attachment', $types);
        $this->assertContains('charcoal/attachment/object/join', $types);
        $this->assertContains('project/object/thing', $types);
        $this->assertNotContains('charcoal/object/object-revision', $types);
    }
}
