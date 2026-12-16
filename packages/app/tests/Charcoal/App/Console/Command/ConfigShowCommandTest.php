<?php

namespace Charcoal\Tests\App\Console\Command;

use Charcoal\App\AppConfig;
use Charcoal\App\AppContainer;
use Charcoal\App\Console\Command\ConfigShowCommand;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @coversDefaultClass \Charcoal\App\Console\Command\ConfigShowCommand
 */
class ConfigShowCommandTest extends AbstractTestCase
{
    /**
     * @return CommandTester
     */
    private function createTester(): CommandTester
    {
        $config = new AppConfig([
            'base_path'    => sys_get_temp_dir(),
            'project_name' => 'Demo',
            'databases'    => [
                'default' => [
                    'type'     => 'mysql',
                    'hostname' => 'db',
                    'username' => 'demo',
                    'password' => 's3cret',
                ],
            ],
            'apis' => [
                'google' => [
                    'recaptcha' => [
                        'public_key'  => 'pub',
                        'private_key' => 'priv',
                    ],
                ],
                'mailer' => [
                    'api_token' => '',
                ],
            ],
        ]);

        $command = new ConfigShowCommand();
        $command->setContainer(new AppContainer([ 'config' => $config ]));

        return new CommandTester($command);
    }

    public function testShowsAllKeysInSnakeCase()
    {
        $tester = $this->createTester();
        $this->assertSame(0, $tester->execute([]));

        $display = $tester->getDisplay();
        $this->assertStringContainsString('project_name = Demo', $display);
        $this->assertStringContainsString('databases.default.hostname = db', $display);
        $this->assertStringNotContainsString('projectName', $display);
    }

    public function testMasksSecrets()
    {
        $tester = $this->createTester();
        $tester->execute([]);

        $display = $tester->getDisplay();
        $this->assertStringContainsString('databases.default.password = ********', $display);
        $this->assertStringContainsString('apis.google.recaptcha.public_key = ********', $display);
        $this->assertStringContainsString('apis.google.recaptcha.private_key = ********', $display);
        // An empty secret stays empty.
        $this->assertStringContainsString('apis.mailer.api_token = ', $display);
        $this->assertStringNotContainsString('s3cret', $display);
        $this->assertStringNotContainsString('= priv', $display);
    }

    public function testShowsOneKey()
    {
        $tester = $this->createTester();

        $this->assertSame(0, $tester->execute([ 'key' => 'databases.default.hostname' ]));
        $this->assertSame("db\n", $tester->getDisplay());

        $tester->execute([ 'key' => 'databases.default.password' ]);
        $this->assertSame(ConfigShowCommand::MASK . "\n", $tester->getDisplay());

        $tester->execute([ 'key' => 'databases' ]);
        $this->assertStringContainsString('databases.default.type = mysql', $tester->getDisplay());
    }

    public function testJson()
    {
        $tester = $this->createTester();
        $tester->execute([ 'key' => 'databases', '--json' => true ]);

        $data = json_decode($tester->getDisplay(), true);
        $this->assertSame('mysql', $data['default']['type']);
        $this->assertSame(ConfigShowCommand::MASK, $data['default']['password']);
    }

    public function testUnknownKeyFails()
    {
        $tester = $this->createTester();

        $this->assertSame(1, $tester->execute([ 'key' => 'nope.nothing' ]));
        $this->assertStringContainsString('Config key "nope.nothing" is not set.', $tester->getDisplay());
    }
}
