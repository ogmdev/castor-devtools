<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use LogicException;
use RuntimeException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

use function Castor\io;

final readonly class QualityGate
{
    /**
     * @param  array<array-key, callable(): (int|bool|Process|null|void)>  $steps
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
     * @param  callable(): (int|bool|Process|null|void)  $step
     */
    private function exitCodeOf(callable $step, string $label): int
    {
        try {
            $result = $step();
        } catch (CommandFailedException $commandFailedException) {
            return $commandFailedException->exitCode;
        } catch (ProcessFailedException $processFailedException) {
            return $processFailedException->getProcess()->getExitCode() ?? 1;
        } catch (RuntimeException $runtimeException) {
            $this->output()->error($runtimeException->getMessage());

            return 1;
        }

        return match (true) {
            $result === null => 0,
            is_int($result) => $result,
            is_bool($result) => $result ? 0 : 1,
            $result instanceof Process => $result->getExitCode() ?? 1,
            default => throw new LogicException(sprintf('The quality step "%s" returned %s: return an exit code, a boolean, a Process or nothing.', $label, get_debug_type($result))),
        };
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
