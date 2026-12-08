<?php

namespace Charcoal\Tests\App\Console\Script;

use Charcoal\App\Console\Script\ClimateDefinitionMapper;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Application;

class ClimateDefinitionMapperTest extends AbstractTestCase
{
    /**
     * The base `AbstractScript` arguments.
     *
     * @return array
     */
    private function baseArguments(): array
    {
        return [
            'help'        => [ 'prefix' => 'h', 'longPrefix' => 'help', 'noValue' => true ],
            'quiet'       => [ 'prefix' => 'q', 'longPrefix' => 'quiet', 'noValue' => true ],
            'verbose'     => [ 'prefix' => 'v', 'longPrefix' => 'verbose', 'noValue' => true ],
            'interactive' => [ 'prefix' => 'i', 'longPrefix' => 'interactive', 'noValue' => true ],
            'dry_run'     => [ 'longPrefix' => 'dry-run', 'noValue' => true ],
        ];
    }

    private function createMapper(): ClimateDefinitionMapper
    {
        return new ClimateDefinitionMapper((new Application())->getDefinition());
    }

    public function testBaseArguments()
    {
        $result = $this->createMapper()->map($this->baseArguments());
        $definition = $result->getDefinition();

        // Covered by Symfony's global options.
        $this->assertFalse($definition->hasOption('help'));
        $this->assertFalse($definition->hasOption('quiet'));
        $this->assertFalse($definition->hasOption('verbose'));

        $this->assertSame('i', $definition->getOption('interactive')->getShortcut());
        $this->assertFalse($definition->getOption('interactive')->acceptValue());
        $this->assertTrue($definition->hasOption('dry-run'));

        $this->assertSame([], $result->getNotes());
        $this->assertSame([ 'i' ], $result->getShortcuts());
        $this->assertFalse($result->usesShortcut('h'));
    }

    public function testOptions()
    {
        $definition = $this->createMapper()->map([
            'email' => [
                'prefix'      => 'e',
                'longPrefix'  => 'email',
                'description' => 'The user email',
                'required'    => true,
            ],
            'max' => [
                'longPrefix'   => 'max-level',
                'description'  => 'Maximum level.',
                'defaultValue' => 2,
                'castTo'       => 'int',
            ],
            'force' => [
                'longPrefix'   => 'force',
                'noValue'      => true,
                'defaultValue' => true,
            ],
            'types' => [
                'longPrefix'   => 'types',
                'defaultValue' => [ 'a', 'b' ],
            ],
            'callback' => [
                'longPrefix'   => 'callback',
                'defaultValue' => function () {
                    return 'x';
                },
            ],
            'name' => [
                'longPrefix' => 'name',
                'prompt'     => 'Who?',
            ],
            'short' => [
                'prefix' => 'x',
            ],
        ])->getDefinition();

        $email = $definition->getOption('email');
        $this->assertSame('e', $email->getShortcut());
        $this->assertTrue($email->isValueRequired());
        $this->assertSame('The user email (required)', $email->getDescription());

        $max = $definition->getOption('max-level');
        $this->assertTrue($max->isValueRequired());
        $this->assertSame(2, $max->getDefault());
        $this->assertSame('Maximum level.', $max->getDescription());

        // Symfony refuses a default for options without a value.
        $force = $definition->getOption('force');
        $this->assertFalse($force->acceptValue());
        $this->assertFalse($force->getDefault());

        $this->assertSame([ 'a', 'b' ], $definition->getOption('types')->getDefault());
        $this->assertNull($definition->getOption('callback')->getDefault());
        $this->assertSame('(asked with --interactive)', $definition->getOption('name')->getDescription());

        // Only a short form: named after the argument.
        $short = $definition->getOption('short');
        $this->assertSame('x', $short->getShortcut());
        $this->assertSame('(only as -x)', $short->getDescription());
    }

    public function testPositionalArguments()
    {
        $definition = $this->createMapper()->map([
            'source' => [
                'description' => 'The source.',
                'required'    => true,
            ],
            'target' => [
                'description'  => 'The target.',
                'defaultValue' => 'out',
            ],
            'extra' => [
                'description' => 'Required after an optional one.',
                'required'    => true,
            ],
        ])->getDefinition();

        $this->assertSame([ 'source', 'target', 'extra' ], array_keys($definition->getArguments()));

        $source = $definition->getArgument('source');
        $this->assertTrue($source->isRequired());
        $this->assertSame('The source.', $source->getDescription());

        $target = $definition->getArgument('target');
        $this->assertFalse($target->isRequired());
        $this->assertSame('out', $target->getDefault());

        // Symfony refuses a required argument after an optional one.
        $extra = $definition->getArgument('extra');
        $this->assertFalse($extra->isRequired());
        $this->assertSame('Required after an optional one. (required)', $extra->getDescription());
    }

    /**
     * @dataProvider provideShortcutClashes
     */
    public function testShortcutClashes(string $shortcut)
    {
        $result = $this->createMapper()->map([
            'thing' => [
                'prefix'      => $shortcut,
                'longPrefix'  => 'thing',
                'description' => 'A thing',
            ],
        ]);

        $option = $result->getDefinition()->getOption('thing');
        $this->assertNull($option->getShortcut());
        $this->assertSame(sprintf('A thing (-%s for this script)', $shortcut), $option->getDescription());
        $this->assertTrue($result->usesShortcut($shortcut));
        $this->assertTrue($result->usesShortcut('-' . $shortcut));
    }

    public function provideShortcutClashes(): array
    {
        return [
            'help'           => [ 'h' ],
            'quiet'          => [ 'q' ],
            'verbose'        => [ 'v' ],
            'version'        => [ 'V' ],
            'no-interaction' => [ 'n' ],
        ];
    }

    /**
     * @dataProvider provideNameClashes
     */
    public function testNameClashes(string $name)
    {
        $result = $this->createMapper()->map([
            'thing' => [
                'longPrefix'  => $name,
                'description' => 'Something else',
            ],
        ]);

        $this->assertFalse($result->getDefinition()->hasOption('thing'));
        $this->assertSame([], $result->getDefinition()->getOptions());
        $this->assertSame(
            [ sprintf('--%s is read by the script, with its own meaning: Something else.', $name) ],
            $result->getNotes()
        );
    }

    public function provideNameClashes(): array
    {
        return [
            'help'           => [ 'help' ],
            'quiet'          => [ 'quiet' ],
            'version'        => [ 'version' ],
            'ansi'           => [ 'ansi' ],
            'no-ansi'        => [ 'no-ansi' ],
            'no-interaction' => [ 'no-interaction' ],
        ];
    }

    public function testVerboseWithAnotherMeaning()
    {
        // Same as the check-links script.
        $arguments = $this->baseArguments();
        $arguments['verbose'] = [
            'prefix'       => 'v',
            'longPrefix'   => 'verbose',
            'description'  => 'When verbose is disabled, only errors are shown.',
            'defaultValue' => true,
        ];

        $result = $this->createMapper()->map($arguments);

        $this->assertFalse($result->getDefinition()->hasOption('verbose'));
        $this->assertSame(
            [ '-v, --verbose is read by the script, with its own meaning: '
                . 'When verbose is disabled, only errors are shown. Default: true.' ],
            $result->getNotes()
        );
        $this->assertTrue($result->usesShortcut('v'));
    }

    public function testHardShortcut()
    {
        // Same as the attachment cleanup script, where h also means hard.
        $arguments = $this->baseArguments();
        $arguments['hard'] = [
            'prefix'      => 'h',
            'longPrefix'  => 'hard',
            'description' => 'Unlink concerned files',
            'noValue'     => true,
        ];

        $result = $this->createMapper()->map($arguments);

        $this->assertNull($result->getDefinition()->getOption('hard')->getShortcut());
        $this->assertSame(
            'Unlink concerned files (-h for this script)',
            $result->getDefinition()->getOption('hard')->getDescription()
        );
        $this->assertTrue($result->usesShortcut('h'));
    }

    public function testDuplicatesAreSkipped()
    {
        $definition = $this->createMapper()->map([
            'one' => [ 'prefix' => 'o', 'longPrefix' => 'one' ],
            'two' => [ 'prefix' => 'o', 'longPrefix' => 'one' ],
            'three' => [ 'prefix' => 'o', 'longPrefix' => 'three' ],
            'invalid' => 'not an array',
        ])->getDefinition();

        $this->assertSame([ 'one', 'three' ], array_keys($definition->getOptions()));
        $this->assertSame('o', $definition->getOption('one')->getShortcut());
        $this->assertNull($definition->getOption('three')->getShortcut());
    }
}
