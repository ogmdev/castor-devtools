<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Closure;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class SymfonyQualityPreset
{
    public const array ContainerWarmup = ['php', 'bin/console', 'cache:warmup', '--env=dev', '--quiet'];

    /** @var Closure(list<string>): int */
    private Closure $exitCodeInPhpService;

    /**
     * @param  (Closure(list<string>): int)|null  $exitCodeInPhpService
     */
    public function __construct(
        private PhpStan $phpStan = new PhpStan,
        ?Closure $exitCodeInPhpService = null,
        private ?SymfonyStyle $output = null,
        private Rector $rector = new Rector,
    ) {
        $this->exitCodeInPhpService = $exitCodeInPhpService ?? $this->exitCodeOfOneOffInPhpService(...);
    }

    public function check(): QualityGate
    {
        return new QualityGate($this->steps($this->checkCommands()), output: $this->output);
    }

    public function fix(): QualityGate
    {
        return new QualityGate($this->steps($this->fixCommands()), stopOnFailure: true, output: $this->output);
    }

    public function runPhpStan(): int
    {
        $warmupExitCode = ($this->exitCodeInPhpService)(self::ContainerWarmup);

        return $warmupExitCode === 0 ? $this->phpStan->run() : $warmupExitCode;
    }

    /**
     * @param  list<string>  $arguments
     */
    public function runRector(array $arguments = []): int
    {
        $warmupExitCode = ($this->exitCodeInPhpService)(self::ContainerWarmup);

        return $warmupExitCode === 0 ? $this->rector->run($arguments) : $warmupExitCode;
    }

    /**
     * @return list<list<string>>
     */
    public function checkCommands(): array
    {
        return [
            self::ContainerWarmup,
            ...$this->phpStan->buildCommands(),
            ['vendor/bin/rector', 'process', '--dry-run', '--no-progress-bar'],
            ['vendor/bin/php-cs-fixer', 'fix', '--dry-run', '--diff', '--show-progress=none'],
            ['vendor/bin/sync-agent-rules', '--check'],
        ];
    }

    /**
     * @return list<list<string>>
     */
    public function fixCommands(): array
    {
        return [
            self::ContainerWarmup,
            ['vendor/bin/rector', 'process', '--no-progress-bar'],
            ['vendor/bin/php-cs-fixer', 'fix', '--show-progress=none'],
        ];
    }

    /**
     * @param  list<string>  $command
     */
    private function exitCodeOfOneOffInPhpService(array $command): int
    {
        $docker = new DockerCompose;

        return $docker->exitCodeOfOneOffCommandInService($docker->project->phpService, $command, passTerminalSize: true);
    }

    /**
     * @param  list<list<string>>  $commands
     * @return array<string, callable(): int>
     */
    private function steps(array $commands): array
    {
        $steps = [];

        foreach ($commands as $command) {
            $steps[implode(' ', $command)] = fn (): int => ($this->exitCodeInPhpService)($command);
        }

        return $steps;
    }
}
