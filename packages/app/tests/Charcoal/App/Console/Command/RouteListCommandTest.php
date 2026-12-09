<?php

namespace Charcoal\Tests\App\Console\Command;

use Charcoal\App\AppConfig;
use Charcoal\App\AppContainer;
use Charcoal\App\Console\Command\RouteListCommand;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @coversDefaultClass \Charcoal\App\Console\Command\RouteListCommand
 */
class RouteListCommandTest extends AbstractTestCase
{
    private const ROUTES = [
        'templates' => [
            'home'       => [ 'ident' => 'app/template/home', 'route' => '/' ],
            'news/{id}'  => [ 'controller' => 'app/template/news-entry' ],
            'contact'    => [],
            '/old.php'   => [ 'redirect' => '/new' ],
        ],
        'actions' => [
            'contact/send' => [ 'ident' => 'app/action/contact', 'methods' => [ 'post', 'put' ] ],
        ],
        'scripts' => [
            'app/import' => [ 'ident' => 'app/script/import' ],
        ],
    ];

    /**
     * @return CommandTester
     */
    private function createTester(): CommandTester
    {
        $container = new AppContainer([
            'config' => new AppConfig([
                'base_path' => sys_get_temp_dir(),
                'routes'    => self::ROUTES,
            ]),
        ]);
        $container->extend('console/routes', function (array $routes) {
            return array_merge($routes, RouteListCommand::routesFromConfig([
                'templates' => [ 'home' => [ 'ident' => 'admin/home', 'route' => '[/[home]]' ] ],
            ], 'admin', 'admin'));
        });

        $command = new RouteListCommand();
        $command->setContainer($container);

        return new CommandTester($command);
    }

    public function testRoutesFromConfig()
    {
        $routes = RouteListCommand::routesFromConfig(self::ROUTES);

        $this->assertSame([
            [ 'template', '/', [ 'GET' ], 'app/template/home' ],
            [ 'template', '/news/{id}', [ 'GET' ], 'app/template/news-entry' ],
            [ 'template', '/contact', [ 'GET' ], 'contact' ],
            [ 'template', '/old.php', [ 'GET' ], null ],
            [ 'action', '/contact/send', [ 'POST', 'PUT' ], 'app/action/contact' ],
            [ 'script', 'app/import', [], 'app/script/import' ],
        ], array_map(function (array $route) {
            return [ $route['type'], $route['path'], $route['methods'], $route['controller'] ];
        }, $routes));

        $prefixed = RouteListCommand::routesFromConfig([
            'templates' => [ 'home' => [ 'route' => '[/[home]]' ], 'login' => [] ],
            'scripts'   => [ 'user/create' => [] ],
        ], 'admin', 'admin');

        $this->assertSame(
            [ '/admin[/[home]]', '/admin/login', 'admin/user/create' ],
            array_column($prefixed, 'path')
        );
        $this->assertSame('admin', $prefixed[0]['module']);
        $this->assertSame('/new', $routes[3]['redirect']);

        $translated = RouteListCommand::routesFromConfig([
            'templates' => [ 'old' => [ 'redirect' => [ 'fr' => '/nouveau', 'en' => '/new' ] ] ],
        ]);
        $this->assertSame('/nouveau', $translated[0]['redirect']);
    }

    public function testListsAppAndModuleRoutes()
    {
        $tester = $this->createTester();
        $this->assertSame(0, $tester->execute([ '--module' => 'all' ]));

        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression(
            '#template\s+\|\s+GET\s+\|\s+/news/\{id\}\s+\|\s+app/template/news-entry#',
            $display
        );
        $this->assertMatchesRegularExpression('#action\s+\|\s+POST\|PUT\s+\|\s+/contact/send#', $display);
        $this->assertMatchesRegularExpression('#script\s+\|\s+CLI\s+\|\s+app/import#', $display);
        $this->assertStringContainsString('/admin[/[home]]', $display);
        $this->assertMatchesRegularExpression('#/old\.php\s+\|\s+redirect to /new#', $display);
        $this->assertStringContainsString('7 routes', $display);
    }

    public function testFiltersByTypeAndText()
    {
        $tester = $this->createTester();

        $tester->execute([ '--type' => 'actions' ]);
        $this->assertStringContainsString('/contact/send', $tester->getDisplay());
        $this->assertStringNotContainsString('/news/{id}', $tester->getDisplay());
        $this->assertStringContainsString('1 route', $tester->getDisplay());

        $tester->execute([ 'filter' => 'news' ]);
        $this->assertStringContainsString('/news/{id}', $tester->getDisplay());
        $this->assertStringNotContainsString('/contact', $tester->getDisplay());

        $this->assertSame(2, $tester->execute([ '--type' => 'page' ]));
        $this->assertStringContainsString('Unknown route type "page"', $tester->getDisplay());
    }

    public function testShowsAppRoutesByDefault()
    {
        $tester = $this->createTester();
        $this->assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('App (6)', $display);
        $this->assertStringNotContainsString('/admin', $display);
        $this->assertStringContainsString(
            '6 routes (Admin routes not shown: use --module=admin or --module=all)',
            $display
        );

        $tester->execute([ '--json' => true ]);
        $this->assertSame([ null ], array_unique(array_column(json_decode($tester->getDisplay(), true), 'module')));
    }

    public function testGroupsRoutesByModule()
    {
        $tester = $this->createTester();
        $tester->execute([ '--module' => 'ALL' ]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('7 routes', $display);
        $this->assertStringNotContainsString('not shown', $display);
        $this->assertMatchesRegularExpression('/App \(6\)/', $display);
        $this->assertMatchesRegularExpression('/Admin \(1\)/', $display);
        $this->assertLessThan(strpos($display, 'Admin (1)'), strpos($display, 'App (6)'));

        $this->assertSame(0, $tester->execute([ '--module' => 'admin' ]));
        $this->assertStringContainsString('/admin[/[home]]', $tester->getDisplay());
        $this->assertStringNotContainsString('App (', $tester->getDisplay());

        $this->assertSame(2, $tester->execute([ '--module' => 'shop' ]));
        $this->assertStringContainsString('Unknown module "shop". Use one of: app, admin, all.', $tester->getDisplay());
    }

    public function testJson()
    {
        $tester = $this->createTester();
        $tester->execute([ '--type' => 'script', '--json' => true ]);

        $this->assertSame([
            [
                'type'       => 'script',
                'path'       => 'app/import',
                'methods'    => [],
                'controller' => 'app/script/import',
                'redirect'   => null,
                'module'     => null,
            ],
        ], json_decode($tester->getDisplay(), true));
    }
}
