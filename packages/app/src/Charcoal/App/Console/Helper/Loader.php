<?php

namespace Charcoal\App\Console\Helper;

use Charcoal\App\Console\Style\CharcoalStyle;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A spinner shown while a slow step runs.
 *
 * PHP runs one thing at a time, so the spinner only moves when the task
 * calls {@see self::tick()} (for example once per file or table).
 *
 * It writes to STDERR when possible, so piped output stays clean, and only
 * when that stream is a decorated terminal and the output is not quiet.
 * The line is cleared by {@see self::stop()}. Do not write other output
 * while the loader runs: call {@see self::clear()} first.
 */
class Loader
{
    private const FRAMES_UNICODE = [ '⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏' ];
    private const FRAMES_ASCII   = [ '-', '\\', '|', '/' ];

    /**
     * Seconds between two frames.
     */
    private const INTERVAL = 0.08;

    /**
     * Seconds before the elapsed time is shown.
     */
    private const SHOW_TIME_AFTER = 1.0;

    /**
     * @var OutputInterface
     */
    private $output;

    /**
     * @var string
     */
    private $message;

    /**
     * @var string[]
     */
    private $frames;

    /**
     * @var string
     */
    private $ellipsis;

    /**
     * @var boolean
     */
    private $enabled;

    /**
     * @var integer
     */
    private $frame = 0;

    /**
     * @var float|null
     */
    private $startTime;

    /**
     * @var float
     */
    private $lastDraw = 0.0;

    /**
     * @param OutputInterface $output  The console output.
     * @param string          $message What is being done, for example "Reading metadata".
     * @param boolean         $unicode Whether the terminal can show Unicode characters.
     */
    public function __construct(OutputInterface $output, string $message, bool $unicode = true)
    {
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }

        $this->output   = $output;
        $this->message  = $message;
        $this->frames   = $unicode ? self::FRAMES_UNICODE : self::FRAMES_ASCII;
        $this->ellipsis = $unicode ? '…' : '...';
        $this->enabled  = ($output->isDecorated() && $output->getVerbosity() > OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * @return boolean Whether the loader is shown at all.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @return void
     */
    public function start(): void
    {
        $this->startTime = microtime(true);
        $this->draw();
    }

    /**
     * Move the spinner, if enough time passed since the last frame.
     *
     * @return void
     */
    public function tick(): void
    {
        if (!$this->enabled || $this->startTime === null) {
            return;
        }

        if ((microtime(true) - $this->lastDraw) < self::INTERVAL) {
            return;
        }

        $this->frame = (($this->frame + 1) % count($this->frames));
        $this->draw();
    }

    /**
     * @param  string $message The new message.
     * @return void
     */
    public function setMessage(string $message): void
    {
        $this->message = $message;
        $this->draw();
    }

    /**
     * Clear the line, so other output can be written. The next tick draws it again.
     *
     * @return void
     */
    public function clear(): void
    {
        if ($this->enabled) {
            $this->output->write("\r\033[2K");
        }
    }

    /**
     * Clear the line and stop the loader.
     *
     * @return void
     */
    public function stop(): void
    {
        $this->clear();
        $this->startTime = null;
    }

    /**
     * @return void
     */
    private function draw(): void
    {
        if (!$this->enabled || $this->startTime === null) {
            return;
        }

        $elapsed = (microtime(true) - $this->startTime);
        $time    = '';
        if ($elapsed >= self::SHOW_TIME_AFTER) {
            $time = sprintf(' <fg=gray>(%.1f s)</>', $elapsed);
        }

        $this->output->write(sprintf(
            "\r\033[2K <fg=%s>%s</> %s%s%s",
            CharcoalStyle::BRAND_COLOR,
            OutputFormatter::escape($this->frames[$this->frame]),
            $this->message,
            $this->ellipsis,
            $time
        ));
        $this->lastDraw = microtime(true);
    }
}
