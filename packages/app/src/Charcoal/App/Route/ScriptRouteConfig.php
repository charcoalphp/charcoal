<?php

namespace Charcoal\App\Route;

// From 'charcoal-app'
use Charcoal\App\Route\RouteConfig;

/**
 *
 */
class ScriptRouteConfig extends RouteConfig
{
    /**
     * Short description, shown by `charcoal list`.
     *
     * @var string|null
     */
    private $description;

    /**
     * Console command name, shown by `charcoal list` (for example `user:create`).
     *
     * @var string|null
     */
    private $command;

    /**
     * @param  string|null $command The script's console command name.
     * @return self
     */
    public function setCommand($command)
    {
        $this->command = ($command === null ? null : (string)$command);
        return $this;
    }

    /**
     * @return string|null
     */
    public function command()
    {
        return $this->command;
    }

    /**
     * @param  string|null $description The script's short description.
     * @return self
     */
    public function setDescription($description)
    {
        $this->description = ($description === null ? null : (string)$description);
        return $this;
    }

    /**
     * @return string|null
     */
    public function description()
    {
        return $this->description;
    }
}
