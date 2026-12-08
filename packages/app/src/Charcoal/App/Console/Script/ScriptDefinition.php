<?php

namespace Charcoal\App\Console\Script;

use Symfony\Component\Console\Input\InputDefinition;

/**
 * A legacy script's arguments, in the Symfony format.
 *
 * Made by {@see ClimateDefinitionMapper}.
 */
class ScriptDefinition
{
    /**
     * @var InputDefinition
     */
    private $definition;

    /**
     * @var string[]
     */
    private $notes;

    /**
     * @var string[]
     */
    private $shortcuts;

    /**
     * @param InputDefinition $definition The arguments and options shown in the help.
     * @param string[]        $notes      Lines about the options left out of the definition.
     * @param string[]        $shortcuts  The shortcuts the script uses for its own options,
     *     including the ones left out of the definition.
     */
    public function __construct(InputDefinition $definition, array $notes = [], array $shortcuts = [])
    {
        $this->definition = $definition;
        $this->notes      = array_values($notes);
        $this->shortcuts  = array_values($shortcuts);
    }

    /**
     * @return InputDefinition
     */
    public function getDefinition(): InputDefinition
    {
        return $this->definition;
    }

    /**
     * @return string[]
     */
    public function getNotes(): array
    {
        return $this->notes;
    }

    /**
     * @return string[]
     */
    public function getShortcuts(): array
    {
        return $this->shortcuts;
    }

    /**
     * Whether the script uses the given shortcut for one of its own options
     * (for example `-h` for `--hard`).
     *
     * @param  string $shortcut The shortcut, with or without the dash.
     * @return boolean
     */
    public function usesShortcut(string $shortcut): bool
    {
        return in_array(ltrim($shortcut, '-'), $this->shortcuts, true);
    }
}
