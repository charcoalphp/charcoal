<?php

namespace Charcoal\Tests\Admin\Console\Command;

use Charcoal\Admin\Console\Command\UserListCommand;
use Charcoal\Admin\Console\Command\UserRoleListCommand;
use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\Tests\AbstractTestCase;
use Charcoal\Tests\Admin\ContainerProvider;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests `user:list` and `user:role:list` on SQLite.
 *
 * @covers \Charcoal\Admin\Console\Command\UserListCommand
 * @covers \Charcoal\Admin\Console\Command\UserRoleListCommand
 */
class UserListCommandTest extends AbstractTestCase
{
    /**
     * @var Container
     */
    private $container;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $container = new Container();
        $provider  = new ContainerProvider();
        $provider->registerBaseServices($container);
        $provider->registerViewServiceProvider($container);
        $provider->registerModelServiceProvider($container);
        $provider->registerTranslatorServiceProvider($container);

        $this->container = $container;
    }

    /**
     * Create the tables, with two roles and three users.
     *
     * @return void
     */
    private function addUsers(): void
    {
        $factory = $this->container['model/factory'];

        $roles = [
            [ 'ident' => 'admin', 'name' => 'Administrator', 'superuser' => true, 'position' => 1 ],
            [ 'ident' => 'editor', 'name' => 'Editor', 'parent' => 'admin', 'position' => 2 ],
        ];
        foreach ($roles as $data) {
            $role = $factory->create(UserListCommand::ROLE_TYPE);
            $role->source()->createTable();
            $role->setData($data)->save();
        }

        $users = [
            [
                'email'           => 'zoe@example.com',
                'display_name'    => 'Zoé',
                'roles'           => [ 'admin' ],
                'last_login_date' => '2026-01-02 03:04:05',
            ],
            [ 'email' => 'bob@example.com', 'roles' => [ 'editor', 'ghost' ], 'active' => false ],
            [ 'email' => 'amy@example.com', 'display_name' => 'Amy', 'roles' => [ 'editor' ] ],
        ];
        foreach ($users as $data) {
            $user = $factory->create(UserListCommand::USER_TYPE);
            $user->source()->createTable();
            $user->setData(($data + [ 'active' => true, 'password' => 'x' ]))->save();
        }
    }

    /**
     * @param  AbstractCommand $command The command.
     * @param  array           $input   The command input.
     * @return CommandTester
     */
    private function runCommand(AbstractCommand $command, array $input = []): CommandTester
    {
        $command->setContainer($this->container);

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    /**
     * @return void
     */
    public function testListsUsersByEmail()
    {
        $this->addUsers();

        $tester  = $this->runCommand(new UserListCommand());
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertLessThan(strpos($display, 'bob@'), strpos($display, 'amy@'));
        $this->assertLessThan(strpos($display, 'zoe@'), strpos($display, 'bob@'));
        $this->assertMatchesRegularExpression(
            '/zoe@example\.com +\| Zoé +\| admin +\| yes +\| 2026-01-02 03:04/',
            $display
        );
        $this->assertMatchesRegularExpression('/bob@example\.com +\| +\| editor, ghost +\| no +\| never/', $display);
        $this->assertStringContainsString('3 users', $display);
    }

    /**
     * @return void
     */
    public function testFiltersUsers()
    {
        $this->addUsers();

        $display = $this->runCommand(new UserListCommand(), [ '--role' => 'editor' ])->getDisplay();
        $this->assertStringContainsString('amy@', $display);
        $this->assertStringContainsString('bob@', $display);
        $this->assertStringNotContainsString('zoe@', $display);

        $display = $this->runCommand(new UserListCommand(), [ 'filter' => 'zoé' ])->getDisplay();
        $this->assertStringContainsString('1 user', $display);
    }

    /**
     * @return void
     */
    public function testListsUsersAsJson()
    {
        $this->addUsers();

        $tester = $this->runCommand(new UserListCommand(), [ 'filter' => 'zoe', '--json' => true ]);
        $data   = json_decode($tester->getDisplay(), true);

        $this->assertCount(1, $data);
        $this->assertSame('zoe@example.com', $data[0]['email']);
        $this->assertSame([ 'admin' ], $data[0]['roles']);
        $this->assertTrue($data[0]['active']);
        $this->assertStringStartsWith('2026-01-02T03:04:05', $data[0]['last_login_date']);
    }

    /**
     * @return void
     */
    public function testFailsWithoutTable()
    {
        $tester = $this->runCommand(new UserListCommand());

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Could not load the users', $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testListsRoles()
    {
        $this->addUsers();

        $tester  = $this->runCommand(new UserRoleListCommand());
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertMatchesRegularExpression('/admin +\| Administrator +\| +\| yes +\| 1 /', $display);
        $this->assertMatchesRegularExpression('/editor +\| Editor +\| admin +\| +\| 2 /', $display);
        $this->assertMatchesRegularExpression('/ghost +\| not defined +\|/', $display);
        $this->assertStringContainsString('3 roles', $display);

        $data = json_decode($this->runCommand(new UserRoleListCommand(), [ '--json' => true ])->getDisplay(), true);
        $this->assertSame([ 'admin', 'editor', 'ghost' ], array_column($data, 'ident'));
        $this->assertSame([ 'amy@example.com', 'bob@example.com' ], $data[1]['users']);
        $this->assertFalse($data[2]['defined']);
    }
}
