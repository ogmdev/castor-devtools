<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use function Castor\io;

final readonly class PhpStan
{
    private Project $project;

    public function __construct(private DockerCompose $docker = new DockerCompose, private Git $git = new Git, ?Project $project = null)
    {
        $this->project = $project ?? CurrentProject::get();
    }

    public function run(): int
    {
        io()->note($this->git->describeWorkingTree());

        foreach ($this->buildCommands() as $command) {
            $exitCode = $this->docker->exitCodeOfOneOffCommandInService($this->docker->project->phpService, $command, passTerminalSize: true);

            if ($exitCode !== 0) {
                return $exitCode;
            }
        }

        return 0;
    }

    /**
     * @return list<list<string>>
     */
    public function buildCommands(): array
    {
        return $this->project->phpstanCommands;
    }
}
