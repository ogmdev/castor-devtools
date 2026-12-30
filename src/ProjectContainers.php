<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Symfony\Component\Process\Process;

use function Castor\context;
use function Castor\run;

final readonly class ProjectContainers
{
    private const array ExitCodesOfAGracefulStop = [0, 130, 143];

    private const int ExitCodeOfAKilledContainer = 137;

    private const int ExitCodeDockerGivesToAContainerItLost = 255;

    private const array RestartPoliciesOnlyAStopRequestEnds = ['always', 'unless-stopped'];

    private const int FailedExitsThatMakeALoop = 2;

    private const int RecentExitsWindowInSeconds = 600;

    private const int SecondsAfterWhichDockerForgetsTheRestartsOfAContainer = 10;

    public function __construct(private DockerCompose $docker, private IngressRouting $routing = new IngressRouting) {}

    /**
     * @return list<Finding>
     */
    public function findings(): array
    {
        $configuration = $this->runQuietly($this->buildCheckConfigurationCommand());

        if (! $configuration->isSuccessful()) {
            return [$this->composeFailureFinding($configuration->getErrorOutput())];
        }

        $listing = $this->runQuietly($this->buildProjectContainerIdsCommand());

        if (! $listing->isSuccessful()) {
            return [$this->composeFailureFinding($listing->getErrorOutput())];
        }

        $ids = $this->parseContainerIds($listing->getOutput());

        if ($ids === []) {
            return $this->findingsFor([]);
        }

        $inspected = $this->runQuietly($this->buildInspectContainersCommand($ids))->getOutput();

        if (! json_validate($inspected)) {
            return [$this->uncheckedFinding('not checked: docker inspect did not describe the containers of the project.')];
        }

        $everyService = $this->runQuietly($this->docker->buildServiceNamesCommand());
        $declaredServices = $this->docker->parseServiceNames($everyService->isSuccessful()
            ? $everyService->getOutput()
            : $this->runQuietly($this->buildServicesWithoutProfileCommand())->getOutput());
        $containers = $this->parseProjectContainers($inspected);
        $undeclaredServices = $this->undeclaredServices($containers, $declaredServices);

        return [
            ...$this->findingsOfDeclaredServices($this->containersOfDeclaredServices($containers, $declaredServices)),
            ...($everyService->isSuccessful() || $undeclaredServices === [] ? [] : [$this->refusedProfileFinding($undeclaredServices, $everyService->getErrorOutput())]),
        ];
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<Finding>
     */
    public function findingsFor(array $containers): array
    {
        if ($containers === []) {
            return [Finding::ok('Project containers', 'none created yet.')];
        }

        $running = $this->countRunning($containers);
        $findings = [
            ...array_map($this->restartingServiceFinding(...), $this->restartingServices($containers)),
            ...array_map($this->unstartableServiceFinding(...), $this->containersThatCouldNotStart($containers)),
            ...($running === 0 ? [] : array_map($this->neverStartedServiceFinding(...), $this->servicesNeverStarted($containers))),
            ...array_map($this->outOfMemoryServiceFinding(...), $this->servicesKilledForLackOfMemory($containers)),
            ...($running === 0 ? $this->stoppedStackFindings($containers) : $this->exitedServiceFindings($containers)),
            ...array_map($this->unhealthyServiceFinding(...), $this->unhealthyServicesTheIngressDoesNotRoute($containers)),
            ...array_map($this->forgottenRestartsFinding(...), $this->servicesWhoseRestartLoopDockerMayHaveForgotten($containers)),
        ];

        return $findings === []
            ? [Finding::ok('Project containers', sprintf('%d running, %d stopped.', $running, count($containers) - $running))]
            : $findings;
    }

    /**
     * @return list<string>
     */
    public function buildCheckConfigurationCommand(): array
    {
        return $this->docker->buildComposeCommand(['config', '--quiet']);
    }

    /**
     * @return list<string>
     */
    public function buildServicesWithoutProfileCommand(): array
    {
        return $this->docker->buildComposeCommand(['config', '--services']);
    }

    /**
     * @return list<string>
     */
    public function buildProjectContainerIdsCommand(): array
    {
        return $this->docker->buildComposeCommand(['ps', '--all', '--quiet']);
    }

    /**
     * @return list<string>
     */
    public function parseContainerIds(string $output): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $output))));
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function buildInspectContainersCommand(array $ids): array
    {
        return ['docker', 'inspect', ...$ids];
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<ProjectContainer>
     */
    public function withEvents(array $containers, DockerEvents $events): array
    {
        return array_map(function (ProjectContainer $container) use ($events): ProjectContainer {
            $failsInALoop = $this->restartedRepeatedly($container) && $this->keepsFailing($container, $events);

            return $container->knowingFromEvents(
                stopRequested: $container->stopRequested || $events->endWithAStopOf($container->id),
                stopRequestMayBeForgotten: ! $events->wouldShowTheStopBehindAnExitAt($container->finishedAt),
                failsInALoop: $failsInALoop,
                restartLoopMayBeForgotten: ! $failsInALoop && $this->mayHaveRestartedInALoopDockerForgot($container, $events),
            );
        }, $containers);
    }

    /**
     * @return list<ProjectContainer>
     */
    public function parseProjectContainers(string $inspectJson): array
    {
        $decoded = json_decode($inspectJson, true);
        $containers = [];

        foreach (is_array($decoded) ? $decoded : [] as $container) {
            $labels = is_array($container) ? ($container['Config']['Labels'] ?? null) : null;

            if (! is_array($labels) || ! is_string($labels['com.docker.compose.service'] ?? null)) {
                continue;
            }

            $state = is_array($container['State'] ?? null) ? $container['State'] : [];
            $networks = $container['NetworkSettings']['Networks'] ?? null;
            $restartPolicy = $container['HostConfig']['RestartPolicy']['Name'] ?? null;

            $containers[] = new ProjectContainer(
                id: is_string($container['Id'] ?? null) ? $container['Id'] : '',
                service: $labels['com.docker.compose.service'],
                state: is_string($state['Status'] ?? null) ? $state['Status'] : '',
                exitCode: is_int($state['ExitCode'] ?? null) ? $state['ExitCode'] : 0,
                outOfMemory: ($state['OOMKilled'] ?? false) === true,
                startError: is_string($state['Error'] ?? null) ? trim($state['Error']) : '',
                restartCount: is_int($container['RestartCount'] ?? null) ? $container['RestartCount'] : 0,
                startedAt: DockerEvents::secondsOf(is_string($state['StartedAt'] ?? null) ? $state['StartedAt'] : ''),
                finishedAt: DockerEvents::secondsOf(is_string($state['FinishedAt'] ?? null) ? $state['FinishedAt'] : ''),
                oneOff: ($labels['com.docker.compose.oneoff'] ?? null) === 'True',
                unhealthy: ($state['Health']['Status'] ?? null) === 'unhealthy',
                routed: $this->routing->routes($labels, is_array($networks) ? array_keys($networks) : []),
                stopRequested: in_array($restartPolicy, self::RestartPoliciesOnlyAStopRequestEnds, true),
            );
        }

        return $containers;
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @param  list<string>  $declaredServices
     * @return list<ProjectContainer>
     */
    public function containersOfDeclaredServices(array $containers, array $declaredServices): array
    {
        return array_values(array_filter(
            $containers,
            static fn (ProjectContainer $container): bool => ! $container->oneOff && in_array($container->service, $declaredServices, true),
        ));
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @param  list<string>  $declaredServices
     * @return list<string>
     */
    private function undeclaredServices(array $containers, array $declaredServices): array
    {
        return $this->servicesOf($containers, static fn (ProjectContainer $container): bool => ! $container->oneOff && ! in_array($container->service, $declaredServices, true));
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<string>
     */
    private function unhealthyServicesTheIngressDoesNotRoute(array $containers): array
    {
        return $this->servicesOf($containers, static fn (ProjectContainer $container): bool => $container->state === 'running' && $container->unhealthy && ! $container->routed);
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<string>
     */
    private function restartingServices(array $containers): array
    {
        return $this->servicesOf($containers, static fn (ProjectContainer $container): bool => match ($container->state) {
            'restarting' => $container->exitCode !== 0 || $container->failsInALoop,
            'running' => $container->failsInALoop,
            default => false,
        });
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<string>
     */
    private function servicesWhoseRestartLoopDockerMayHaveForgotten(array $containers): array
    {
        return array_values(array_diff(
            $this->servicesOf($containers, static fn (ProjectContainer $container): bool => $container->isUp() && $container->restartLoopMayBeForgotten),
            $this->restartingServices($containers),
        ));
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<ProjectContainer>
     */
    private function containersThatCouldNotStart(array $containers): array
    {
        return array_values(array_filter($containers, $this->couldNotStart(...)));
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<string>
     */
    private function servicesNeverStarted(array $containers): array
    {
        return $this->servicesOf($containers, static fn (ProjectContainer $container): bool => $container->state === 'created' && $container->startError === '');
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<string>
     */
    private function servicesKilledForLackOfMemory(array $containers): array
    {
        return $this->servicesOf($containers, fn (ProjectContainer $container): bool => $this->exitedOnItsOwn($container)
            && $container->outOfMemory
            && $container->exitCode === self::ExitCodeOfAKilledContainer);
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<string>
     */
    private function servicesDockerMayHaveLost(array $containers): array
    {
        return $this->servicesOf($containers, fn (ProjectContainer $container): bool => $this->exitedOnItsOwn($container)
            && $container->exitCode === self::ExitCodeDockerGivesToAContainerItLost);
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<ProjectContainer>
     */
    private function crashedContainers(array $containers): array
    {
        $codesReportedElsewhere = [...self::ExitCodesOfAGracefulStop, self::ExitCodeOfAKilledContainer, self::ExitCodeDockerGivesToAContainerItLost];

        return array_values(array_filter($containers, fn (ProjectContainer $container): bool => $this->exitedOnItsOwn($container) && ! in_array($container->exitCode, $codesReportedElsewhere, true)));
    }

    /**
     * @param  list<ProjectContainer>  $containers
     */
    private function countRunning(array $containers): int
    {
        return count(array_filter($containers, static fn (ProjectContainer $container): bool => $container->isUp()));
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @param  callable(ProjectContainer): bool  $matches
     * @return list<string>
     */
    private function servicesOf(array $containers, callable $matches): array
    {
        return array_values(array_unique(array_column(array_filter($containers, $matches), 'service')));
    }

    private function restartedRepeatedly(ProjectContainer $container): bool
    {
        return $container->restartCount >= self::FailedExitsThatMakeALoop;
    }

    private function keepsFailing(ProjectContainer $container, DockerEvents $events): bool
    {
        if ($this->lastExitDockerHoldsWasGraceful($container, $events)) {
            return false;
        }

        $failureTimes = array_column(array_filter(
            $events->exitsOf($container->id),
            static fn (array $exit): bool => $exit['time'] >= $events->readAt - self::RecentExitsWindowInSeconds && ! in_array($exit['exitCode'], self::ExitCodesOfAGracefulStop, true),
        ), 'time');

        if (count($failureTimes) < self::FailedExitsThatMakeALoop) {
            return false;
        }

        $longestTimeBetweenFailures = max(0.0, ...array_map(static fn (float $previous, float $next): float => $next - $previous, array_slice($failureTimes, 0, -1), array_slice($failureTimes, 1)));

        return $events->readAt - $container->startedAt <= max(self::SecondsAfterWhichDockerForgetsTheRestartsOfAContainer, 2 * $longestTimeBetweenFailures);
    }

    private function mayHaveRestartedInALoopDockerForgot(ProjectContainer $container, DockerEvents $events): bool
    {
        $startOfTheRecentExits = $events->readAt - self::RecentExitsWindowInSeconds;

        return $this->restartedRepeatedly($container)
            && $container->startedAt > $startOfTheRecentExits
            && ! $events->goBackTo($startOfTheRecentExits)
            && ! $this->lastExitDockerHoldsWasGraceful($container, $events);
    }

    private function lastExitDockerHoldsWasGraceful(ProjectContainer $container, DockerEvents $events): bool
    {
        $exits = $events->exitsOf($container->id);

        return $exits !== [] && in_array($exits[array_key_last($exits)]['exitCode'], self::ExitCodesOfAGracefulStop, true);
    }

    private function couldNotStart(ProjectContainer $container): bool
    {
        return $container->startError !== '' && in_array($container->state, ['created', 'exited'], true);
    }

    private function exitedOnItsOwn(ProjectContainer $container): bool
    {
        return $container->state === 'exited'
            && ! $this->couldNotStart($container)
            && ! $container->stopRequested;
    }

    private function errorWithoutTheWarningsOfCompose(string $errorOutput): string
    {
        $lines = array_filter(
            array_map(trim(...), explode("\n", $errorOutput)),
            static fn (string $line): bool => $line !== '' && ! str_contains($line, 'level=warning'),
        );

        return implode(' ', $lines);
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<Finding>
     */
    private function findingsOfDeclaredServices(array $containers): array
    {
        if (! array_any($containers, $this->needsEvents(...))) {
            return $this->findingsFor($containers);
        }

        return $this->findingsFor($this->withEvents($containers, $this->readEvents()));
    }

    private function needsEvents(ProjectContainer $container): bool
    {
        return $this->restartedRepeatedly($container) || ($this->exitedOnItsOwn($container) && $container->exitCode !== 0);
    }

    private function readEvents(): DockerEvents
    {
        $dockerTime = trim($this->runQuietly(DockerEvents::buildDockerTimeCommand())->getOutput());

        return DockerEvents::parse(
            $dockerTime === '' ? '' : $this->runQuietly(DockerEvents::buildEventsHeldAtCommand($dockerTime))->getOutput(),
            $dockerTime,
        );
    }

    /**
     * @param  list<string>  $command
     */
    private function runQuietly(array $command): Process
    {
        return run($command, context()->withAllowFailure()->withQuiet());
    }

    private function composeFailureFinding(string $errorOutput): Finding
    {
        $error = $this->errorWithoutTheWarningsOfCompose($errorOutput);

        return new Finding(
            subject: 'Project containers',
            severity: FindingSeverity::Blocking,
            detail: 'docker compose refuses the project: its containers cannot be started.',
            remedy: sprintf('Fix what the error names, often the compose file or a variable of .env, then run "%s" again.', $this->docker->project->task(TaskKey::Doctor)),
            effort: 'a few minutes',
            documentationUrl: $this->docker->project->troubleshootingDocumentationUrl,
            evidence: $error === '' ? null : $error,
        );
    }

    /**
     * @param  non-empty-list<string>  $services
     */
    private function refusedProfileFinding(array $services, string $errorOutput): Finding
    {
        $error = $this->errorWithoutTheWarningsOfCompose($errorOutput);

        return new Finding(
            subject: 'Project containers',
            severity: FindingSeverity::Unknown,
            detail: sprintf('not checked: %s. docker compose refuses a service behind a profile, so it does not list them all.', implode(', ', $services)),
            remedy: sprintf('Fix what the error names, then run "%s" again.', $this->docker->project->task(TaskKey::Doctor)),
            documentationUrl: $this->docker->project->troubleshootingDocumentationUrl,
            evidence: $error === '' ? null : $error,
        );
    }

    private function uncheckedFinding(string $detail): Finding
    {
        return new Finding(
            subject: 'Project containers',
            severity: FindingSeverity::Unknown,
            detail: $detail,
            remedy: sprintf('Run "%s" again.', $this->docker->project->task(TaskKey::Doctor)),
        );
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<Finding>
     */
    private function stoppedStackFindings(array $containers): array
    {
        $exits = [
            ...array_map(static fn (ProjectContainer $crash): string => sprintf('%s (code %d)', $crash->service, $crash->exitCode), $this->crashedContainers($containers)),
            ...array_map(static fn (string $service): string => sprintf('%s (code 255)', $service), $this->servicesDockerMayHaveLost($containers)),
        ];

        if ($exits === []) {
            return [];
        }

        return [$this->finding(
            FindingSeverity::Unknown,
            sprintf('nothing runs, and these exited on an error: %s. A crash, a reboot or an old stop can all leave that.', implode(', ', $exits)),
            sprintf('Run "%s", then "%s" if one stops again.', $this->docker->project->task(TaskKey::Start), $this->docker->project->task(TaskKey::Logs, '--service=...')),
        )];
    }

    private function unhealthyServiceFinding(string $service): Finding
    {
        return $this->finding(
            FindingSeverity::Warning,
            sprintf('%s fails its healthcheck.', $service),
            sprintf('Read why with "%s", or turn the healthcheck off in compose when the service does not run what it probes.', $this->docker->project->task(TaskKey::Logs, '--service='.$service)),
        );
    }

    /**
     * @param  list<ProjectContainer>  $containers
     * @return list<Finding>
     */
    private function exitedServiceFindings(array $containers): array
    {
        $lostServices = $this->servicesDockerMayHaveLost($containers);
        $exits = $this->crashedContainers($containers);
        $crashes = array_values(array_filter($exits, static fn (ProjectContainer $exit): bool => ! $exit->stopRequestMayBeForgotten));
        $unexplainedExits = array_values(array_filter($exits, static fn (ProjectContainer $exit): bool => $exit->stopRequestMayBeForgotten));

        return [
            ...array_map($this->crashedServiceFinding(...), $crashes),
            ...($unexplainedExits === [] ? [] : [$this->unexplainedExitsFinding($unexplainedExits)]),
            ...($lostServices === [] ? [] : [$this->lostServicesFinding($lostServices)]),
        ];
    }

    private function forgottenRestartsFinding(string $service): Finding
    {
        return $this->finding(
            FindingSeverity::Unknown,
            sprintf('%s restarted several times and runs now: a slow restart loop is not checked. Docker no longer holds the events of the last %d minutes, where a loop shows.', $service, intdiv(self::RecentExitsWindowInSeconds, 60)),
            $this->readLogsRemedy($service),
        );
    }

    private function restartingServiceFinding(string $service): Finding
    {
        return $this->finding(FindingSeverity::Blocking, sprintf('%s keeps restarting.', $service), $this->readLogsRemedy($service));
    }

    private function crashedServiceFinding(ProjectContainer $crash): Finding
    {
        return $this->finding(
            FindingSeverity::Warning,
            sprintf('%s exited with code %d.', $crash->service, $crash->exitCode),
            $this->readLogsRemedy($crash->service),
        );
    }

    /**
     * @param  non-empty-list<ProjectContainer>  $exits
     */
    private function unexplainedExitsFinding(array $exits): Finding
    {
        return $this->finding(
            FindingSeverity::Unknown,
            sprintf(
                'exited on an error: %s. Docker no longer remembers whether it was a crash or a stop you asked for.',
                implode(', ', array_map(static fn (ProjectContainer $exit): string => sprintf('%s (code %d)', $exit->service, $exit->exitCode), $exits)),
            ),
            sprintf('If you did not stop them, run "%s", then "%s" if one stops again.', $this->docker->project->task(TaskKey::Start), $this->docker->project->task(TaskKey::Logs, '--service=...')),
        );
    }

    private function neverStartedServiceFinding(string $service): Finding
    {
        return $this->finding(
            FindingSeverity::Warning,
            sprintf('%s was created but never started, often because a service it depends on was not ready in time.', $service),
            sprintf('Run "%s".', $this->docker->project->task(TaskKey::Start, '--service='.$service)),
        );
    }

    private function unstartableServiceFinding(ProjectContainer $failure): Finding
    {
        return $this->finding(
            FindingSeverity::Warning,
            sprintf('%s could not start: %s', $failure->service, $failure->startError),
            sprintf('Fix what the error names, then run "%s".', $this->docker->project->task(TaskKey::Start, '--service='.$failure->service)),
        );
    }

    private function outOfMemoryServiceFinding(string $service): Finding
    {
        return $this->finding(
            FindingSeverity::Warning,
            sprintf('%s was killed for lack of memory.', $service),
            sprintf('Raise its memory limit in compose, or the memory of the Docker engine, then run "%s".', $this->docker->project->task(TaskKey::Start, '--service='.$service)),
        );
    }

    /**
     * @param  non-empty-list<string>  $services
     */
    private function lostServicesFinding(array $services): Finding
    {
        return $this->finding(
            FindingSeverity::Warning,
            sprintf('exited with code 255: %s. Docker gives this code to the containers that ran when it was killed, and PHP to a fatal error.', implode(', ', $services)),
            sprintf('Run "%s", then "%s" if one stops again.', $this->docker->project->task(TaskKey::Start), $this->docker->project->task(TaskKey::Logs, '--service=...')),
        );
    }

    private function readLogsRemedy(string $service): string
    {
        return sprintf('Read why with "%s".', $this->docker->project->task(TaskKey::Logs, '--service='.$service));
    }

    private function finding(FindingSeverity $severity, string $detail, string $remedy): Finding
    {
        return new Finding(
            subject: 'Project containers',
            severity: $severity,
            detail: $detail,
            remedy: $remedy,
            effort: 'a few minutes',
            documentationUrl: $this->docker->project->troubleshootingDocumentationUrl,
        );
    }
}
