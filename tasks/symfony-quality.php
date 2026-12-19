<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools\Task;

use Castor\Attribute\AsListener;
use Castor\Attribute\AsTask;
use Castor\Event\FunctionsResolvedEvent;
use Ogmdev\CastorDevtools\StandardTasks;
use Ogmdev\CastorDevtools\SymfonyQualityPreset;

#[AsListener(FunctionsResolvedEvent::class)]
function configure_symfony_quality_tasks(FunctionsResolvedEvent $event): void
{
    $event->taskDescriptors = StandardTasks::declaredIn(__FILE__)->configure($event->taskDescriptors);
}

#[AsTask(description: 'Runs every check read-only: PHPStan, Rector, PHP CS Fixer and the agent rules.')]
function qualityCheck(): int
{
    return (new SymfonyQualityPreset)->check()->run();
}

#[AsTask(description: 'Applies Rector, then PHP CS Fixer, which formats what Rector wrote.')]
function qualityFix(): int
{
    return (new SymfonyQualityPreset)->fix()->run();
}
