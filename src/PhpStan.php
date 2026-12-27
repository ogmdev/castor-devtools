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

    /**
     * @param  list<string>  $arguments
     */
    public function run(array $arguments = []): int
    {
        if ($arguments !== []) {
            io()->note('Ignoring PHPStan arguments to keep local analysis identical to CI and preserve the result cache.');
        }

        io()->note($this->git->describeWorkingTree());

        foreach ($this->buildCommands() as $command) {
            $exitCode = $this->docker->exitCodeOfOneOffCommandInService($this->docker->phpService(), $command);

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
