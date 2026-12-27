<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools\Task;

use Castor\Attribute\AsListener;
use Castor\Attribute\AsTask;
use Castor\Event\FunctionsResolvedEvent;
use Ogmdev\CastorDevtools\CurrentCheckout;
use Ogmdev\CastorDevtools\StandardTasks;
use Ogmdev\CastorDevtools\WorktreeSetup;

#[AsListener(FunctionsResolvedEvent::class)]
function configure_worktree_tasks(FunctionsResolvedEvent $event): void
{
    $event->taskDescriptors = StandardTasks::declaredIn(__FILE__)->configure($event->taskDescriptors);
}

#[AsTask(description: 'Prepares a git worktree: clones, copies and links from the main checkout what the project declares.')]
function worktreeInit(): void
{
    (new WorktreeSetup(CurrentCheckout::get()))->run();
}
