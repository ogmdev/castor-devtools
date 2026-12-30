<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\DockerCompose;
use Ogmdev\CastorDevtools\DockerEvents;
use Ogmdev\CastorDevtools\Finding;
use Ogmdev\CastorDevtools\FindingSeverity;
use Ogmdev\CastorDevtools\ProjectContainer;
use Ogmdev\CastorDevtools\ProjectContainers;

function projectContainers(): ProjectContainers
{
    return new ProjectContainers(new DockerCompose(sampleProject(), Checkout::main('/home/dev/acme')));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function projectContainer(string $service, array $overrides = []): ProjectContainer
{
    return new ProjectContainer(...['id' => 'id-'.$service, 'service' => $service, ...$overrides]);
}

/**
 * @param  list<array{int, string}>  $events
 */
function dockerEvents(array $events, int $readAt): DockerEvents
{
    $lines = array_map(static fn (array $event): string => sprintf('%d000000000 %s', 1_800_000_000 + $event[0], $event[1]), $events);

    return DockerEvents::parse(implode("\n", $lines), gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000 + $readAt));
}

/**
 * @param  list<Finding>  $findings
 * @return list<string>
 */
function findingDetails(array $findings): array
{
    return array_map(static fn (Finding $finding): string => $finding->detail, $findings);
}

test('the containers of the project are read from docker inspect, without the one-off runs and the services compose no longer declares', function (): void {
    $inspected = static fn (string $service, string $oneOff = 'False'): array => [
        'Id' => 'id-'.$service,
        'RestartCount' => 3,
        'State' => ['Status' => 'exited', 'ExitCode' => 137, 'OOMKilled' => true, 'Error' => '', 'StartedAt' => '1970-01-01T00:00:01.5Z', 'FinishedAt' => '1970-01-01T00:00:02.123456789Z', 'Health' => ['Status' => 'unhealthy']],
        'Config' => ['Labels' => ['com.docker.compose.service' => $service, 'com.docker.compose.oneoff' => $oneOff, 'local-ingress.enable' => 'true']],
        'HostConfig' => ['RestartPolicy' => ['Name' => 'unless-stopped', 'MaximumRetryCount' => 0]],
        'NetworkSettings' => ['Networks' => ['acme_default' => [], ...($service === '8080' ? ['local-ingress' => []] : [])]],
    ];
    $containers = projectContainers()->parseProjectContainers(json_encode([$inspected('8080'), $inspected('php', 'True'), $inspected('removed')], JSON_THROW_ON_ERROR));

    expect($containers)->toHaveCount(3)
        ->and(array_column($containers, 'routed'))->toBe([true, false, false])
        ->and(projectContainers()->containersOfDeclaredServices($containers, ['8080', 'php']))->toEqual([
            new ProjectContainer(id: 'id-8080', service: '8080', state: 'exited', exitCode: 137, outOfMemory: true, restartCount: 3, startedAt: 1.5, finishedAt: 2.123456, unhealthy: true, routed: true, stopRequested: true),
        ])
        ->and(projectContainers()->buildProjectContainerIdsCommand())->toBe(['docker', 'compose', 'ps', '--all', '--quiet'])
        ->and(projectContainers()->parseContainerIds("aa\nbb\n"))->toBe(['aa', 'bb']);
});

test('the events are read up to the time docker gives, so a clock behind the workstation makes nothing wait', function (): void {
    expect(DockerEvents::buildDockerTimeCommand())->toBe(['docker', 'info', '--format', '{{.SystemTime}}'])
        ->and(DockerEvents::buildEventsHeldAtCommand('2026-12-29T22:52:47.991934333+01:00'))->toBe([
            'docker', 'events', '--since=0', '--until=2026-12-29T22:52:47.991934333+01:00',
            '--format={{.TimeNano}} {{.Actor.ID}} {{.Action}} {{index .Actor.Attributes "exitCode"}}',
        ]);
});

test('a consumer that fails in a loop blocks, even between two crashes, and one that recycles itself, recovered or was restarted after its crashes does not', function (): void {
    $running = static fn (string $service, int $startedAt): ProjectContainer => projectContainer($service, ['restartCount' => 3, 'startedAt' => 1_800_000_000.0 + $startedAt]);
    $events = dockerEvents([
        [-200, 'id-recycles die 0'],
        [0, 'id-crashes-slowly die 1'], [1, 'id-recycles die 0'],
        [180, 'id-crashes-slowly die 255'], [181, 'id-recycles die 143'],
        [200, 'id-recovered die 1'], [201, 'id-recovered die 1'], [203, 'id-recovered die 1'],
        [300, 'id-restarted-by-hand die 1'], [340, 'id-restarted-by-hand die 1'], [390, 'id-restarted-by-hand die 143'],
        [395, 'id-just-restarted die 1'], [396, 'id-just-restarted die 1'],
    ], readAt: 400);
    $findings = projectContainers()->findingsFor([
        projectContainer('crashes', ['state' => 'restarting', 'exitCode' => 3]),
        projectContainer('recycles-now', ['state' => 'restarting', 'restartCount' => 8]),
        ...projectContainers()->withEvents([$running('crashes-slowly', 181), $running('recycles', 182), $running('recovered', 204), $running('restarted-by-hand', 391), $running('just-restarted', 397)], $events),
    ]);

    expect(findingDetails($findings))->toBe(['crashes keeps restarting.', 'crashes-slowly keeps restarting.', 'just-restarted keeps restarting.'])
        ->and($findings[0]->severity)->toBe(FindingSeverity::Blocking)
        ->and($findings[0]->remedy)->toContain('"castor docker:logs --service=crashes"');
});

test('a restart loop slower than the events docker still holds is told not checked, instead of running, unless they hold a graceful last exit', function (): void {
    $restarted = static fn (string $service, int $startedAt): ProjectContainer => projectContainer($service, ['restartCount' => 3, 'startedAt' => 1_800_000_000.0 + $startedAt]);
    $containers = [$restarted('crashes-slowly', 181), $restarted('just-restarted', 397), $restarted('recycles', 282), $restarted('settled', -300), projectContainer('never-restarted')];
    $heldForFourMinutes = dockerEvents([[160, 'id-never-restarted exec_die: curl localhost 0'], [180, 'id-crashes-slowly die 255'], [281, 'id-recycles die 0'], [395, 'id-just-restarted die 1'], [396, 'id-just-restarted die 1']], readAt: 400);
    $findings = projectContainers()->findingsFor(projectContainers()->withEvents($containers, $heldForFourMinutes));

    expect(findingDetails($findings))->toBe([
        'just-restarted keeps restarting.',
        'crashes-slowly restarted several times and runs now: a slow restart loop is not checked. Docker no longer holds the events of the last 10 minutes, where a loop shows.',
    ])->and($findings[1]->severity)->toBe(FindingSeverity::Unknown)
        ->and($findings[1]->remedy)->toContain('"castor docker:logs --service=crashes-slowly"')
        ->and(findingDetails(projectContainers()->findingsFor(projectContainers()->withEvents($containers, dockerEvents([], readAt: 400)))))->toBe([
            'crashes-slowly restarted several times and runs now: a slow restart loop is not checked. Docker no longer holds the events of the last 10 minutes, where a loop shows.',
            'just-restarted restarted several times and runs now: a slow restart loop is not checked. Docker no longer holds the events of the last 10 minutes, where a loop shows.',
            'recycles restarted several times and runs now: a slow restart loop is not checked. Docker no longer holds the events of the last 10 minutes, where a loop shows.',
        ]);
});

test('an exit on an error is a crash only when the events docker still holds would show the stop', function (): void {
    $exited = static fn (string $service, int $finishedAt): ProjectContainer => projectContainer($service, ['state' => 'exited', 'exitCode' => 1, 'finishedAt' => 1_800_000_000.0 + $finishedAt]);
    $containers = [projectContainer('up'), $exited('stopped', 200), $exited('crashed', 300), $exited('older', 50)];
    $events = dockerEvents([[100, 'id-up exec_die: curl localhost 0'], [200, 'id-stopped stop '], [200, 'id-stopped die 1'], [300, 'id-crashed die 1']], readAt: 400);
    $findings = projectContainers()->findingsFor(projectContainers()->withEvents($containers, $events));

    expect(findingDetails($findings))->toBe([
        'crashed exited with code 1.',
        'exited on an error: older (code 1). Docker no longer remembers whether it was a crash or a stop you asked for.',
    ])->and($findings[1]->severity)->toBe(FindingSeverity::Unknown)
        ->and(findingDetails(projectContainers()->findingsFor(projectContainers()->withEvents($containers, dockerEvents([], readAt: 400)))))->toBe([
            'exited on an error: stopped (code 1), crashed (code 1), older (code 1). Docker no longer remembers whether it was a crash or a stop you asked for.',
        ]);
});

test('a service left behind by a dependency that was not ready is reported while the others run', function (): void {
    $worker = projectContainer('worker', ['state' => 'created']);

    expect(findingDetails(projectContainers()->findingsFor([projectContainer('db'), $worker])))->toBe(['worker was created but never started, often because a service it depends on was not ready in time.'])
        ->and(findingDetails(projectContainers()->findingsFor([$worker])))->toBe(['0 running, 1 stopped.']);
});

test('a service that crashed, ran out of memory or could not start is to watch, and one stopped on request is not', function (): void {
    $exited = static fn (string $service, int $exitCode, array $overrides = []): ProjectContainer => projectContainer($service, ['state' => 'exited', 'exitCode' => $exitCode, ...$overrides]);
    $containers = [
        projectContainer('up'),
        $exited('8080', 1),
        $exited('lost', 255),
        $exited('lost-too', 255),
        $exited('greedy', 137, ['outOfMemory' => true]),
        $exited('slow-to-stop', 137),
        $exited('stopped', 143),
        $exited('stopped-with-an-error', 1, ['stopRequested' => true]),
        projectContainer('mistyped', ['state' => 'created', 'exitCode' => 127, 'startError' => 'exec: "phpp": executable file not found in $PATH']),
    ];
    $findings = projectContainers()->findingsFor($containers);

    expect(findingDetails($findings))->toBe([
        'mistyped could not start: exec: "phpp": executable file not found in $PATH',
        'greedy was killed for lack of memory.',
        '8080 exited with code 1.',
        'exited with code 255: lost, lost-too. Docker gives this code to the containers that ran when it was killed, and PHP to a fatal error.',
    ])->and(array_all($findings, static fn (Finding $finding): bool => $finding->severity === FindingSeverity::Warning))->toBeTrue();
});

test('a stack that is stopped is left alone, unless a service exited on an error that no stop request explains', function (): void {
    $containers = [
        projectContainer('mailer', ['state' => 'exited', 'exitCode' => 2]),
        projectContainer('php', ['state' => 'exited', 'exitCode' => 255]),
        projectContainer('nginx', ['state' => 'exited']),
    ];
    $stoppedAfterARestart = projectContainers()->withEvents($containers, dockerEvents([[1, 'id-mailer stop'], [2, 'id-mailer start'], [3, 'id-mailer stop'], [4, 'id-php start'], [5, 'id-php stop']], readAt: 10));
    $crashedAfterARestart = projectContainers()->withEvents($containers, dockerEvents([[1, 'id-mailer stop'], [2, 'id-mailer start'], [3, 'id-php stop']], readAt: 10));

    expect(findingDetails(projectContainers()->findingsFor($stoppedAfterARestart)))->toBe(['0 running, 3 stopped.'])
        ->and(findingDetails(projectContainers()->findingsFor($crashedAfterARestart))[0])->toStartWith('nothing runs, and these exited on an error: mailer (code 2). ')
        ->and(findingDetails(projectContainers()->findingsFor($containers))[0])->toStartWith('nothing runs, and these exited on an error: mailer (code 2), php (code 255). ')
        ->and(projectContainers()->findingsFor($containers)[0]->severity)->toBe(FindingSeverity::Unknown)
        ->and(findingDetails(projectContainers()->findingsFor([])))->toBe(['none created yet.']);
});

test('an unhealthy service is reported once: here when the ingress does not route it, with the ingress routes otherwise', function (): void {
    $findings = projectContainers()->findingsFor([
        projectContainer('worker', ['unhealthy' => true]),
        projectContainer('php', ['unhealthy' => true, 'routed' => true]),
    ]);

    expect(findingDetails($findings))->toBe(['worker fails its healthcheck.'])
        ->and($findings[0]->severity)->toBe(FindingSeverity::Warning);
});
