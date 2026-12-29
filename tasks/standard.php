<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools\Task;

use Castor\Attribute\AsListener;
use Castor\Attribute\AsOption;
use Castor\Attribute\AsTask;
use Castor\Event\FunctionsResolvedEvent;
use Ogmdev\CastorDevtools\DeveloperGuide;
use Ogmdev\CastorDevtools\DockerCompose;
use Ogmdev\CastorDevtools\Doctor;
use Ogmdev\CastorDevtools\Environment;
use Ogmdev\CastorDevtools\Ingress;
use Ogmdev\CastorDevtools\StandardTasks;

#[AsListener(FunctionsResolvedEvent::class)]
function configure_standard_tasks(FunctionsResolvedEvent $event): void
{
    $event->taskDescriptors = StandardTasks::declaredIn(__FILE__)->configure($event->taskDescriptors);
}

#[AsTask(description: 'Shows the everyday commands.')]
function help(): void
{
    (new DeveloperGuide)->showEverydayCommands();
}

#[AsTask(description: 'Diagnoses the local environment: subdomains, certificates, Docker, ingress and vhosts.')]
function doctor(): int
{
    return (new Doctor)->run();
}

#[AsTask(description: 'Starts the shared ingress, then the containers, or one service with --service=.')]
function start(#[AsOption(description: 'The service to act on, all of them when omitted.', autocomplete: DockerCompose::class.'::completeServiceNames')] ?string $service = null): void
{
    (new Ingress)->ensureRunning();
    (new DockerCompose)->startContainers($service);
    (new Environment)->ensureTlsOnStart($service);
}

#[AsTask(description: 'Stops the containers, or one service with --service=.')]
function stop(#[AsOption(description: 'The service to act on, all of them when omitted.', autocomplete: DockerCompose::class.'::completeServiceNames')] ?string $service = null): void
{
    (new DockerCompose)->stopContainers($service);
}

#[AsTask(description: 'Restarts the containers, or one service with --service=.')]
function restart(#[AsOption(description: 'The service to act on, all of them when omitted.', autocomplete: DockerCompose::class.'::completeServiceNames')] ?string $service = null): void
{
    (new DockerCompose)->restartContainers($service);
}

#[AsTask(description: 'Shows the status of the containers.')]
function status(): void
{
    (new DockerCompose)->showContainerStatus();
}

#[AsTask(description: 'Shows the logs; --service= and --follow for debugging.')]
function logs(#[AsOption(description: 'The service to act on, all of them when omitted.', autocomplete: DockerCompose::class.'::completeServiceNames')] ?string $service = null, int $tail = 100, bool $follow = false): void
{
    (new DockerCompose)->streamLogs($service, $tail, $follow);
}

#[AsTask(description: 'Rebuilds the Compose images, pulling their base images first.')]
function rebuildContainers(bool $noCache = false): void
{
    (new DockerCompose)->rebuildContainers($noCache);
}

#[AsTask(description: 'Installs mkcert if needed and issues the certificates served over https on port 8443.')]
function tls(): void
{
    (new Environment)->enableTls();
}

#[AsTask(description: 'Shows the URLs of the application.')]
function urls(): void
{
    (new Environment)->showUrls();
}

#[AsTask(description: 'Declares the *.{domain} subdomains in /etc/hosts.')]
function hosts(): void
{
    (new Environment)->applyHosts();
}
