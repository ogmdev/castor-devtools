<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\CommandFailedException;
use Ogmdev\CastorDevtools\DockerCompose;
use Ogmdev\CastorDevtools\PhpStan;
use Ogmdev\CastorDevtools\Rector;
use Ogmdev\CastorDevtools\SymfonyQualityPreset;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @param  list<list<string>>  $ran
 */
function presetFailingOn(string $tool, array &$ran): SymfonyQualityPreset
{
    $project = sampleProject(['phpstanCommands' => [
        ['vendor/bin/phpstan', 'analyse'],
        ['vendor/bin/phpstan', 'analyse', '--configuration=phpstan.tests.dist.neon'],
    ]]);

    $docker = new DockerCompose($project, Checkout::main('/home/dev/acme'));

    return new SymfonyQualityPreset(
        new PhpStan($docker, project: $project),
        function (array $command) use ($tool, &$ran): void {
            $ran[] = $command;

            if ($command[0] === $tool) {
                throw new CommandFailedException(2);
            }
        },
        new SymfonyStyle(new ArrayInput([]), new BufferedOutput),
        new Rector($docker, project: $project),
    );
}

test('the check writes nothing, warms the container before PHPStan and Rector, and a failure hides no later step', function (): void {
    $ran = [];

    expect(presetFailingOn('vendor/bin/phpstan', $ran)->check()->run())->toBe(2)
        ->and($ran)->toBe([
            ['php', 'bin/console', 'cache:warmup', '--env=dev', '--quiet'],
            ['vendor/bin/phpstan', 'analyse'],
            ['vendor/bin/phpstan', 'analyse', '--configuration=phpstan.tests.dist.neon'],
            ['vendor/bin/rector', 'process', '--dry-run', '--no-progress-bar'],
            ['vendor/bin/php-cs-fixer', 'fix', '--dry-run', '--diff', '--show-progress=none'],
            ['vendor/bin/sync-agent-rules', '--check'],
        ]);
});

test('the fix stops when Rector fails, so PHP CS Fixer never formats a half-applied run', function (): void {
    $ran = [];

    expect(presetFailingOn('vendor/bin/rector', $ran)->fix()->run())->toBe(2)
        ->and(array_column($ran, 0))->toBe(['php', 'vendor/bin/rector']);
});

test('PHPStan and Rector alone stop on a failed warmup, so neither reads a container that was not compiled', function (): void {
    $ran = [];

    expect(presetFailingOn('php', $ran)->runPhpStan())->toBe(2)
        ->and(presetFailingOn('php', $ran)->runRector(['--dry-run']))->toBe(2)
        ->and($ran)->toBe([SymfonyQualityPreset::ContainerWarmup, SymfonyQualityPreset::ContainerWarmup]);
});
