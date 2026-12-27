<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools\Task;

use Castor\Attribute\AsListener;
use Castor\Attribute\AsRawTokens;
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

#[AsTask(description: 'Warms the Symfony cache of the dev environment, then runs the PHPStan analyses of the project.')]
function phpstan(): int
{
    return (new SymfonyQualityPreset)->runPhpStan();
}

/**
 * @param  list<string>  $arguments
 */
#[AsTask(description: 'Warms the Symfony cache of the dev environment, then runs Rector, which rewrites the code; --dry-run only lists the changes.')]
function rector(#[AsRawTokens] array $arguments = []): int
{
    return (new SymfonyQualityPreset)->runRector($arguments);
}
