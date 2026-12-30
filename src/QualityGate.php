<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use LogicException;
use Symfony\Component\Console\Style\SymfonyStyle;

use function Castor\io;

final readonly class QualityGate
{
    /**
     * @param  array<array-key, callable(): int>  $steps
     */
    public function __construct(
        private array $steps,
        private bool $stopOnFailure = false,
        private ?SymfonyStyle $output = null,
    ) {}

    public function run(): int
    {
        $labels = $this->labels();
        $exitCodes = [];

        foreach (array_values($this->steps) as $position => $step) {
            $this->output()->section($labels[$position]);
            $exitCodes[$position] = $this->exitCodeOf($step, $labels[$position]);

            if ($this->stopOnFailure && $exitCodes[$position] !== 0) {
                break;
            }
        }

        $failures = array_filter($exitCodes, static fn (int $exitCode): bool => $exitCode !== 0);

        if ($failures === []) {
            $this->output()->success('Quality gate passed: every step succeeded.');

            return 0;
        }

        $this->output()->error($this->failureReport($failures, $labels, array_slice($labels, count($exitCodes))));

        return reset($failures);
    }

    /**
     * @return list<string>
     */
    private function labels(): array
    {
        if (array_is_list($this->steps)) {
            return array_map(static fn (int $position): string => sprintf('Step %d', $position + 1), array_keys($this->steps));
        }

        return array_map(strval(...), array_keys($this->steps));
    }

    /**
     * @param  callable(): mixed  $step
     */
    private function exitCodeOf(callable $step, string $label): int
    {
        $exitCode = $step();

        return is_int($exitCode)
            ? $exitCode
            : throw new LogicException(sprintf('The quality step "%s" returned %s: return the exit code of what it ran.', $label, get_debug_type($exitCode)));
    }

    /**
     * @param  non-empty-array<int, int>  $failures
     * @param  list<string>  $labels
     * @param  list<string>  $notRun
     * @return list<string>
     */
    private function failureReport(array $failures, array $labels, array $notRun): array
    {
        return [
            'Quality gate failed:',
            ...array_map(static fn (int $position, int $exitCode): string => sprintf('- %s (exit code %d)', $labels[$position], $exitCode), array_keys($failures), $failures),
            ...($notRun === [] ? [] : [sprintf('Not run after the first failure: %s.', implode(', ', $notRun))]),
        ];
    }

    private function output(): SymfonyStyle
    {
        return $this->output ?? io();
    }
}
