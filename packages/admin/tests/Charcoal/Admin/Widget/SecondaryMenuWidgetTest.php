<?php

namespace Charcoal\Tests\Admin\Widget;

// From Pimple
use Pimple\Container;

// From Slim
use Slim\Http\Environment;
use Slim\Http\Request;
use Slim\Http\Response;
use Slim\Http\Uri;

// From 'charcoal-admin'
use Charcoal\Admin\Widget\SecondaryMenuWidget;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\Admin\ContainerProvider;

/**
 * Class SecondaryMenuWidgetTest
 */
class SecondaryMenuWidgetTest extends AbstractTestCase
{
    /**
     * @var SecondaryMenuWidget
     */
    public $obj;

    /**
     * @return void
     */
    public function setUp(): void
    {
        $container = new Container();
        $containerProvider = new ContainerProvider();
        $containerProvider->registerWidgetDependencies($container);
        $containerProvider->registerWidgetFactory($container);

        $container['request'] = Request::createFromEnvironment(Environment::mock());
        $container['secondary-menu/group/factory'] = $container['widget/factory'];

        $this->obj = new SecondaryMenuWidget([
            'logger' => $container['logger'],
            'container' => $container
        ]);
    }

    /**
     * @return void
     */
    public function testConstructor()
    {
        $this->assertInstanceOf(SecondaryMenuWidget::class, $this->obj);
    }

    /**
     * @return void
     */
    public function testAdminRouteWithBasicAuthCredentials()
    {
        $widget = $this->createWidget([
            'REQUEST_URI' => '/admin/object/collection?obj_type=charcoal/admin/user&collection_ident=self',
            'QUERY_STRING' => 'obj_type=charcoal/admin/user&collection_ident=self',
            'SCRIPT_NAME' => '/index.php',
            'PHP_AUTH_USER' => 'user',
            'PHP_AUTH_PW' => 'secret',
        ]);

        $this->assertSame(
            'object/collection?obj_type=charcoal/admin/user&collection_ident=self',
            $widget->adminRoute()
        );
    }

    /**
     * @return void
     */
    public function testAdminRouteWithSubdirectoryBasePath()
    {
        $widget = $this->createWidget([
            'REQUEST_URI' => '/subdir/admin/object/collection?foo=bar',
            'QUERY_STRING' => 'foo=bar',
            'SCRIPT_NAME' => '/subdir/index.php',
        ], 'https://example.com/subdir/admin/');

        $this->assertSame('object/collection?foo=bar', $widget->adminRoute());
    }

    /**
     * @param  array       $environment Request environment overrides.
     * @param  string|null $adminUrl    Optional admin base URL.
     * @return SecondaryMenuWidget
     */
    private function createWidget(array $environment, ?string $adminUrl = null)
    {
        $container = new Container();
        $containerProvider = new ContainerProvider();
        $containerProvider->registerWidgetDependencies($container);
        $containerProvider->registerWidgetFactory($container);

        $container['request'] = Request::createFromEnvironment(Environment::mock($environment));
        if ($adminUrl !== null) {
            $container['admin/base-url'] = Uri::createFromString($adminUrl);
        }
        $container['secondary-menu/group/factory'] = $container['widget/factory'];

        return new SecondaryMenuWidget([
            'logger' => $container['logger'],
            'container' => $container,
        ]);
    }
}
