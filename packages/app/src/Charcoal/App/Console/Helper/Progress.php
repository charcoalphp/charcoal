<?php

namespace Charcoal\App\Console\Helper;

use Charcoal\App\Console\Style\CharcoalStyle;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A progress bar for steps with a known count, for example tables to sync.
 *
 * Drawn on one line of the error output (STDERR), like the {@see Loader},
 * so piped output stays clean. Only shown in a terminal. The bar is in the
 * Charcoal blue with a 🚂 head (`>` without Unicode):
 *
 *     Syncing tables ━━━━━━━━━━🚂────────────── 12/48 charcoal_users
 *
 * Call {@see self::clear()} before writing other output; the next
 * {@see self::advance()} draws the bar again.
 */
class Progress
{
    /**
     * The bar's width, in characters.
     */
    private const WIDTH = 24;

    /**
     * @var OutputInterface
     */
    private $output;

    /**
     * @var string
     */
    private $message;

    /**
     * @var integer
     */
    private $max;

    /**
     * @var integer
     */
    private $current = 0;

    /**
     * @var string
     */
    private $detail = '';

    /**
     * @var boolean
     */
    private $unicode;

    /**
     * @var boolean
     */
    private $enabled;

    /**
     * @var boolean
     */
    private $started = false;

    /**
     * @param OutputInterface $output  The console output.
     * @param string          $message What is being done, for example "Syncing tables".
     * @param integer         $max     The number of steps.
     * @param boolean         $unicode Whether the terminal can show Unicode characters.
     */
    public function __construct(OutputInterface $output, string $message, int $max, bool $unicode = true)
    {
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }

        $this->output  = $output;
        $this->message = $message;
        $this->max     = max(0, $max);
        $this->unicode = $unicode;
        $this->enabled = ($output->isDecorated() && $output->getVerbosity() > OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * @return boolean Whether the bar is shown at all.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return integer The steps done so far.
     */
    public function getCurrent(): int
    {
        return $this->current;
    }

    /**
     * @return void
     */
    public function start(): void
    {
        $this->started = true;
        $this->draw();
    }

    /**
     * Count steps as done and draw the bar.
     *
     * @param  integer $steps The number of steps done.
     * @return void
     */
    public function advance(int $steps = 1): void
    {
        $this->current = min($this->max, ($this->current + $steps));
        $this->draw();
    }

    /**
     * Show what the current step is about (for example a table name), after the count.
     *
     * @param  string $detail The detail, or an empty string.
     * @return void
     */
    public function setDetail(string $detail): void
    {
        $this->detail = $detail;
        $this->draw();
    }

    /**
     * Clear the line, so other output can be written. The next draw shows the bar again.
     *
     * @return void
     */
    public function clear(): void
    {
        if ($this->enabled && $this->started) {
            $this->output->write("\r\033[2K");
        }
    }

    /**
     * Clear the line and stop the bar.
     *
     * @return void
     */
    public function stop(): void
    {
        $this->clear();
        $this->started = false;
    }

    /**
     * Build the bar, without the message and the count.
     *
     * @return string
     */
    public function bar(): string
    {
        $filled = ($this->max > 0) ? (int)floor(self::WIDTH * $this->current / $this->max) : self::WIDTH;

        if ($this->unicode) {
            // The emoji takes two columns.
            $head  = '🚂';
            $done  = str_repeat('━', max(0, ($filled - 2)));
            $empty = str_repeat('─', (self::WIDTH - max(2, $filled)));
        } else {
            $head  = '>';
            $done  = str_repeat('=', max(0, ($filled - 1)));
            $empty = str_repeat('-', (self::WIDTH - max(1, $filled)));
        }

        return sprintf('<fg=%s>%s</>%s<fg=gray>%s</>', CharcoalStyle::BRAND_COLOR, $done, $head, $empty);
    }

    /**
     * @return void
     */
    private function draw(): void
    {
        if (!$this->enabled || !$this->started) {
            return;
        }

        $this->output->write(sprintf(
            "\r\033[2K %s %s %d/%d%s",
            $this->message,
            $this->bar(),
            $this->current,
            $this->max,
            ($this->detail === '') ? '' : ' <fg=gray>' . OutputFormatter::escape($this->detail) . '</>'
        ));
    }
}
