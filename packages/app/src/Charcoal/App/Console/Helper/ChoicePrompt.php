<?php

namespace Charcoal\App\Console\Helper;

use Symfony\Component\Console\Cursor;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Terminal;

/**
 * Ask the user to pick one item in a list.
 *
 * In a terminal, the arrow keys move the selection and Enter picks it.
 * Typing a number picks that item at once, unless a longer number starts
 * with it (with 12 items, "2" picks at once; "1" waits for Enter or a second digit).
 *
 * Without a terminal (piped input, tests, no `stty`), a standard
 * {@see ChoiceQuestion} is asked instead.
 */
class ChoicePrompt
{
    /**
     * @var boolean|null
     */
    private $rawMode;

    /**
     * @param boolean|null $rawMode Whether to read single keys: NULL to detect it,
     *     TRUE to force it without changing the terminal settings (for tests).
     */
    public function __construct(?bool $rawMode = null)
    {
        $this->rawMode = $rawMode;
    }

    /**
     * @param  InputInterface  $input    The console input.
     * @param  OutputInterface $output   The console output.
     * @param  string          $question The question.
     * @param  string[]        $choices  The items, as a list.
     * @param  integer         $default  The index of the item selected at first.
     * @throws MissingInputException If the user aborts (Ctrl+C) or the input ends.
     * @return string The chosen item.
     */
    public function ask(
        InputInterface $input,
        OutputInterface $output,
        string $question,
        array $choices,
        int $default = 0
    ): string {
        $choices = array_values($choices);
        $default = isset($choices[$default]) ? $default : 0;

        if (!$input->isInteractive() || count($choices) < 2) {
            return (string)$choices[$default];
        }

        $stream = ($input instanceof StreamableInputInterface) ? $input->getStream() : null;
        $stream = $stream ?: STDIN;

        $rawMode = ($this->rawMode ?? $this->canReadKeys($stream));
        if (!$rawMode) {
            $io = new SymfonyStyle($input, $output);
            return (string)$io->askQuestion(new ChoiceQuestion($question, $choices, $default));
        }

        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }

        $sttyMode = null;
        if ($this->rawMode === null) {
            // Read each key without echo; Ctrl+C is read as a key, to restore the terminal first.
            $sttyMode = shell_exec('stty -g');
            shell_exec('stty -icanon -echo -isig');
        }

        $cursor = new Cursor($output, $stream);
        $cursor->hide();

        try {
            return $this->select($output, $cursor, $stream, $question, $choices, $default);
        } finally {
            $cursor->show();
            if ($sttyMode !== null) {
                shell_exec('stty ' . trim($sttyMode));
            }
        }
    }

    /**
     * @param  OutputInterface $output   The console output.
     * @param  Cursor          $cursor   The terminal cursor.
     * @param  resource        $stream   The input stream.
     * @param  string          $question The question.
     * @param  string[]        $choices  The items.
     * @param  integer         $selected The index selected at first.
     * @throws MissingInputException If the user aborts (Ctrl+C) or the input ends.
     * @return string
     */
    private function select(
        OutputInterface $output,
        Cursor $cursor,
        $stream,
        string $question,
        array $choices,
        int $selected
    ): string {
        $count  = count($choices);
        $digits = '';

        $output->writeln('');
        $output->writeln(sprintf(
            ' <info>%s</info> <comment>(↑/↓ and Enter, or type a number)</comment>',
            $question
        ));
        $this->render($output, $choices, $selected);

        while (true) {
            $key = fread($stream, 1);
            if ($key === false || $key === '' || $key === "\x03") {
                throw new MissingInputException('Aborted.');
            }

            if ($key === "\033") {
                $key .= (string)fread($stream, 2);
                if (in_array($key, [ "\033[A", "\033OA" ], true)) {
                    $selected = (($selected - 1 + $count) % $count);
                } elseif (in_array($key, [ "\033[B", "\033OB" ], true)) {
                    $selected = (($selected + 1) % $count);
                }
                $digits = '';
            } elseif ($key === "\n" || $key === "\r") {
                break;
            } elseif (ctype_digit($key)) {
                $digits = ($this->matchDigits($digits . $key, $count) ?? $this->matchDigits($key, $count) ?? '');
                if ($digits === '') {
                    continue;
                }
                if (isset($choices[(int)$digits])) {
                    $selected = (int)$digits;
                }
                if ($this->isUniqueIndex($digits, $count)) {
                    $this->rerender($output, $cursor, $choices, $selected);
                    break;
                }
            } elseif ($key === "\177" || $key === "\010") {
                $digits = '';
            } else {
                continue;
            }

            $this->rerender($output, $cursor, $choices, $selected);
        }

        // Replace the list with the answer.
        $cursor->moveUp($count);
        $cursor->moveToColumn(1);
        $cursor->clearOutput();
        $output->writeln(sprintf('  <comment>›</comment> %s', $choices[$selected]));
        $output->writeln('');

        return (string)$choices[$selected];
    }

    /**
     * @param  string  $digits The digits typed so far.
     * @param  integer $count  The number of items.
     * @return string|null The digits, or NULL if no index starts with them.
     */
    private function matchDigits(string $digits, int $count): ?string
    {
        if ($digits !== '0' && $digits[0] === '0') {
            return null;
        }

        for ($i = 0; $i < $count; $i++) {
            if (strpos((string)$i, $digits) === 0) {
                return $digits;
            }
        }

        return null;
    }

    /**
     * Whether the digits name an index and no other index starts with them.
     *
     * @param  string  $digits The digits typed so far.
     * @param  integer $count  The number of items.
     * @return boolean
     */
    private function isUniqueIndex(string $digits, int $count): bool
    {
        if ((int)$digits >= $count) {
            return false;
        }

        for ($i = 0; $i < $count; $i++) {
            if ((string)$i !== $digits && strpos((string)$i, $digits) === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  OutputInterface $output   The console output.
     * @param  string[]        $choices  The items.
     * @param  integer         $selected The selected index.
     * @return void
     */
    private function render(OutputInterface $output, array $choices, int $selected): void
    {
        foreach ($choices as $i => $choice) {
            if ($i === $selected) {
                $output->writeln(sprintf('  <info>› [%d] %s</info>', $i, $choice));
            } else {
                $output->writeln(sprintf('    [<comment>%d</comment>] %s', $i, $choice));
            }
        }
    }

    /**
     * @param  OutputInterface $output   The console output.
     * @param  Cursor          $cursor   The terminal cursor.
     * @param  string[]        $choices  The items.
     * @param  integer         $selected The selected index.
     * @return void
     */
    private function rerender(OutputInterface $output, Cursor $cursor, array $choices, int $selected): void
    {
        $cursor->moveUp(count($choices));
        $cursor->moveToColumn(1);
        $cursor->clearOutput();
        $this->render($output, $choices, $selected);
    }

    /**
     * @param  resource $stream The input stream.
     * @return boolean Whether single keys can be read from the stream.
     */
    private function canReadKeys($stream): bool
    {
        return (
            DIRECTORY_SEPARATOR === '/' &&
            function_exists('stream_isatty') &&
            stream_isatty($stream) &&
            Terminal::hasSttyAvailable()
        );
    }
}
