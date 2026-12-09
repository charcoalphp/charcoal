<?php

namespace Charcoal\App\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Create a console command class in the project, from `stubs/make-command/`.
 */
class MakeCommandCommand extends AbstractCommand
{
    private const NAME_PATTERN = '/^[A-Z][A-Za-z0-9]*$/';

    private const NAMESPACE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';

    private const COMMAND_PATTERN = '/^[a-z0-9][a-z0-9_-]*(:[a-z0-9][a-z0-9_-]*)*$/';

    private const DEFAULT_NAMESPACE = 'App\\Console\\Command';

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('make:command')
            ->setDescription('Create a console command class')
            ->addArgument('name', InputArgument::OPTIONAL, 'The class name, in StudlyCase (for example ImportNews)')
            ->addOption(
                'command-name',
                'c',
                InputOption::VALUE_REQUIRED,
                'The command name (default: "app:" followed by the class name in kebab-case)'
            )
            ->addOption(
                'namespace',
                null,
                InputOption::VALUE_REQUIRED,
                'The class namespace (default: the project\'s namespace followed by Console\\Command)'
            )
            ->addOption('description', 'd', InputOption::VALUE_REQUIRED, 'The command description')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command creates a command class that extends
<comment>Charcoal\App\Console\Command\AbstractCommand</comment>:

  <info>%command.full_name% ImportNews</info>

creates <comment>ImportNewsCommand</comment>, named <info>app:import-news</info>.

The class folder comes from the <comment>autoload.psr-4</comment> section of the project's
<comment>composer.json</comment>. The command must then be added to the config, under
<comment>console.commands</comment>; the entry to add is shown at the end.
EOF
            );
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return void
     */
    protected function interact(InputInterface $input, OutputInterface $output)
    {
        if ((string)$input->getArgument('name') !== '') {
            return;
        }

        $question = new Question('Class name (for example ImportNews): ');
        $question->setValidator(function ($answer) {
            $error = $this->validateName($this->className((string)$answer), (string)$answer);
            if ($error !== null) {
                throw new \RuntimeException($error);
            }
            return $answer;
        });

        $input->setArgument('name', $this->io($input, $output)->askQuestion($question));
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $class = $this->className((string)$input->getArgument('name'));
        $error = $this->validateName($class, (string)$input->getArgument('name'));
        if ($error !== null) {
            $this->writeError($output, $error);
            return self::INVALID;
        }

        $namespace = trim((string)($input->getOption('namespace') ?? $this->defaultNamespace()), '\\');
        if (!preg_match(self::NAMESPACE_PATTERN, $namespace)) {
            $this->writeError($output, sprintf('Invalid namespace "%s".', $namespace));
            return self::INVALID;
        }

        $command = (string)($input->getOption('command-name') ?? 'app:' . $this->kebabName(substr($class, 0, -7)));
        if (!preg_match(self::COMMAND_PATTERN, $command)) {
            $this->writeError($output, sprintf(
                'Invalid command name "%s": use lowercase words separated by colons, like app:import-news.',
                $command
            ));
            return self::INVALID;
        }

        $description = (string)($input->getOption('description') ?? 'Describe what the command does');

        $path = $this->classPath($namespace, $class);
        if (file_exists($path)) {
            $this->writeError($output, sprintf('%s already exists.', $this->relativePath($path)));
            return self::FAILURE;
        }

        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            $this->writeError($output, sprintf('Could not create the folder %s.', $this->relativePath($dir)));
            return self::FAILURE;
        }

        $content = strtr((string)file_get_contents(__DIR__ . '/stubs/make-command/command.php.stub'), [
            '{NAMESPACE}'       => $namespace,
            '{CLASS}'           => $class,
            '{COMMAND}'         => $command,
            '{DESCRIPTION}'     => $description,
            '{DESCRIPTION_PHP}' => str_replace([ '\\', '\'' ], [ '\\\\', '\\\'' ], $description),
        ]);

        if (file_put_contents($path, $content) === false) {
            $this->writeError($output, sprintf('Could not write %s.', $this->relativePath($path)));
            return self::FAILURE;
        }

        $output->writeln(sprintf('<info>Created</info> %s', $this->relativePath($path)));
        $output->writeln('');
        $output->writeln(sprintf('Add it to the project config to run it as <info>%s</info>:', $command));
        $output->writeln('');
        $output->writeln((string)json_encode(
            [ 'console' => [ 'commands' => [ $namespace . '\\' . $class => true ] ] ],
            (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        ), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * @param  string $name The name given, with or without the "Command" suffix.
     * @return string
     */
    private function className(string $name): string
    {
        $name = trim($name);
        if ($name === '' || substr($name, -7) === 'Command') {
            return $name;
        }

        return $name . 'Command';
    }

    /**
     * @param  string $class The class name.
     * @param  string $given The name as it was given, for the error message.
     * @return string|null The error, or NULL if the name is valid.
     */
    private function validateName(string $class, string $given): ?string
    {
        if ($class === '' || $class === 'Command') {
            return 'The name must not be empty.';
        }

        if (!preg_match(self::NAME_PATTERN, $class)) {
            return sprintf('Invalid name "%s": use StudlyCase, like ImportNews.', $given);
        }

        return null;
    }

    /**
     * The first namespace of the project's `autoload.psr-4`, followed by `Console\Command`.
     *
     * @return string
     */
    private function defaultNamespace(): string
    {
        foreach (array_keys((array)($this->readComposer()['autoload']['psr-4'] ?? [])) as $prefix) {
            $prefix = trim((string)$prefix, '\\');
            if ($prefix !== '') {
                return $prefix . '\\Console\\Command';
            }
        }

        return self::DEFAULT_NAMESPACE;
    }

    /**
     * Get the path of a class file, from the project's `autoload.psr-4` map.
     *
     * Falls back to `src/` followed by the namespace folders.
     *
     * @param  string $namespace The class namespace.
     * @param  string $name      The class name.
     * @return string
     */
    private function classPath(string $namespace, string $name): string
    {
        $class = $namespace . '\\' . $name;

        $bestPrefix = null;
        $bestDir    = null;
        foreach ((array)($this->readComposer()['autoload']['psr-4'] ?? []) as $prefix => $dirs) {
            $prefix = (string)$prefix;
            if ($prefix === '' || strpos($class, $prefix) !== 0) {
                continue;
            }
            if ($bestPrefix === null || strlen($prefix) > strlen($bestPrefix)) {
                $bestPrefix = $prefix;
                $bestDir    = (string)((array)$dirs)[0];
            }
        }

        if ($bestPrefix !== null) {
            $relative = substr($class, strlen($bestPrefix));
            return $this->getBasePath(rtrim($bestDir, '/') . '/' . str_replace('\\', '/', $relative) . '.php');
        }

        return $this->getBasePath('src/' . str_replace('\\', '/', $class) . '.php');
    }

    /**
     * @return array The project's `composer.json`, or an empty array.
     */
    private function readComposer(): array
    {
        $file = $this->getBasePath('composer.json');
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string)file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  string $name A StudlyCase name.
     * @return string The name in kebab-case.
     */
    private function kebabName(string $name): string
    {
        return strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])|(?<=[A-Z])([A-Z][a-z])/', '-$1$2', $name));
    }

    /**
     * @param  string $path An absolute path.
     * @return string The path relative to the base path, when it is inside it.
     */
    private function relativePath(string $path): string
    {
        $base = $this->getBasePath() . '/';

        return (strpos($path, $base) === 0) ? substr($path, strlen($base)) : $path;
    }
}
