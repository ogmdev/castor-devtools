<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use function Castor\io;

final readonly class Pint
{
    public function __construct(private DockerCompose $docker = new DockerCompose, private Git $git = new Git) {}

    /**
     * @param  list<string>  $arguments
     */
    public function run(array $arguments = []): int
    {
        io()->note($this->git->describeWorkingTree());

        return $this->docker->exitCodeOfOneOffCommandInService($this->docker->project->phpService, $this->buildCommand($arguments), passTerminalSize: true);
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public function buildCommand(array $arguments = []): array
    {
        return ['vendor/bin/pint', '-p', ...($arguments === [] ? ['--dirty', '--format', 'agent'] : $arguments)];
    }
}
