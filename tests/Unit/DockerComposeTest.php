<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\CurrentProject;
use Ogmdev\CastorDevtools\DockerCompose;

function compose(): DockerCompose
{
    return new DockerCompose(sampleProject(), Checkout::main('/home/dev/acme'));
}

test('a missing project configuration is reported with the call that fixes it', function (): void {
    expect(fn (): DockerCompose => new DockerCompose)->toThrow(LogicException::class, 'CurrentProject::use()');
});

test('the classes read the project registered in castor.php by default', function (): void {
    CurrentProject::use(sampleProject(['phpService' => 'php-registered']));

    expect((new DockerCompose(checkout: Checkout::main('/srv')))->project->phpService)->toBe('php-registered');
});

test('start, stop and restart target one service or the whole stack', function (): void {
    expect(compose()->buildStartContainersCommand(null))->toBe(['docker', 'compose', 'up', '-d'])
        ->and(compose()->buildStartContainersCommand('php-app'))->toBe(['docker', 'compose', 'up', '-d', 'php-app'])
        ->and(compose()->buildStartContainersCommand(null, ['nginx']))->toBe(['docker', 'compose', 'up', '-d', '--force-recreate', 'nginx']);
});

test('the service names offered to the shell are sorted and free of blank lines', function (): void {
    expect(compose()->buildServiceNamesCommand())->toBe(['docker', 'compose', '--profile', '*', 'config', '--services'])
        ->and(compose()->parseServiceNames("worker\nphp\n\n"))->toBe(['php', 'worker'])
        ->and(compose()->parseServiceNames(''))->toBe([]);
});

test('rebuild pulls base images and optionally skips the cache', function (): void {
    expect(compose()->buildRebuildImagesCommand())->toBe(['docker', 'compose', 'build', '--pull'])
        ->and(compose()->buildRebuildImagesCommand(noCache: true))->toBe(['docker', 'compose', 'build', '--pull', '--no-cache'])
        ->and(compose()->buildPullImagesCommand())->toBe(['docker', 'compose', 'pull']);
});

test('rebuild pulls only the images that no service builds, even when another service reuses a built one', function (): void {
    $config = json_encode(['services' => [
        'php' => ['image' => 'app-php-dev', 'build' => ['context' => '.']],
        'worker' => ['image' => 'app-php-dev:latest'],
        'scheduler' => ['image' => 'localhost:5000/app-php-dev'],
        'database' => ['image' => 'postgres:16-alpine'],
        'assets' => ['build' => ['context' => 'assets']],
    ]], JSON_THROW_ON_ERROR);

    expect(compose()->servicesWhoseImageIsNotBuilt($config))->toBe(['scheduler', 'database'])
        ->and(compose()->buildConfigCommand())->toBe(['docker', 'compose', 'config', '--format', 'json'])
        ->and(compose()->buildPullServicesCommand(['database']))->toBe(['docker', 'compose', 'pull', 'database']);
});

test('exec keeps the tty for shells and passes environment variables', function (): void {
    expect(compose()->buildExecCommand('php-app', ['zsh'], tty: true))->toBe(['docker', 'compose', 'exec', 'php-app', 'zsh'])
        ->and(compose()->buildExecCommand('php-app', ['php', '-v'], environment: ['XDEBUG_MODE' => 'off']))
        ->toBe(['docker', 'compose', 'exec', '-T', '-e', 'XDEBUG_MODE=off', 'php-app', 'php', '-v']);
});

test('the terminal size reaches the commands run without a tty, and nothing does without a terminal', function (): void {
    expect(compose()->terminalSizeEnvironment([200, 50]))->toBe(['COLUMNS' => '200', 'LINES' => '50'])
        ->and(compose()->terminalSizeEnvironment(null))->toBe([])
        ->and(compose()->terminalSizeEnvironment([0, 0]))->toBe([]);
});

test('nginx reloads follow a restart of its php service or of the whole stack only', function (): void {
    expect(compose()->project->nginxServicesFor('php-app'))->toBe(['nginx'])
        ->and(compose()->project->nginxServicesFor('php-api'))->toBe(['nginx-api'])
        ->and(compose()->project->nginxServicesFor(null))->toBe(['nginx', 'nginx-api'])
        ->and(compose()->project->nginxServicesFor('nginx'))->toBe([])
        ->and(compose()->buildNginxReloadCommand('nginx'))->toBe(['docker', 'compose', 'exec', '-T', 'nginx', 'nginx', '-s', 'reload']);
});

test('a reload restarts the frankenphp workers and the consumers that run, and leaves the stopped ones stopped', function (): void {
    $docker = new DockerCompose(sampleProject(['frankenPhpWorkerMode' => true, 'consumerServices' => ['php-async', 'php-scheduler', 'php-events']]), Checkout::main('/home/dev/acme'));
    $workersRestart = [
        'docker', 'compose', 'exec', '-T', 'php-app',
        'curl', '--silent', '--show-error', '--fail', '--max-time', '60', '--request', 'POST', 'http://localhost:2019/frankenphp/workers/restart',
    ];

    expect($docker->buildLongRunningReloadCommands(['php-app', 'php-async', 'php-scheduler', 'nginx']))->toBe([
        $workersRestart,
        ['docker', 'compose', 'restart', 'php-async', 'php-scheduler'],
    ])
        ->and($docker->buildLongRunningReloadCommands(['php-app']))->toBe([$workersRestart])
        ->and($docker->buildLongRunningReloadCommands([]))->toBe([]);
});

test('a project that declares neither worker mode nor consumers reloads nothing', function (): void {
    expect(compose()->buildLongRunningReloadCommands(['php-app', 'nginx']))->toBe([]);
});

test('a reload from a worktree spares the processes that serve the main checkout', function (): void {
    $worktree = Checkout::fromGitPaths('/home/dev/acme/.git', '/home/dev/acme/.git/worktrees/feature', '/home/dev/acme/.claude/worktrees/feature');
    $docker = new DockerCompose(sampleProject(['frankenPhpWorkerMode' => true, 'consumerServices' => ['php-async']]), $worktree);

    expect($docker->buildLongRunningReloadCommands(['php-app', 'php-async']))->toBe([]);
});

test('only the configured service prefixes receive the worktree directory', function (): void {
    expect(compose()->project->mountsProjectAsWorkingDirectory('php-app'))->toBeTrue()
        ->and(compose()->project->mountsProjectAsWorkingDirectory('test-php-app'))->toBeTrue()
        ->and(compose()->project->mountsProjectAsWorkingDirectory('nginx'))->toBeFalse();
});

test('profiled commands enable the profile and can run as another user', function (): void {
    expect(compose()->buildProfiledComposeCommand('quality', ['up', '-d', 'lint']))->toBe(['docker', 'compose', '--profile', 'quality', 'up', '-d', 'lint'])
        ->and(compose()->buildProfiledRunCommand('quality', 'lint', ['pint'], '1000'))
        ->toBe(['docker', 'compose', '--profile', 'quality', 'run', '-T', '--user=1000', '--rm', 'lint', 'pint']);
});

test('a captured failure names the command, the service and the output', function (): void {
    expect(compose()->capturedCommandFailureMessage('php-app', ['php', 'artisan', 'about'], 2, ''))
        ->toBe('"php artisan about" failed in php-app with exit code 2.'.PHP_EOL.'(the command printed nothing)');
});

test('the project hook runs before anything is built or pulled', function (): void {
    $calls = 0;
    $project = sampleProject(['beforeBuild' => function () use (&$calls): void {
        $calls++;
    }]);

    $project->warnBeforeBuild();
    sampleProject()->warnBeforeBuild();

    expect($calls)->toBe(1);
});
