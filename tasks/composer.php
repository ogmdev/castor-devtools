<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools\Task;

use Castor\Attribute\AsListener;
use Castor\Attribute\AsRawTokens;
use Castor\Attribute\AsTask;
use Castor\Event\FunctionsResolvedEvent;
use Ogmdev\CastorDevtools\Composer;
use Ogmdev\CastorDevtools\StandardTasks;

#[AsListener(FunctionsResolvedEvent::class)]
function configure_composer_tasks(FunctionsResolvedEvent $event): void
{
    $event->taskDescriptors = StandardTasks::declaredIn(__FILE__)->configure($event->taskDescriptors);
}

/**
 * @param  list<string>  $arguments
 */
#[AsTask(description: 'Runs a Composer command in a one-off container of the PHP service, then reloads the workers and consumers when it changed vendor; write -- before an option Castor reads too, such as --help.')]
function composer(#[AsRawTokens] array $arguments = []): void
{
    (new Composer)->runComposerCommandThenReload($arguments);
}
