<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class Composer
{
    private const array CommandsThatChangeVendor = ['install', 'update', 'upgrade', 'require', 'remove', 'rm', 'uninstall', 'reinstall', 'dump-autoload', 'dumpautoload'];

    private const array CommandsThatRunNoProjectScript = ['audit', 'check-platform-reqs', 'depends', 'fund', 'info', 'licenses', 'list', 'outdated', 'prohibits', 'search', 'show', 'suggests', 'why', 'why-not'];

    private const array OptionsThatChangeNothing = ['--dry-run', '--no-install', '--no-update', '--help', '-h'];

    private const array GlobalOptionsFollowedByTheirValue = ['--working-dir', '-d'];

    public function __construct(private DockerCompose $docker = new DockerCompose) {}

    /**
     * @param  list<string>  $arguments
     */
    public function runComposerCommand(array $arguments): void
    {
        $this->docker->runOneOffCommandInService($this->docker->project->phpService, ['composer', ...$arguments], passTerminalSize: $this->runsNoProjectScript($arguments));
    }

    /**
     * @param  list<string>  $arguments
     */
    public function runComposerCommandThenReload(array $arguments): void
    {
        $this->runComposerCommand($arguments);

        if ($this->changesVendor($arguments)) {
            $this->docker->reloadLongRunningProcesses();
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    public function changesVendor(array $arguments): bool
    {
        $commandOrItsPrefix = $this->commandOrItsPrefix($arguments);

        return $commandOrItsPrefix !== null
            && array_intersect($arguments, self::OptionsThatChangeNothing) === []
            && array_any(self::CommandsThatChangeVendor, static fn (string $command): bool => str_starts_with($command, $commandOrItsPrefix));
    }

    /**
     * @param  list<string>  $arguments
     */
    public function runsNoProjectScript(array $arguments): bool
    {
        return in_array($this->commandOrItsPrefix($arguments), self::CommandsThatRunNoProjectScript, true);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function commandOrItsPrefix(array $arguments): ?string
    {
        foreach ($arguments as $position => $argument) {
            $isValueOfPreviousOption = in_array($arguments[$position - 1] ?? null, self::GlobalOptionsFollowedByTheirValue, true);

            if (! $isValueOfPreviousOption && ! str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $arguments
     */
    public function installDependencies(array $arguments = []): void
    {
        $this->runComposerCommand(['install', ...$arguments]);
    }

    /**
     * @param  list<string>  $arguments
     */
    public function updateDependencies(array $arguments = []): void
    {
        $this->runComposerCommand(['update', ...$arguments]);
    }

    /**
     * @param  list<string>  $arguments
     */
    public function auditDependencies(array $arguments = []): void
    {
        $this->runComposerCommand(['audit', ...$arguments]);
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public function buildComposerCommand(array $arguments): array
    {
        return $this->docker->buildRunCommand($this->docker->project->phpService, ['composer', ...$arguments]);
    }
}
