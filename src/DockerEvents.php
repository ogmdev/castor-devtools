<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class DockerEvents
{
    private const string Format = '{{.TimeNano}} {{.Actor.ID}} {{.Action}} {{index .Actor.Attributes "exitCode"}}';

    private const int NanosecondsPerSecond = 1_000_000_000;

    private const float SecondsBetweenAStopAndTheExitItCauses = 1.0;

    /**
     * @param  array<array-key, 'start'|'stop'>  $lastStartOrStopByContainerId
     * @param  array<array-key, list<array{time: float, exitCode: int}>>  $exitsByContainerId
     */
    private function __construct(
        public float $readAt,
        private ?float $oldestTime,
        private array $lastStartOrStopByContainerId,
        private array $exitsByContainerId,
    ) {}

    /**
     * @return list<string>
     */
    public static function buildDockerTimeCommand(): array
    {
        return ['docker', 'info', '--format', '{{.SystemTime}}'];
    }

    /**
     * @return list<string>
     */
    public static function buildEventsHeldAtCommand(string $dockerTime): array
    {
        return ['docker', 'events', '--since=0', '--until='.$dockerTime, '--format='.self::Format];
    }

    public static function parse(string $output, string $dockerTime): self
    {
        $oldestTime = null;
        $lastStartOrStop = [];
        $exits = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^(\d{19}) (\S+) (.*)$/', trim($line), $matches) !== 1) {
                continue;
            }

            [, $nanoseconds, $containerId, $event] = $matches;
            $time = (int) $nanoseconds / self::NanosecondsPerSecond;
            $oldestTime ??= $time;

            if ($event === 'start' || $event === 'stop') {
                $lastStartOrStop[$containerId] = $event;
            } elseif (preg_match('/^die (\d+)$/', $event, $exit) === 1) {
                $exits[$containerId][] = ['time' => $time, 'exitCode' => (int) $exit[1]];
            }
        }

        return new self(self::secondsOf($dockerTime), $oldestTime, $lastStartOrStop, $exits);
    }

    public static function secondsOf(string $dockerTime): float
    {
        $time = $dockerTime === '' ? false : date_create_immutable($dockerTime);

        return $time === false ? 0.0 : (float) $time->format('U.u');
    }

    public function goBackTo(float $time): bool
    {
        return $this->oldestTime !== null && $this->oldestTime <= $time;
    }

    public function wouldShowTheStopBehindAnExitAt(float $exitTime): bool
    {
        return $this->oldestTime !== null && $this->oldestTime < $exitTime - self::SecondsBetweenAStopAndTheExitItCauses;
    }

    public function endWithAStopOf(string $containerId): bool
    {
        return ($this->lastStartOrStopByContainerId[$containerId] ?? null) === 'stop';
    }

    /**
     * @return list<array{time: float, exitCode: int}>
     */
    public function exitsOf(string $containerId): array
    {
        return $this->exitsByContainerId[$containerId] ?? [];
    }
}
