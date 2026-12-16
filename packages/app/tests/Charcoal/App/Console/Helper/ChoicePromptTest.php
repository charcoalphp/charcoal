<?php

namespace Charcoal\Tests\App\Console\Helper;

use Charcoal\App\Console\Helper\ChoicePrompt;
use Charcoal\Tests\AbstractTestCase;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * @covers \Charcoal\App\Console\Helper\ChoicePrompt
 */
class ChoicePromptTest extends AbstractTestCase
{
    private const CHOICES = [ 'Alpha', 'Beta', 'Gamma' ];

    /**
     * @param  string        $keys    The keys typed.
     * @param  string[]|null $choices The items.
     * @param  boolean       $rawMode Whether to read single keys.
     * @return string
     */
    private function ask(string $keys, ?array $choices = null, bool $rawMode = true): string
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $keys);
        rewind($stream);

        $input = new ArrayInput([]);
        $input->setStream($stream);

        return (new ChoicePrompt($rawMode))->ask(
            $input,
            new BufferedOutput(),
            'Pick one?',
            ($choices ?? self::CHOICES)
        );
    }

    /**
     * @return void
     */
    public function testArrowKeysAndEnter()
    {
        $this->assertSame('Alpha', $this->ask("\n"));
        $this->assertSame('Beta', $this->ask("\033[B\n"));
        $this->assertSame('Gamma', $this->ask("\033[A\n"));
        $this->assertSame('Alpha', $this->ask("\033[B\033[B\033[B\n"));
    }

    /**
     * A number is picked at once unless a longer number starts with it.
     *
     * @return void
     */
    public function testNumbers()
    {
        // No Enter after the number: the rest of the input is not read.
        $this->assertSame('Gamma', $this->ask('2'));
        $this->assertSame('Beta', $this->ask('91'));

        $choices = range('a', 'l');
        $this->assertSame('c', $this->ask('2', $choices));
        $this->assertSame('b', $this->ask("1\n", $choices));
        $this->assertSame('l', $this->ask('11', $choices));
        $this->assertSame('b', $this->ask("1\177\033[B\033[A\n", $choices));
    }

    /**
     * @return void
     */
    public function testAbort()
    {
        $this->expectException(MissingInputException::class);
        $this->ask("\033[B\x03");
    }

    /**
     * @return void
     */
    public function testWithoutTerminal()
    {
        $this->assertSame('Gamma', $this->ask("2\n", null, false));
        $this->assertSame('Beta', $this->ask("Beta\n", null, false));

        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $this->assertSame('Beta', (new ChoicePrompt())->ask($input, new BufferedOutput(), 'Pick?', self::CHOICES, 1));
    }
}
