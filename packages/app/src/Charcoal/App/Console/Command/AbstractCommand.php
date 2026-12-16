<?php

namespace Charcoal\App\Console\Command;

use Charcoal\App\AppConfig;
use Charcoal\App\Console\Application;
use Charcoal\App\Console\Style\CharcoalStyle;
use Charcoal\Factory\FactoryInterface;
use PDO;
use Pimple\Container;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base class for Charcoal console commands.
 *
 * Gives access to the Charcoal container and some helpers
 * for project paths, errors and timing.
 *
 * The container comes from {@see self::setContainer()} if it was set,
 * otherwise from the {@see Application} that runs the command.
 */
abstract class AbstractCommand extends Command
{
    /**
     * @var Container|null
     */
    private $container;

    /**
     * @var CharcoalStyle|null
     */
    private $io;

    /**
     * @var OutputInterface|null
     */
    private $ioOutput;

    /**
     * Start time, in seconds, from {@see self::startTimer()}.
     *
     * @var float|null
     */
    private $startTime;

    /**
     * How many commands are running, to write the closing line once
     * when a command runs another one (see {@see self::run()}).
     *
     * @var integer
     */
    private static $runDepth = 0;

    /**
     * When the time shown on the closing line starts (see {@see self::restartClosingTimer()}).
     *
     * @var float|null
     */
    private $closingStart;

    /**
     * @param  Container $container A service container.
     * @return self
     */
    public function setContainer(Container $container): self
    {
        $this->container = $container;

        return $this;
    }

    /**
     * @throws RuntimeException If no container is available.
     * @return Container
     */
    protected function getContainer(): Container
    {
        if ($this->container === null) {
            $application = $this->getApplication();
            if (!$application instanceof Application) {
                throw new RuntimeException(sprintf(
                    'Command "%s" needs a container: call setContainer() or run it from %s.',
                    (string)$this->getName(),
                    Application::class
                ));
            }

            $this->container = $application->getContainer();
        }

        return $this->container;
    }

    /**
     * @return AppConfig
     */
    protected function getAppConfig(): AppConfig
    {
        return $this->getContainer()['config'];
    }

    /**
     * @return FactoryInterface
     */
    protected function getModelFactory(): FactoryInterface
    {
        return $this->getContainer()['model/factory'];
    }

    /**
     * @return PDO
     */
    protected function getDatabase(): PDO
    {
        return $this->getContainer()['database'];
    }

    /**
     * @return LoggerInterface
     */
    protected function getLogger(): LoggerInterface
    {
        return $this->getContainer()['logger'];
    }

    /**
     * Get the project's base path, or a path inside it.
     *
     * @param  string $path Optional path relative to the base path.
     * @return string
     */
    protected function getBasePath(string $path = ''): string
    {
        return $this->joinPath((string)$this->getAppConfig()['base_path'], $path);
    }

    /**
     * Get the project's public path, or a path inside it.
     *
     * @param  string $path Optional path relative to the public path.
     * @return string
     */
    protected function getPublicPath(string $path = ''): string
    {
        return $this->joinPath((string)$this->getAppConfig()['public_path'], $path);
    }

    /**
     * Get the Charcoal console style for this input and output.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return CharcoalStyle
     */
    protected function io(InputInterface $input, OutputInterface $output): CharcoalStyle
    {
        if ($this->io === null || $this->ioOutput !== $output) {
            $this->io       = new CharcoalStyle($input, $output);
            $this->ioOutput = $output;
        }

        return $this->io;
    }

    /**
     * Run the command, then write the closing line ("✔ Done in 1.24 s") when it succeeds,
     * if the command shows one (see {@see self::showsClosingLine()}).
     *
     * The line is only written in a terminal (see {@see Application::allowsDecoration()}),
     * and only by the first command when a command runs another one.
     *
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer The exit code.
     */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->closingStart = microtime(true);

        self::$runDepth++;
        try {
            $exitCode = parent::run($input, $output);
        } finally {
            self::$runDepth--;
        }

        if (
            $exitCode === self::SUCCESS &&
            self::$runDepth === 0 &&
            $this->showsClosingLine() &&
            Application::allowsDecoration($output)
        ) {
            $this->io($input, $output)->done(self::formatSeconds(microtime(true) - $this->closingStart));
        }

        return $exitCode;
    }

    /**
     * Old names that still run this command, without being listed.
     *
     * Use them when a command replaces a script, to keep the script's route
     * (for example `admin/user/reset-password`): a command that uses a
     * script's route runs instead of the script (see {@see Application::resolveScriptCommands()}).
     * Unlike aliases, old names are not shown by `list`.
     *
     * @return string[]
     */
    public function getOldNames(): array
    {
        return [];
    }

    /**
     * Start the closing line's time from now.
     *
     * Call it once the questions are answered, so the time covers the work only,
     * not the time spent waiting for answers.
     *
     * @return void
     */
    protected function restartClosingTimer(): void
    {
        $this->closingStart = microtime(true);
    }

    /**
     * Whether the command ends with the closing line (see {@see self::run()}).
     *
     * Meant for commands that change things (create tables, clear caches, write files).
     *
     * @return boolean
     */
    protected function showsClosingLine(): bool
    {
        return false;
    }

    /**
     * Write an error message, to STDERR when possible.
     *
     * @param  OutputInterface $output  The console output.
     * @param  string          $message The error message.
     * @return void
     */
    protected function writeError(OutputInterface $output, string $message): void
    {
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }

        $output->writeln(sprintf('<error>%s</error>', $message));
    }

    /**
     * @return void
     */
    protected function startTimer(): void
    {
        $this->startTime = microtime(true);
    }

    /**
     * Get the seconds since {@see self::startTimer()} was called.
     *
     * @return float
     */
    protected function getElapsedTime(): float
    {
        if ($this->startTime === null) {
            return 0.0;
        }

        return (microtime(true) - $this->startTime);
    }

    /**
     * Get the time since {@see self::startTimer()} was called, for display.
     *
     * @return string For example "350 ms" or "2.41 s".
     */
    protected function formatElapsedTime(): string
    {
        return self::formatSeconds($this->getElapsedTime());
    }

    /**
     * @param  float $seconds A duration.
     * @return string For example "350 ms" or "2.41 s".
     */
    private static function formatSeconds(float $seconds): string
    {
        if ($seconds < 1) {
            return sprintf('%d ms', (int)round($seconds * 1000));
        }

        return sprintf('%.2f s', $seconds);
    }

    /**
     * @param  string $base The base folder.
     * @param  string $path The relative path.
     * @return string
     */
    private function joinPath(string $base, string $path): string
    {
        $base = rtrim($base, '/\\');
        if ($path === '') {
            return $base;
        }

        return $base . '/' . ltrim($path, '/\\');
    }
}
