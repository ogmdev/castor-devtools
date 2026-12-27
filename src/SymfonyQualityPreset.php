<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Closure;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class SymfonyQualityPreset
{
    public const array ContainerWarmup = ['php', 'bin/console', 'cache:warmup', '--env=dev', '--quiet'];

    /** @var Closure(list<string>): void */
    private Closure $runInPhpService;

    /**
     * @param  (Closure(list<string>): void)|null  $runInPhpService
     */
    public function __construct(
        private PhpStan $phpStan = new PhpStan,
        ?Closure $runInPhpService = null,
        private ?SymfonyStyle $output = null,
        private Rector $rector = new Rector,
    ) {
        $this->runInPhpService = $runInPhpService ?? $this->runOneOffInPhpService(...);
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
        $warmupExitCode = $this->exitCodeOfContainerWarmup();

        return $warmupExitCode === 0 ? $this->phpStan->run() : $warmupExitCode;
    }

    /**
     * @param  list<string>  $arguments
     */
    public function runRector(array $arguments = []): int
    {
        $warmupExitCode = $this->exitCodeOfContainerWarmup();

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

    private function exitCodeOfContainerWarmup(): int
    {
        try {
            ($this->runInPhpService)(self::ContainerWarmup);
        } catch (CommandFailedException $commandFailedException) {
            return $commandFailedException->exitCode;
        }

        return 0;
    }

    /**
     * @param  list<string>  $command
     */
    private function runOneOffInPhpService(array $command): void
    {
        $docker = new DockerCompose;
        $docker->runOneOffCommandInService($docker->phpService(), $command, suppressCastorError: true);
    }

    /**
     * @param  list<list<string>>  $commands
     * @return array<string, callable(): void>
     */
    private function steps(array $commands): array
    {
        $steps = [];

        foreach ($commands as $command) {
            $steps[implode(' ', $command)] = fn () => ($this->runInPhpService)($command);
        }

        return $steps;
    }
}
