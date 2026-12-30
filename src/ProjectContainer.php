<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class ProjectContainer
{
    public function __construct(
        public string $id,
        public string $service,
        public string $state = 'running',
        public int $exitCode = 0,
        public bool $outOfMemory = false,
        public string $startError = '',
        public int $restartCount = 0,
        public float $startedAt = 0.0,
        public float $finishedAt = 0.0,
        public bool $oneOff = false,
        public bool $unhealthy = false,
        public bool $routed = false,
        public bool $stopRequested = false,
        public bool $stopRequestMayBeForgotten = false,
        public bool $failsInALoop = false,
        public bool $restartLoopMayBeForgotten = false,
    ) {}

    public function isUp(): bool
    {
        return in_array($this->state, ['running', 'restarting'], true);
    }

    public function knowingFromEvents(bool $stopRequested, bool $stopRequestMayBeForgotten, bool $failsInALoop, bool $restartLoopMayBeForgotten): self
    {
        return new self(...[
            ...get_object_vars($this),
            'stopRequested' => $stopRequested,
            'stopRequestMayBeForgotten' => $stopRequestMayBeForgotten,
            'failsInALoop' => $failsInALoop,
            'restartLoopMayBeForgotten' => $restartLoopMayBeForgotten,
        ]);
    }
}
