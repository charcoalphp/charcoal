<?php

namespace Charcoal\Tests\Admin\Console\Command;

use Charcoal\Admin\Console\Command\MakeModelCommand;
use Charcoal\App\AppConfig;
use Charcoal\Tests\AbstractTestCase;
use Pimple\Container;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests `make:model` in a temporary project.
 *
 * @covers \Charcoal\Admin\Console\Command\MakeModelCommand
 */
class MakeModelCommandTest extends AbstractTestCase
{
    /**
     * @var string
     */
    private $basePath;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->basePath = sys_get_temp_dir() . '/charcoal-make-model-' . uniqid();
        mkdir($this->basePath);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->basePath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->basePath);
    }

    /**
     * @param  array         $input   The command input.
     * @param  string[]|null $answers The answers to the questions, or NULL to run without questions.
     * @return CommandTester
     */
    private function runCommand(array $input, ?array $answers = null, ?Application $application = null): CommandTester
    {
        $basePath  = $this->basePath;
        $container = new Container();
        $container['config'] = function () use ($basePath) {
            return new AppConfig([
                'base_path' => $basePath,
                'locales'   => [
                    'languages'        => [ 'en' => [], 'fr' => [] ],
                    'default_language' => 'fr',
                ],
            ]);
        };

        $command = new MakeModelCommand();
        $command->setContainer($container);
        if ($application !== null) {
            $application->add($command);
        }

        $tester = new CommandTester($command);
        if ($answers !== null) {
            $tester->setInputs($answers);
        }
        $tester->execute($input, [ 'interactive' => ($answers !== null) ]);

        return $tester;
    }

    /**
     * @param  string $type The model type.
     * @return array|null The admin metadata's labels.
     */
    private function labels(string $type): ?array
    {
        $admin = json_decode($this->read('metadata/admin/' . $type . '.json'), true);
        $this->assertIsArray($admin['admin']);

        return ($admin['labels'] ?? null);
    }

    /**
     * @param  string $path A path in the project.
     * @return string
     */
    private function read(string $path): string
    {
        $this->assertFileExists($this->basePath . '/' . $path);

        return (string)file_get_contents($this->basePath . '/' . $path);
    }

    /**
     * @return void
     */
    public function testCreatesModelFiles()
    {
        file_put_contents(
            $this->basePath . '/composer.json',
            '{"autoload":{"psr-4":{"MyApp\\\\":"src/MyApp"}}}'
        );

        $tester = $this->runCommand([ 'name' => 'NewsArticle', '--namespace' => 'MyApp\\Object' ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('db:sync my-app/object/news-article', $tester->getDisplay());

        $class = $this->read('src/MyApp/Object/NewsArticle.php');
        $this->assertStringContainsString('namespace MyApp\\Object;', $class);
        $this->assertStringContainsString('class NewsArticle extends Content', $class);
        $this->assertStringNotContainsString('Routable', $class);

        $metadata = json_decode($this->read('metadata/my-app/object/news-article.json'), true);
        $this->assertSame('my_app_news_articles', $metadata['sources']['default']['table']);
        $this->assertArrayNotHasKey('routable', $metadata);

        $admin = json_decode($this->read('metadata/admin/my-app/object/news-article.json'), true);
        $this->assertSame([ 'fr' => 'News Articles', 'en' => 'News Articles' ], $admin['labels']['name']);
        $this->assertSame('Modifier : News Article', $admin['labels']['edit_item']['fr']);
        $this->assertSame('Edit News Article', $admin['labels']['edit_item']['en']);
        $this->assertSame(
            'my-app/object/news-article',
            $admin['admin']['dashboards']['admin.table']['widgets']['table']['obj_type']
        );

        // A second run leaves the files as they are.
        file_put_contents($this->basePath . '/src/MyApp/Object/NewsArticle.php', 'changed');
        $tester = $this->runCommand([ 'name' => 'NewsArticle', '--namespace' => 'MyApp\\Object' ]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame('changed', $this->read('src/MyApp/Object/NewsArticle.php'));
    }

    /**
     * @return void
     */
    public function testRoutableModel()
    {
        $tester = $this->runCommand([ 'name' => 'Event', '--routable' => true ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        // No composer.json: the class goes in src/ followed by the namespace folders.
        $class = $this->read('src/App/Object/Event.php');
        $this->assertStringContainsString('use RoutableTrait;', $class);
        $this->assertStringContainsString('protected function postUpdate(?array $properties = null)', $class);

        $metadata = json_decode($this->read('metadata/app/object/event.json'), true);
        $this->assertSame('event/', $metadata['routable']['prefix']);
        $this->assertSame('app_events', $metadata['sources']['default']['table']);
    }

    /**
     * @return void
     */
    public function testAttachmentIsAddedToConfig()
    {
        mkdir($this->basePath . '/config');
        file_put_contents(
            $this->basePath . '/config/attachments.json',
            '{"attachments":{"attachables":{"app/attachment/text":{"label":"Texte"}}},"other":{}}'
        );

        $tester = $this->runCommand([
            'name'         => 'Quote',
            '--namespace'  => 'App\\Attachment',
            '--attachment' => true,
        ]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $class    = $this->read('src/App/Attachment/Quote.php');
        $metadata = $this->read('metadata/app/attachment/quote.json');
        $this->assertStringContainsString('class Quote extends Attachment', $class);
        $this->assertStringContainsString('"type": "app/attachment/quote"', $metadata);

        $config = $this->read('config/attachments.json');
        $this->assertStringContainsString('"app/attachment/quote": {', $config);
        $this->assertStringContainsString('"other": {}', $config);
        $this->assertStringContainsString('"label": "Texte"', $config);
    }

    /**
     * Labels typed for each language; the other labels are built from them.
     *
     * @return void
     */
    public function testAsksForLabels()
    {
        $tester = $this->runCommand(
            [ 'name' => 'NewsArticle', '--namespace' => 'App\\Object' ],
            [ 'yes', 'yes', 'Article', 'Articles', '', '', 'no' ]
        );
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $labels = $this->labels('app/object/news-article');
        $this->assertSame([ 'fr' => 'Article', 'en' => 'News Article' ], $labels['singular_name']);
        $this->assertSame([ 'fr' => 'Tous : Articles', 'en' => 'All News Articles' ], $labels['all_items']);
    }

    /**
     * @return void
     */
    public function testLabelsWithoutTranslations()
    {
        $tester = $this->runCommand(
            [ 'name' => 'NewsArticle', '--namespace' => 'App\\Object' ],
            [ 'yes', 'no', 'Article', 'Articles', 'yes', 'Ajouter', '', '', '', '', '' ]
        );
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $labels = $this->labels('app/object/news-article');
        $this->assertSame('Article', $labels['singular_name']);
        $this->assertSame('Ajouter', $labels['create_item']);
        $this->assertSame('Modifier : Article', $labels['edit_item']);

        $this->runCommand([ 'name' => 'Event', '--no-translations' => true ]);
        $this->assertSame('Modifier : Event', $this->labels('app/object/event')['edit_item']);
    }

    /**
     * @return void
     */
    public function testSkipsLabels()
    {
        $this->runCommand([ 'name' => 'NewsArticle', '--namespace' => 'App\\Object' ], [ 'no' ]);
        $this->assertNull($this->labels('app/object/news-article'));

        $this->runCommand([ 'name' => 'Event', '--no-labels' => true ]);
        $this->assertNull($this->labels('app/object/event'));
    }

    /**
     * An application with a `db:sync` command that records the types it was run with.
     *
     * @param  array|null $synced Receives the types.
     * @return Application
     */
    private function applicationWithSync(?array &$synced): Application
    {
        $sync = new class ('db:sync') extends Command {
            /** @var callable */
            public $onRun;

            /** @return void */
            protected function configure()
            {
                $this->addArgument('types', (InputArgument::OPTIONAL | InputArgument::IS_ARRAY));
            }

            /**
             * @param  InputInterface  $input  The console input.
             * @param  OutputInterface $output The console output.
             * @return integer
             */
            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ($this->onRun)($input->getArgument('types'));
                return self::SUCCESS;
            }
        };
        $sync->onRun = function (array $types) use (&$synced) {
            $synced = $types;
        };

        $application = new Application();
        $application->add($sync);

        return $application;
    }

    /**
     * @return void
     */
    public function testSyncsTable()
    {
        $synced = null;
        $this->runCommand([ 'name' => 'Event', '--sync' => true ], null, $this->applicationWithSync($synced));
        $this->assertSame([ 'app/object/event' ], $synced);

        // Asked after the labels; "no" shows the command instead.
        $synced = null;
        $tester = $this->runCommand([ 'name' => 'News' ], [ 'no', 'no' ], $this->applicationWithSync($synced));
        $this->assertNull($synced);
        $this->assertStringContainsString('Next, create its table: db:sync app/object/news', $tester->getDisplay());

        $synced = null;
        $this->runCommand([ 'name' => 'Page' ], [ 'no', 'yes' ], $this->applicationWithSync($synced));
        $this->assertSame([ 'app/object/page' ], $synced);

        // Without questions and without --sync, nothing runs.
        $synced = null;
        $this->runCommand([ 'name' => 'Place' ], null, $this->applicationWithSync($synced));
        $this->assertNull($synced);
    }

    /**
     * @return void
     */
    public function testInvalidInput()
    {
        $this->assertSame(Command::INVALID, $this->runCommand([ 'name' => 'news' ])->getStatusCode());
        $this->assertSame(Command::INVALID, $this->runCommand([])->getStatusCode());
        $this->assertSame(
            Command::INVALID,
            $this->runCommand([ 'name' => 'News', '--routable' => true, '--attachment' => true ])->getStatusCode()
        );
        $this->assertSame(
            Command::INVALID,
            $this->runCommand([ 'name' => 'News', '--namespace' => 'app\\object' ])->getStatusCode()
        );
    }
}
