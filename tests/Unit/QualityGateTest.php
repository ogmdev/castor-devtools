<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\CommandFailedException;
use Ogmdev\CastorDevtools\QualityGate;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

function exitedProcess(int $exitCode): Process
{
    $process = new Process(['sh', '-c', 'exit '.$exitCode]);
    $process->run();

    return $process;
}

test('a failing step, thrown or returned, does not hide the steps after it', function (): void {
    $output = new BufferedOutput;
    $ran = [];
    $steps = [
        'PHPStan' => function () use (&$ran): never {
            $ran[] = 'PHPStan';

            throw new CommandFailedException(2);
        },
        'Rector' => function () use (&$ran): void {
            $ran[] = 'Rector';
        },
        'Agent rules' => function () use (&$ran): never {
            $ran[] = 'Agent rules';

            throw new ProcessFailedException(exitedProcess(3));
        },
        'Assets' => function () use (&$ran): never {
            $ran[] = 'Assets';

            throw new RuntimeException('asset-map:compile failed.');
        },
        'Lint' => function () use (&$ran): Process {
            $ran[] = 'Lint';

            return exitedProcess(4);
        },
        'Twig' => function () use (&$ran): bool {
            $ran[] = 'Twig';

            return false;
        },
        'Pint' => function () use (&$ran): int {
            $ran[] = 'Pint';

            return 0;
        },
    ];

    $exitCode = (new QualityGate($steps, output: new SymfonyStyle(new ArrayInput([]), $output)))->run();
    $report = $output->fetch();

    expect($exitCode)->toBe(2)
        ->and($ran)->toBe(['PHPStan', 'Rector', 'Agent rules', 'Assets', 'Lint', 'Twig', 'Pint'])
        ->and($report)->toContain('- PHPStan (exit code 2)', '- Agent rules (exit code 3)', 'asset-map:compile failed.', '- Assets (exit code 1)', '- Lint (exit code 4)', '- Twig (exit code 1)')
        ->and($report)->not->toContain('- Rector (', '- Pint (', 'Not run');
});

test('stopping on failure skips the remaining steps and names them', function (): void {
    $output = new BufferedOutput;
    $steps = [
        'Rector' => fn (): int => 1,
        'Pint' => fn (): never => throw new LogicException('Pint ran after Rector failed.'),
    ];

    expect((new QualityGate($steps, stopOnFailure: true, output: new SymfonyStyle(new ArrayInput([]), $output)))->run())->toBe(1)
        ->and($output->fetch())->toContain('Not run after the first failure: Pint.');
});

test('a gate whose unlabelled steps all succeed passes', function (): void {
    $output = new BufferedOutput;
    $steps = [fn () => null, fn (): int => 0, fn (): bool => true, fn (): Process => exitedProcess(0)];

    expect((new QualityGate($steps, output: new SymfonyStyle(new ArrayInput([]), $output)))->run())->toBe(0)
        ->and($output->fetch())->toContain('Step 1', 'Step 4', 'Quality gate passed');
});
