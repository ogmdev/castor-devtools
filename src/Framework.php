<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use function Castor\io;

abstract readonly class Framework
{
    public function __construct(protected DockerCompose $docker = new DockerCompose, private Git $git = new Git) {}

    /**
     * @param  list<string>  $arguments
     */
    public function runConsoleCommand(array $arguments, bool $tty = true): void
    {
        $this->docker->runCommandInService($this->docker->project->phpService, [...$this->consoleCommand(), ...$arguments], $tty, passTerminalSize: true);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public function captureConsoleCommand(array $arguments, array $environment = []): string
    {
        return $this->docker->captureCommandInService($this->docker->project->phpService, [...$this->consoleCommand(), ...$arguments], $environment);
    }

    public function clearCache(): void
    {
        $this->runConsoleCommand($this->cacheClearArguments(), tty: false);
        $this->docker->reloadLongRunningProcesses();
    }

    /**
     * @param  list<string>  $arguments
     */
    public function runTests(array $arguments = []): void
    {
        io()->note($this->git->describeWorkingTree());

        foreach ($this->buildTestCommands($arguments) as $command) {
            $this->docker->runCommandInService($this->docker->project->phpService, $command);
        }
    }

    public function openPhpShell(): void
    {
        $this->docker->openShellInService($this->docker->project->phpService);
    }

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    public function buildConsoleCommand(array $arguments, bool $tty = false, array $environment = []): array
    {
        return $this->docker->buildExecCommand($this->docker->project->phpService, [...$this->consoleCommand(), ...$arguments], $tty, $environment);
    }

    /**
     * The arguments go to the last command, the test runner.
     *
     * @param  list<string>  $arguments
     * @return list<list<string>>
     */
    public function buildTestCommands(array $arguments = []): array
    {
        $commands = $this->docker->project->testCommands ?? $this->defaultTestCommands();
        $runner = array_pop($commands);

        return [...$commands, [...$runner, ...$arguments]];
    }

    /**
     * @return list<string>
     */
    abstract protected function consoleCommand(): array;

    /**
     * @return list<string>
     */
    abstract protected function cacheClearArguments(): array;

    /**
     * @return non-empty-list<list<string>>
     */
    abstract protected function defaultTestCommands(): array;
}
