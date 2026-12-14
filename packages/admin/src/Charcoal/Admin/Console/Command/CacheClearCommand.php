<?php

namespace Charcoal\Admin\Console\Command;

use Charcoal\App\Console\Command\AbstractCommand;
use Charcoal\App\Console\Style\CharcoalStyle;
use Stash\Interfaces\PoolInterface;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Clear the cache, as the admin's "Clear cache" and "Purge cache" actions do.
 *
 * @see \Charcoal\Admin\Action\System\ClearCacheAction
 * @see \Charcoal\Admin\Action\System\PurgeCacheAction
 */
class CacheClearCommand extends AbstractCommand
{
    /**
     * The cache types, as in the admin's clear-cache action, with their description.
     */
    public const TYPES = [
        'all'      => 'The cache pool and the compiled templates (default)',
        'global'   => 'The whole cache pool',
        'pages'    => 'Cached pages (request and template items)',
        'objects'  => 'Cached objects and metadata',
        'twig'     => 'Compiled Twig templates',
        'mustache' => 'Compiled Mustache templates',
    ];

    /**
     * Drivers that keep nothing between processes, by short class name.
     */
    private const NOT_SHARED_DRIVERS = [
        'Ephemeral' => 'only lasts for one request',
        'BlackHole' => 'stores nothing',
        'Apc'       => 'is not shared between the CLI and the web server; clear it from the admin instead',
    ];

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('cache:clear')
            ->setDescription('Clear the cache')
            ->addArgument(
                'types',
                (InputArgument::OPTIONAL | InputArgument::IS_ARRAY),
                sprintf('What to clear: %s', implode(', ', array_keys(self::TYPES)))
            )
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Only remove the expired items from the cache pool')
            ->setHelp($this->helpText());
    }

    /**
     * @param  CompletionInput       $input       The completion input.
     * @param  CompletionSuggestions $suggestions The suggestions.
     * @return void
     */
    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('types')) {
            $suggestions->suggestValues(array_keys(self::TYPES));
        }
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        CharcoalStyle::registerStyles($output);

        $types = array_values(array_unique((array)$input->getArgument('types')));

        $unknown = array_diff($types, array_keys(self::TYPES));
        if ($unknown) {
            $this->writeError($output, sprintf(
                'Unknown cache type "%s". Use one of: %s.',
                implode('", "', $unknown),
                implode(', ', array_keys(self::TYPES))
            ));
            return 2;
        }

        if ($input->getOption('purge')) {
            if ($types) {
                $this->writeError($output, 'The --purge option does not take cache types.');
                return 2;
            }

            return $this->runStep($output, 'Purged expired items from the cache pool', function () {
                return $this->cachePool()->purge();
            }) ? self::SUCCESS : self::FAILURE;
        }

        if (empty($types) || in_array('all', $types)) {
            $types = [ 'global', 'twig', 'mustache' ];
        }

        $this->warnAboutDriver($output);

        $success = true;
        foreach ($types as $type) {
            $success = $this->clearType($output, $type) && $success;
        }

        return $success ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  OutputInterface $output The console output.
     * @param  string          $type   A cache type.
     * @return boolean
     */
    private function clearType(OutputInterface $output, string $type): bool
    {
        switch ($type) {
            case 'global':
                return $this->runStep($output, 'Cleared the cache pool', function () {
                    return $this->cachePool()->clear();
                });

            case 'pages':
                return $this->runStep($output, 'Cleared the pages cache', function () {
                    return $this->cachePool()->deleteItems([ 'request', 'template' ]);
                });

            case 'objects':
                return $this->runStep($output, 'Cleared the objects cache', function () {
                    return $this->cachePool()->deleteItems([ 'object', 'metadata' ]);
                });

            case 'twig':
            case 'mustache':
                return $this->clearTemplateCache($output, $type);
        }

        return false;
    }

    /**
     * Empty the compiled templates folder of a view engine.
     *
     * @param  OutputInterface $output The console output.
     * @param  string          $engine "twig" or "mustache".
     * @return boolean
     */
    private function clearTemplateCache(OutputInterface $output, string $engine): bool
    {
        $label = ucfirst($engine);

        try {
            $path = $this->getContainer()['view/' . $engine . '/cache'];
        } catch (Throwable $e) {
            $output->writeln(sprintf('<comment>Skipped</comment> the %s cache: %s', $label, $e->getMessage()));
            return true;
        }

        if (!is_string($path) || $path === '') {
            $output->writeln(
                sprintf('Skipped the %s cache: it is turned off', $label),
                OutputInterface::VERBOSITY_VERBOSE
            );
            return true;
        }

        $folder = $this->resolveCachePath($path);
        if ($folder === null) {
            $output->writeln(
                sprintf('Skipped the %s cache: %s does not exist', $label, $path),
                OutputInterface::VERBOSITY_VERBOSE
            );
            return true;
        }

        if (!$this->isSafeToEmpty($folder)) {
            $this->writeError($output, sprintf(
                'Not clearing the %s cache: %s is not a cache folder.',
                $label,
                $folder
            ));
            return false;
        }

        $message = sprintf('Cleared the %s cache <muted>(%s)</muted>', $label, $folder);

        return $this->runStep($output, $message, function () use ($folder) {
            $this->emptyFolder($folder);
            return true;
        });
    }

    /**
     * Find a view cache folder. A relative path is relative to the public path,
     * as for the web server.
     *
     * @param  string $path The configured cache path.
     * @return string|null The real path, or NULL if it is not a folder.
     */
    private function resolveCachePath(string $path): ?string
    {
        $isAbsolute = (bool)preg_match('#^(/|\\\\|[a-zA-Z]:[/\\\\])#', $path);
        $folder     = realpath($isAbsolute ? $path : $this->getPublicPath($path));

        return ($folder !== false && is_dir($folder)) ? $folder : null;
    }

    /**
     * Refuse to empty a folder that holds the project, in case the cache path is wrong.
     *
     * @param  string $folder A real path.
     * @return boolean
     */
    private function isSafeToEmpty(string $folder): bool
    {
        $folder    = rtrim($folder, '/\\');
        $protected = [ '', $this->getBasePath(), $this->getPublicPath() ];

        foreach ($protected as $path) {
            $path = ($path === '') ? '' : realpath($path);
            if ($path !== false && $folder === rtrim((string)$path, '/\\')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Delete everything in a folder, but keep the folder.
     *
     * @param  string $folder The folder.
     * @return void
     */
    private function emptyFolder(string $folder): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
    }

    /**
     * @param  OutputInterface $output  The console output.
     * @param  string          $message What the step does, when it works.
     * @param  callable        $step    Returns TRUE on success.
     * @return boolean
     */
    private function runStep(OutputInterface $output, string $message, callable $step): bool
    {
        try {
            $result = (bool)$step();
            $error  = null;
        } catch (Throwable $e) {
            $result = false;
            $error  = $e->getMessage();
        }

        if ($result) {
            $output->writeln(sprintf('<info>%s</info> %s', $this->checkMark(), $message));
        } else {
            $this->writeError($output, sprintf(
                'Failed: %s%s',
                lcfirst(strip_tags($message)),
                ($error === null) ? '' : ' (' . $error . ')'
            ));
        }

        return $result;
    }

    /**
     * Say when clearing the pool from the CLI has no effect on the website.
     *
     * @param  OutputInterface $output The console output.
     * @return void
     */
    private function warnAboutDriver(OutputInterface $output): void
    {
        try {
            $class = get_class($this->cachePool()->getDriver());
        } catch (Throwable $e) {
            return;
        }

        $name = substr((string)strrchr('\\' . $class, '\\'), 1);
        if (isset(self::NOT_SHARED_DRIVERS[$name])) {
            $output->writeln(sprintf(
                '<comment>The cache pool uses the %s driver, which %s.</comment>',
                $name,
                self::NOT_SHARED_DRIVERS[$name]
            ));
        }
    }

    /**
     * @return PoolInterface
     */
    private function cachePool(): PoolInterface
    {
        return $this->getContainer()['cache'];
    }

    /**
     * @return string
     */
    private function checkMark(): string
    {
        return CharcoalStyle::supportsUnicode() ? '✔' : 'OK';
    }

    /**
     * @return string
     */
    private function helpText(): string
    {
        $types = '';
        foreach (self::TYPES as $type => $description) {
            $types .= sprintf("  <info>%-9s</info> %s\n", $type, $description);
        }

        return <<<EOF
The <info>%command.name%</info> command clears the cache, like the admin's
"Clear cache" page. It can be used in deploy scripts.

Cache types:
{$types}
Several types can be given: <info>%command.full_name% pages objects</info>

<info>--purge</info> only removes the expired items from the cache pool.

Clearing the pool from the CLI only affects the website when its driver is
shared (file, database, Memcache, Redis). The memory and APCu drivers are not.
EOF;
    }

    /**
     * @return boolean
     */
    protected function showsClosingLine(): bool
    {
        return true;
    }
}
