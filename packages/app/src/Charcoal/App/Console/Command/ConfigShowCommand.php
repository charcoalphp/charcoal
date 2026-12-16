<?php

namespace Charcoal\App\Console\Command;

use Charcoal\Config\EntityInterface;
use Closure;
use Symfony\Component\Console\Formatter\OutputFormatter;
use JsonSerializable;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Traversable;

/**
 * Show the merged app config, or one key of it.
 *
 * Passwords, secrets, keys and tokens are masked.
 */
class ConfigShowCommand extends AbstractCommand
{
    public const MASK = '********';

    /**
     * Keys whose values are masked (matched on the last part of the key).
     */
    private const SECRET_PATTERN = '/(^|[_.-])(pass|password|passwd|secret|token|key|salt|credentials?)$/i';

    /**
     * @return void
     */
    protected function configure()
    {
        $this
            ->setName('config:show')
            ->setDescription('Show the app config, or one key of it')
            ->addArgument(
                'key',
                InputArgument::OPTIONAL,
                'A config key, in dot notation (for example "databases.default")'
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Show the value as JSON')
            ->setHelp(<<<'EOF'
The <info>%command.name%</info> command shows the app config, as merged from the
project's config files, or one key of it:

  <info>%command.full_name% databases.default</info>

Each value is shown on one line, with its full key. Use <comment>--json</comment> for JSON.

Passwords, secrets, keys and tokens are replaced by <comment>********</comment>.
EOF
            );
    }

    /**
     * @param  InputInterface  $input  The console input.
     * @param  OutputInterface $output The console output.
     * @return integer
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->getAppConfig();
        $key    = (string)$input->getArgument('key');

        if ($key === '') {
            $value = $config;
        } elseif (isset($config[$key])) {
            $value = $config[$key];
        } else {
            $this->writeError($output, sprintf('Config key "%s" is not set.', $key));
            return self::FAILURE;
        }

        $value = $this->mask($this->normalize($value), $key);

        if ($input->getOption('json')) {
            $output->writeln((string)json_encode(
                $value,
                (JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ));
            return self::SUCCESS;
        }

        if (!is_array($value)) {
            $output->writeln($this->formatScalar($value), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }

        foreach ($this->flatten($value, $key) as $path => $item) {
            $output->writeln(sprintf(
                '<info>%s</info> = %s',
                $path,
                OutputFormatter::escape($this->formatScalar($item))
            ));
        }

        return self::SUCCESS;
    }

    /**
     * Turn config objects into arrays, and other objects into something that can be shown.
     *
     * @param  mixed $value A config value.
     * @return mixed
     */
    public function normalize($value)
    {
        if ($value instanceof EntityInterface) {
            // Config objects store their keys in camelCase; the config files use snake_case.
            $data = [];
            foreach ($value->data() as $key => $item) {
                $data[$this->snakeCase((string)$key)] = $item;
            }
            $value = $data;
        } elseif ($value instanceof Closure) {
            return '(closure)';
        } elseif ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        } elseif ($value instanceof Traversable) {
            $value = iterator_to_array($value);
        } elseif (is_object($value)) {
            return method_exists($value, '__toString') ? (string)$value : sprintf('(%s)', get_class($value));
        }

        if (is_array($value)) {
            return array_map([ $this, 'normalize' ], $value);
        }

        return $value;
    }

    /**
     * @param  string $key A camelCase key.
     * @return string
     */
    private function snakeCase(string $key): string
    {
        return strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $key));
    }

    /**
     * Mask the values of secret keys.
     *
     * @param  mixed  $value A normalized value.
     * @param  string $key   The value's key (its last part is checked).
     * @return mixed
     */
    public function mask($value, string $key = '')
    {
        if ($key !== '' && preg_match(self::SECRET_PATTERN, $key)) {
            if (is_array($value)) {
                return array_map(function ($item) {
                    return $this->maskValue($item);
                }, $value);
            }

            return $this->maskValue($value);
        }

        if (is_array($value)) {
            foreach ($value as $k => $item) {
                $value[$k] = $this->mask($item, (string)$k);
            }
        }

        return $value;
    }

    /**
     * Flatten a value to "dot.key" => scalar pairs.
     *
     * @param  array  $value  A normalized value.
     * @param  string $prefix The key of the value.
     * @return array<string, mixed>
     */
    private function flatten(array $value, string $prefix): array
    {
        if ($value === []) {
            return [ $prefix => [] ];
        }

        $flat = [];
        foreach ($value as $k => $item) {
            $path = ($prefix === '') ? (string)$k : $prefix . '.' . $k;
            if (is_array($item) && $item !== []) {
                $flat += $this->flatten($item, $path);
            } else {
                $flat[$path] = $item;
            }
        }

        return $flat;
    }

    /**
     * @param  mixed $value A secret value.
     * @return mixed
     */
    private function maskValue($value)
    {
        if (is_array($value)) {
            return array_map([ $this, 'maskValue' ], $value);
        }

        if ($value === null || $value === '' || is_bool($value)) {
            return $value;
        }

        return self::MASK;
    }

    /**
     * @param  mixed $value A scalar, NULL or an empty array.
     * @return string
     */
    private function formatScalar($value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return (string)json_encode($value, (JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
