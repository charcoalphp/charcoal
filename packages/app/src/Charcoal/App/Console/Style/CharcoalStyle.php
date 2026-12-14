<?php

namespace Charcoal\App\Console\Style;

use Charcoal\App\Console\Helper\Loader;
use Charcoal\App\Console\Helper\Progress;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The Charcoal console style: Symfony's style with the Charcoal colors.
 *
 * Adds the `<flame>` (Charcoal blue, bold) and `<muted>` (grey) tags,
 * a closing line ({@see self::done()}) and a loader for slow steps
 * ({@see self::loader()}).
 */
class CharcoalStyle extends SymfonyStyle
{
    /**
     * The Charcoal blue, from the logo.
     */
    public const BRAND_COLOR = '#4D84F2';

    /**
     * @var OutputInterface
     */
    private $output;

    /**
     * @param InputInterface  $input  The console input.
     * @param OutputInterface $output The console output.
     */
    public function __construct(InputInterface $input, OutputInterface $output)
    {
        self::registerStyles($output);

        $this->output = $output;

        parent::__construct($input, $output);
    }

    /**
     * Add the Charcoal tags to an output (and its error output).
     *
     * @param  OutputInterface $output The console output.
     * @return void
     */
    public static function registerStyles(OutputInterface $output): void
    {
        self::addStyles($output->getFormatter());

        if ($output instanceof ConsoleOutputInterface) {
            self::addStyles($output->getErrorOutput()->getFormatter());
        }
    }

    /**
     * Whether the terminal can show Unicode characters (symbols, emoji).
     *
     * @return boolean
     */
    public static function supportsUnicode(): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return (getenv('WT_SESSION') !== false || getenv('TERM_PROGRAM') === 'vscode');
        }

        foreach ([ 'LC_ALL', 'LC_CTYPE', 'LANG' ] as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                return (bool)preg_match('/utf-?8/i', $value);
            }
        }

        return false;
    }

    /**
     * Write a title in the Charcoal blue.
     *
     * @param  string $message The title.
     * @return void
     */
    public function title(string $message): void
    {
        $this->newLine();
        $this->writeln(sprintf('<flame>%s</>', $message));
        $width = Helper::width(Helper::removeDecoration($this->getFormatter(), $message));
        $this->writeln(sprintf('<flame>%s</>', str_repeat(self::supportsUnicode() ? '━' : '=', $width)));
        $this->newLine();
    }

    /**
     * Write the closing line of a command, for example "✔ Done in 1.24 s".
     *
     * @param  string|null $elapsed The time the command took, for display.
     * @return void
     */
    public function done(?string $elapsed = null): void
    {
        $this->writeln(sprintf(
            ' <info>%s</info> Done%s',
            self::supportsUnicode() ? '✔' : 'OK',
            ($elapsed === null) ? '' : sprintf(' <muted>in %s</muted>', $elapsed)
        ));
    }

    /**
     * Run a slow task with a loader (spinner) shown while it runs.
     *
     * The task gets the {@see Loader} and should call `$loader->tick()`
     * as it goes. The loader is cleared when the task ends, even on error.
     *
     * @param  string   $message What is being done, for example "Reading metadata".
     * @param  callable $task    The task, called with the loader.
     * @return mixed The task's result.
     */
    public function loader(string $message, callable $task)
    {
        $loader = new Loader($this->output, $message, self::supportsUnicode());
        $loader->start();

        try {
            return $task($loader);
        } finally {
            $loader->stop();
        }
    }

    /**
     * Run steps with a known count, with a progress bar shown while they run.
     *
     * The task gets the {@see Progress} bar and should call `$progress->advance()`
     * after each step, and `$progress->clear()` before writing other output.
     * The bar is cleared when the task ends, even on error.
     *
     * @param  string   $message What is being done, for example "Syncing tables".
     * @param  integer  $max     The number of steps.
     * @param  callable $task    The task, called with the progress bar.
     * @return mixed The task's result.
     */
    public function progress(string $message, int $max, callable $task)
    {
        $progress = new Progress($this->output, $message, $max, self::supportsUnicode());
        $progress->start();

        try {
            return $task($progress);
        } finally {
            $progress->stop();
        }
    }

    /**
     * @param  OutputFormatterInterface $formatter A formatter.
     * @return void
     */
    private static function addStyles(OutputFormatterInterface $formatter): void
    {
        if (!$formatter->hasStyle('flame')) {
            $formatter->setStyle('flame', new OutputFormatterStyle(self::BRAND_COLOR, null, [ 'bold' ]));
        }

        if (!$formatter->hasStyle('muted')) {
            $formatter->setStyle('muted', new OutputFormatterStyle('gray'));
        }
    }
}
