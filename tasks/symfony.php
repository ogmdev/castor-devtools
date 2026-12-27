<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools\Task;

use Castor\Attribute\AsListener;
use Castor\Attribute\AsRawTokens;
use Castor\Attribute\AsTask;
use Castor\Event\FunctionsResolvedEvent;
use Ogmdev\CastorDevtools\StandardTasks;
use Ogmdev\CastorDevtools\SymfonyApp;

#[AsListener(FunctionsResolvedEvent::class)]
function configure_symfony_tasks(FunctionsResolvedEvent $event): void
{
    $event->taskDescriptors = StandardTasks::declaredIn(__FILE__)->configure($event->taskDescriptors);
}

/**
 * @param  list<string>  $arguments
 */
#[AsTask(description: 'Runs a bin/console command in the PHP container; write -- before an option Castor reads too, such as --help.')]
function console(#[AsRawTokens] array $arguments = []): void
{
    (new SymfonyApp)->runConsoleCommand($arguments);
}

#[AsTask(description: 'Clears the Symfony cache.')]
function cacheClear(): void
{
    (new SymfonyApp)->clearCache();
}

#[AsTask(description: 'Opens a shell in the PHP container.')]
function shell(): void
{
    (new SymfonyApp)->openPhpShell();
}

/**
 * @param  list<string>  $arguments
 */
#[AsTask(description: 'Runs the test suite in the PHP container; write -- before an option Castor reads too, such as --help.')]
function test(#[AsRawTokens] array $arguments = []): void
{
    (new SymfonyApp)->runTests($arguments);
}
