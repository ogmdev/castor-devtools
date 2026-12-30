<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\QualityGate;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

function qualityGateOutput(BufferedOutput $output): SymfonyStyle
{
    return new SymfonyStyle(new ArrayInput([]), $output);
}

test('a failing step does not hide the steps after it, and a step that returns no exit code is refused by its name', function (): void {
    $output = new BufferedOutput;
    $ran = [];
    $step = static function (string $label, int $exitCode) use (&$ran): Closure {
        return static function () use (&$ran, $label, $exitCode): int {
            $ran[] = $label;

            return $exitCode;
        };
    };

    $exitCode = (new QualityGate(['PHPStan' => $step('PHPStan', 2), 'Rector' => $step('Rector', 0), 'Lint' => $step('Lint', 4), 'Pint' => $step('Pint', 0)], output: qualityGateOutput($output)))->run();
    $report = $output->fetch();
    $gateOfAStepThatReturnsNoExitCode = new QualityGate(['Twig' => fn (): bool => true], output: qualityGateOutput(new BufferedOutput)); // @phpstan-ignore argument.type

    expect($exitCode)->toBe(2)
        ->and($ran)->toBe(['PHPStan', 'Rector', 'Lint', 'Pint'])
        ->and($report)->toContain('- PHPStan (exit code 2)', '- Lint (exit code 4)')
        ->and($report)->not->toContain('- Rector (', '- Pint (', 'Not run')
        ->and($gateOfAStepThatReturnsNoExitCode->run(...))
        ->toThrow(LogicException::class, 'The quality step "Twig" returned bool: return the exit code of what it ran.');
});

test('stopping on failure skips the remaining steps and names them', function (): void {
    $output = new BufferedOutput;
    $steps = [
        'Rector' => fn (): int => 1,
        'Pint' => fn (): never => throw new LogicException('Pint ran after Rector failed.'),
    ];

    expect((new QualityGate($steps, stopOnFailure: true, output: qualityGateOutput($output)))->run())->toBe(1)
        ->and($output->fetch())->toContain('Not run after the first failure: Pint.');
});

test('a gate whose unlabelled steps all succeed passes', function (): void {
    $output = new BufferedOutput;
    $steps = [fn (): int => 0, fn (): int => 0];

    expect((new QualityGate($steps, output: qualityGateOutput($output)))->run())->toBe(0)
        ->and($output->fetch())->toContain('Step 1', 'Step 2', 'Quality gate passed');
});
