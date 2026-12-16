<?php

namespace Charcoal\App\Console\Script;

use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

/**
 * Converts a script's CLImate arguments (`defaultArguments()`) to a Symfony definition.
 *
 * Only used to describe the script (help, `list --format=json`, completion).
 * The script still parses its own arguments with CLImate when it runs.
 *
 * - `longPrefix` / `prefix` become an option and its shortcut.
 * - Arguments without a prefix become positional arguments, in order.
 * - `noValue` options take no value. The others require one.
 * - `required` options get "(required)" in their description
 *   (Symfony options cannot be required).
 * - `prompt` adds "(asked with --interactive)" to the description.
 * - Scalar and array defaults are kept. Closures and objects are skipped.
 *
 * The base `help`, `quiet` and `verbose` arguments are left out: Symfony's global
 * options show them with the same meaning. A script option that clashes with
 * a global option is changed so Symfony accepts it:
 *
 * - same shortcut: the shortcut is left out and added to the description;
 * - same name: the option is left out and described in a note instead.
 */
class ClimateDefinitionMapper
{
    /**
     * The base script arguments that Symfony's global options already cover.
     */
    private const GLOBAL_ARGUMENTS = [
        'help'    => 'h',
        'quiet'   => 'q',
        'verbose' => 'v',
    ];

    /**
     * The application's global options.
     *
     * @var InputDefinition
     */
    private $globals;

    /**
     * @param InputDefinition|null $globals The application's definition (global options).
     *     Defaults to Symfony's.
     */
    public function __construct(?InputDefinition $globals = null)
    {
        $this->globals = ($globals ?? (new SymfonyApplication())->getDefinition());
    }

    /**
     * @param  array $arguments The CLImate arguments, keyed by name.
     * @return ScriptDefinition
     */
    public function map(array $arguments): ScriptDefinition
    {
        $definition = new InputDefinition();
        $notes      = [];
        $shortcuts  = [];
        $optional   = false;

        foreach ($arguments as $name => $argument) {
            if (!is_array($argument)) {
                continue;
            }

            $name       = (string)$name;
            $prefix     = $this->stringValue($argument, 'prefix');
            $longPrefix = $this->stringValue($argument, 'longPrefix');
            $noValue    = !empty($argument['noValue']);
            $required   = !empty($argument['required']);

            if ($this->isGlobalArgument($name, $prefix, $longPrefix, $noValue)) {
                continue;
            }

            if ($prefix !== null) {
                $shortcuts[] = $prefix;
            }

            $extras = [];
            if ($required) {
                $extras[] = '(required)';
            }
            if (!empty($argument['prompt'])) {
                $extras[] = '(asked with --interactive)';
            }

            $default = $this->defaultValue($argument);

            // Positional argument
            if ($prefix === null && $longPrefix === null) {
                if ($definition->hasArgument($name)) {
                    continue;
                }

                // Symfony refuses a required argument after an optional one.
                $mode = ($required && !$optional) ? InputArgument::REQUIRED : InputArgument::OPTIONAL;
                if ($mode === InputArgument::REQUIRED) {
                    // Already shown by the usage line.
                    array_shift($extras);
                    $default = null;
                } else {
                    $optional = true;
                }

                $definition->addArgument(new InputArgument(
                    $name,
                    $mode,
                    $this->describe($argument, $extras),
                    $default
                ));
                continue;
            }

            // Option
            if ($longPrefix === null) {
                // Only a short form (`-x`): name the option after the argument.
                $optionName = $name;
                $extras[]   = sprintf('(only as -%s)', $prefix);
            } else {
                $optionName = $longPrefix;
            }

            if ($this->isGlobalOption($optionName)) {
                $notes[] = $this->note($optionName, $prefix, $argument);
                continue;
            }

            if ($definition->hasOption($optionName)) {
                continue;
            }

            $shortcut = $prefix;
            if ($shortcut !== null && $this->globals->hasShortcut($shortcut)) {
                $extras[] = sprintf('(-%s for this script)', $shortcut);
                $shortcut = null;
            } elseif ($shortcut !== null && $definition->hasShortcut($shortcut)) {
                $shortcut = null;
            }

            $mode = ($noValue ? InputOption::VALUE_NONE : InputOption::VALUE_REQUIRED);

            $definition->addOption(new InputOption(
                $optionName,
                $shortcut,
                $mode,
                $this->describe($argument, $extras),
                ($noValue ? null : $default)
            ));
        }

        return new ScriptDefinition($definition, $notes, array_values(array_unique($shortcuts)));
    }

    /**
     * Whether the argument is one of the base script arguments covered by
     * Symfony's global options (same name, same shortcut, no value).
     *
     * @param  string      $name       The argument name.
     * @param  string|null $prefix     The shortcut.
     * @param  string|null $longPrefix The long name.
     * @param  boolean     $noValue    Whether the argument takes no value.
     * @return boolean
     */
    private function isGlobalArgument(string $name, ?string $prefix, ?string $longPrefix, bool $noValue): bool
    {
        if (!isset(self::GLOBAL_ARGUMENTS[$name])) {
            return false;
        }

        return ($noValue && $longPrefix === $name && $prefix === self::GLOBAL_ARGUMENTS[$name]);
    }

    /**
     * @param  string $name The option name.
     * @return boolean
     */
    private function isGlobalOption(string $name): bool
    {
        if ($this->globals->hasOption($name)) {
            return true;
        }

        return (method_exists($this->globals, 'hasNegation') && $this->globals->hasNegation($name));
    }

    /**
     * Describe an option that clashes with a global option, for the help text.
     *
     * @param  string      $name     The option name.
     * @param  string|null $prefix   The shortcut.
     * @param  array       $argument The CLImate argument.
     * @return string
     */
    private function note(string $name, ?string $prefix, array $argument): string
    {
        $note = sprintf('--%s', $name);
        if ($prefix !== null) {
            $note = sprintf('-%s, %s', $prefix, $note);
        }

        $note .= ' is read by the script, with its own meaning';

        $description = $this->stringValue($argument, 'description');
        if ($description !== null) {
            $note .= ': ' . rtrim($description, '.') . '.';
        } else {
            $note .= '.';
        }

        $default = $this->defaultValue($argument);
        if ($default !== null) {
            $note .= sprintf(' Default: %s.', json_encode($default, JSON_UNESCAPED_SLASHES));
        }

        return $note;
    }

    /**
     * @param  array    $argument The CLImate argument.
     * @param  string[] $extras   Text to add to the description.
     * @return string
     */
    private function describe(array $argument, array $extras): string
    {
        $parts = [];

        $description = $this->stringValue($argument, 'description');
        if ($description !== null) {
            $parts[] = $description;
        }

        return implode(' ', array_merge($parts, $extras));
    }

    /**
     * @param  array $argument The CLImate argument.
     * @return mixed A scalar or array default, or NULL.
     */
    private function defaultValue(array $argument)
    {
        if (!isset($argument['defaultValue'])) {
            return null;
        }

        $default = $argument['defaultValue'];

        return (is_scalar($default) || is_array($default)) ? $default : null;
    }

    /**
     * @param  array  $argument The CLImate argument.
     * @param  string $key      The key to read.
     * @return string|null A non-empty string, or NULL.
     */
    private function stringValue(array $argument, string $key): ?string
    {
        if (!isset($argument[$key]) || !is_scalar($argument[$key])) {
            return null;
        }

        $value = trim((string)$argument[$key]);

        return ($value === '' ? null : $value);
    }
}
