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
        $seconds = $this->getElapsedTime();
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
