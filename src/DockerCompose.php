<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Terminal;

use function Castor\capture;
use function Castor\context;
use function Castor\exit_code;
use function Castor\io;
use function Castor\run;

final readonly class DockerCompose
{
    private const string FrankenPhpWorkersRestartUrl = 'http://localhost:2019/frankenphp/workers/restart';

    private const int FrankenPhpWorkersRestartTimeout = 60;

    public Project $project;

    private Checkout $checkout;

    public function __construct(?Project $project = null, ?Checkout $checkout = null)
    {
        $this->project = $project ?? CurrentProject::get();
        $this->checkout = $checkout ?? CurrentCheckout::get();
    }

    /**
     * @param  array<string, string>  $environment
     * @param  list<string>  $forceRecreate
     */
    public function startContainers(?string $service = null, array $environment = [], array $forceRecreate = []): void
    {
        $this->project->warnBeforeBuild();
        new HostPlatformBaseImages($this)->warnBeforeImplicitBuild();

        SecretEnvironment::runWithoutCastorPrintingIt($this->buildStartContainersCommand($service, $forceRecreate), $environment, InteractiveContext::whenSupported());

        $this->reloadNginxUpstreams($service);
    }

    /**
     * @param  list<string>  $forceRecreate
     * @return list<string>
     */
    public function buildStartContainersCommand(?string $service, array $forceRecreate = []): array
    {
        if ($forceRecreate !== []) {
            return $this->buildComposeCommand(['up', '-d', '--force-recreate', ...$forceRecreate]);
        }

        return $this->buildComposeCommand(array_filter(['up', '-d', $service]));
    }

    public function stopContainers(?string $service = null): void
    {
        run($this->buildComposeCommand(array_filter(['stop', $service])));
    }

    public function restartContainers(?string $service = null): void
    {
        run($this->buildComposeCommand(array_filter(['restart', $service])));

        $this->reloadNginxUpstreams($service);
    }

    /**
     * @return list<string>
     */
    public function buildNginxReloadCommand(string $nginxService): array
    {
        return $this->buildComposeCommand(['exec', '-T', $nginxService, 'nginx', '-s', 'reload']);
    }

    public function reloadNginxUpstreams(?string $service = null): void
    {
        foreach ($this->project->nginxServicesFor($service) as $nginxService) {
            run($this->buildNginxReloadCommand($nginxService), context()->withAllowFailure()->withQuiet());
        }
    }

    public function reloadLongRunningProcesses(): void
    {
        $runningServices = array_values(array_filter(
            $this->longRunningServices(),
            fn (string $service): bool => $this->listsService($service, $this->outputOrReloadWarning($this->buildRunningServicesCommand($service))),
        ));

        foreach ($this->buildLongRunningReloadCommands($runningServices) as $command) {
            $this->outputOrReloadWarning($command);
        }
    }

    /**
     * @param  list<string>  $runningServices
     * @return list<list<string>>
     */
    public function buildLongRunningReloadCommands(array $runningServices): array
    {
        $running = array_intersect($this->longRunningServices(), $runningServices);
        $consumers = array_values(array_intersect($running, $this->project->consumerServices));
        $commands = in_array($this->project->phpService, $running, true) ? [$this->buildFrankenPhpWorkersRestartCommand()] : [];

        if ($consumers !== []) {
            $commands[] = $this->buildComposeCommand(['restart', ...$consumers]);
        }

        return $commands;
    }

    /**
     * @return list<string>
     */
    public function buildFrankenPhpWorkersRestartCommand(): array
    {
        return $this->buildComposeCommand([
            'exec',
            '-T',
            $this->project->phpService,
            'curl',
            '--silent',
            '--show-error',
            '--fail',
            '--max-time',
            (string) self::FrankenPhpWorkersRestartTimeout,
            '--request',
            'POST',
            self::FrankenPhpWorkersRestartUrl,
        ]);
    }

    /**
     * @param  list<string>  $command
     */
    public function longRunningReloadFailureMessage(array $command, string $output): string
    {
        return implode(PHP_EOL, [
            sprintf('"%s" failed: the running processes may still hold the previous code and container.', implode(' ', $command)),
            $output === '' ? '(the command printed nothing)' : $output,
        ]);
    }

    public function pullImages(): void
    {
        $this->project->warnBeforeBuild();

        run($this->buildPullImagesCommand());
    }

    public function rebuildContainers(bool $noCache = false): void
    {
        $this->project->warnBeforeBuild();

        $composeConfig = capture($this->buildConfigCommand());
        $servicesToPull = $this->servicesWhoseImageIsNotBuilt($composeConfig);

        if ($servicesToPull !== []) {
            run($this->buildPullServicesCommand($servicesToPull));
        }

        foreach (new HostPlatformBaseImages($this)->rebuildCommands($composeConfig, $noCache) as $command) {
            run($command);
        }
    }

    /**
     * @return array<string, string>
     */
    public function builtImagesByService(string $composeConfigJson): array
    {
        ['name' => $projectName, 'services' => $services] = $this->readComposeConfig($composeConfigJson);

        $images = [];

        foreach ($services as $name => $service) {
            if (! is_string($name) || ! is_array($service) || ! isset($service['build'])) {
                continue;
            }

            if (is_string($service['image'] ?? null)) {
                $images[$name] = $service['image'];
            } elseif ($projectName !== null) {
                $images[$name] = $projectName.'-'.$name;
            }
        }

        return $images;
    }

    /**
     * @return list<string>
     */
    public function servicesWhoseImageIsNotBuilt(string $composeConfigJson): array
    {
        $services = $this->readComposeConfig($composeConfigJson)['services'];

        $builtImages = [];

        foreach ($services as $service) {
            if (is_array($service) && isset($service['build']) && is_string($service['image'] ?? null)) {
                $builtImages[] = $this->imageWithDefaultTag($service['image']);
            }
        }

        $servicesToPull = [];

        foreach ($services as $name => $service) {
            if (! is_string($name) || ! is_array($service) || isset($service['build']) || ! is_string($service['image'] ?? null)) {
                continue;
            }

            if (! in_array($this->imageWithDefaultTag($service['image']), $builtImages, true)) {
                $servicesToPull[] = $name;
            }
        }

        return $servicesToPull;
    }

    /**
     * @return array{name: ?string, services: array<mixed>}
     */
    private function readComposeConfig(string $composeConfigJson): array
    {
        $decoded = json_decode($composeConfigJson, true);

        return [
            'name' => is_array($decoded) && is_string($decoded['name'] ?? null) ? $decoded['name'] : null,
            'services' => is_array($decoded) && is_array($decoded['services'] ?? null) ? $decoded['services'] : [],
        ];
    }

    private function imageWithDefaultTag(string $image): string
    {
        $lastPathSegment = substr($image, (int) strrpos($image, '/'));

        return str_contains($lastPathSegment, ':') || str_contains($image, '@') ? $image : $image.':latest';
    }

    public function startProfiledService(string $profile, string $service): void
    {
        new HostPlatformBaseImages($this)->warnBeforeImplicitBuild($profile);

        run($this->buildProfiledComposeCommand($profile, ['up', '-d', $service]));
    }

    /**
     * @param  list<string>  $command
     */
    public function runProfiledOneOffCommand(string $profile, string $service, array $command, ?string $user = null): void
    {
        new HostPlatformBaseImages($this)->warnBeforeImplicitBuild($profile);

        run($this->buildProfiledRunCommand($profile, $service, $command, $user));
    }

    /**
     * @return list<string>
     */
    public static function completeServiceNames(): array
    {
        return (new self)->serviceNames();
    }

    /**
     * @return list<string>
     */
    public function serviceNames(): array
    {
        return $this->parseServiceNames(capture($this->buildServiceNamesCommand(), context: context()->withQuiet(), onFailure: ''));
    }

    /**
     * @return list<string>
     */
    public function buildServiceNamesCommand(): array
    {
        return $this->buildProfiledComposeCommand('*', ['config', '--services']);
    }

    /**
     * @return list<string>
     */
    public function parseServiceNames(string $output): array
    {
        $names = array_values(array_filter(array_map(trim(...), explode("\n", $output))));
        sort($names);

        return $names;
    }

    public function showContainerStatus(): void
    {
        run($this->buildComposeCommand(['ps']));
    }

    public function streamLogs(?string $service = null, int $tail = 100, bool $follow = false): void
    {
        $arguments = ['logs', sprintf('--tail=%d', $tail)];

        if ($follow) {
            $arguments[] = '--follow';
        }

        if ($service !== null) {
            $arguments[] = $service;
        }

        run($this->buildComposeCommand($arguments), InteractiveContext::whenSupported());
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function runCommandInService(string $service, array $command, bool $tty = false, array $environment = [], bool $passTerminalSize = false): void
    {
        $this->ensureDockerDaemonIsRunning();
        $this->ensureServiceIsRunning($service);

        if ($tty && context()->supportsInteraction()) {
            run($this->buildExecCommand($service, $command, true, $environment), InteractiveContext::whenSupported());

            return;
        }

        run($this->buildExecCommand($service, $command, false, $environment + $this->hostTerminalSizeEnvironment($passTerminalSize)));
    }

    /**
     * @param  array<string, string>  $environment
     */
    public function openShellInService(string $service, array $environment = []): void
    {
        $context = InteractiveContext::required();

        $this->ensureDockerDaemonIsRunning();
        $this->ensureServiceIsRunning($service);

        run($this->buildExecCommand($service, [$this->project->containerShell], true, $environment), $context);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function captureCommandInService(string $service, array $command, array $environment = []): string
    {
        $this->ensureDockerDaemonIsRunning();
        $this->ensureServiceIsRunning($service);

        $process = run(
            $this->buildExecCommand($service, $command, environment: $environment),
            context()->withAllowFailure()->withQuiet(),
        );

        $output = trim((string) $process->getOutput());

        if (($process->getExitCode() ?? 1) !== 0) {
            throw new RuntimeException($this->capturedCommandFailureMessage($service, $command, $process->getExitCode() ?? 1, trim($output."\n".$process->getErrorOutput())));
        }

        $errorOutput = trim($process->getErrorOutput());

        if ($errorOutput !== '') {
            io()->writeln(OutputFormatter::escape($errorOutput));
        }

        return $output;
    }

    /**
     * @param  list<string>  $command
     */
    public function capturedCommandFailureMessage(string $service, array $command, int $exitCode, string $output): string
    {
        return implode(PHP_EOL, [
            sprintf('"%s" failed in %s with exit code %d.', implode(' ', $command), $service, $exitCode),
            $output === '' ? '(the command printed nothing)' : $output,
        ]);
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function runOneOffCommandInService(string $service, array $command, array $environment = [], bool $passTerminalSize = false): void
    {
        $this->prepareOneOffCommand();
        run($this->buildRunCommand($service, $command, $environment + $this->hostTerminalSizeEnvironment($passTerminalSize)));
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    public function exitCodeOfOneOffCommandInService(string $service, array $command, array $environment = [], bool $passTerminalSize = false): int
    {
        $this->prepareOneOffCommand();

        return exit_code($this->buildRunCommand($service, $command, $environment + $this->hostTerminalSizeEnvironment($passTerminalSize)));
    }

    /**
     * @param  array{int, int}|null  $terminalSize
     * @return array<string, string>
     */
    public function terminalSizeEnvironment(?array $terminalSize): array
    {
        return $terminalSize === null || min($terminalSize) < 1 ? [] : ['COLUMNS' => (string) $terminalSize[0], 'LINES' => (string) $terminalSize[1]];
    }

    /**
     * @return array<string, string>
     */
    private function hostTerminalSizeEnvironment(bool $passTerminalSize): array
    {
        return $passTerminalSize ? $this->terminalSizeEnvironment($this->hostTerminalSize()) : [];
    }

    /**
     * @return array{int, int}|null
     */
    private function hostTerminalSize(): ?array
    {
        if (! defined('STDOUT') || ! stream_isatty(STDOUT)) {
            return null;
        }

        $terminal = new Terminal;

        return [$terminal->getWidth(), $terminal->getHeight()];
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public function buildComposeCommand(array $arguments): array
    {
        return [...$this->buildComposeBase(), ...$arguments];
    }

    /**
     * @return list<string>
     */
    private function buildComposeBase(): array
    {
        return ['docker', 'compose', ...$this->checkout->composeOptions()];
    }

    /**
     * @return list<string>
     */
    private function buildContainerOptions(string $service): array
    {
        return $this->project->mountsProjectAsWorkingDirectory($service) ? $this->checkout->containerOptions($this->project->containerRoot) : [];
    }

    /**
     * @return list<string>
     */
    public function buildPullImagesCommand(): array
    {
        return $this->buildComposeCommand(['pull']);
    }

    /**
     * @param  list<string>  $services
     * @return list<string>
     */
    public function buildPullServicesCommand(array $services): array
    {
        return $this->buildComposeCommand(['pull', ...$services]);
    }

    /**
     * @return list<string>
     */
    public function buildConfigCommand(): array
    {
        return $this->buildComposeCommand(['config', '--format', 'json']);
    }

    /**
     * @return list<string>
     */
    public function buildDockerInfoCommand(): array
    {
        return ['docker', 'info', '--format', '{{.ServerVersion}}'];
    }

    /**
     * @return list<string>
     */
    public function buildRunningServicesCommand(string $service): array
    {
        return $this->buildComposeCommand(['ps', '--services', '--status', 'running', $service]);
    }

    /**
     * @return list<string>
     */
    public function buildStartServiceCommand(string $service): array
    {
        return $this->buildComposeCommand(['up', '-d', $service]);
    }

    public function dockerUnavailableMessage(): string
    {
        return implode(PHP_EOL, [
            'Docker does not seem to be running or reachable.',
            'Start the Docker engine (Docker Desktop, OrbStack, Colima, or the docker service on Linux), then run the command again.',
        ]);
    }

    public function serviceStartFailedMessage(string $service): string
    {
        return sprintf(
            'Docker is reachable, but the service "%s" could not be started. Run "%s", then run the command again.',
            $service,
            $this->project->task(TaskKey::Start),
        );
    }

    public function serviceStillStoppedMessage(string $service): string
    {
        return sprintf(
            'The Docker service "%s" is still stopped after the automatic start. Check it with "%s".',
            $service,
            $this->project->task(TaskKey::Status),
        );
    }

    /**
     * @param  list<string>  $services
     * @return list<string>
     */
    public function buildRebuildImagesCommand(bool $noCache = false, bool $pull = true, array $services = []): array
    {
        return $this->buildComposeCommand([
            'build',
            ...($pull ? ['--pull'] : []),
            ...($noCache ? ['--no-cache'] : []),
            ...$services,
        ]);
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public function buildProfiledComposeCommand(string $profile, array $arguments): array
    {
        return [...$this->buildComposeBase(), '--profile', $profile, ...$arguments];
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    public function buildProfiledRunCommand(string $profile, string $service, array $command, ?string $user = null): array
    {
        return [
            ...$this->buildComposeBase(),
            '--profile',
            $profile,
            'run',
            '-T',
            ...($user === null ? [] : [sprintf('--user=%s', $user)]),
            '--rm',
            ...$this->buildContainerOptions($service),
            $service,
            ...$command,
        ];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    public function buildExecCommand(string $service, array $command, bool $tty = false, array $environment = []): array
    {
        return [
            ...$this->buildComposeBase(),
            'exec',
            ...($tty ? [] : ['-T']),
            ...$this->buildContainerOptions($service),
            ...$this->buildEnvironmentOptions($environment),
            $service,
            ...$command,
        ];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    public function buildRunCommand(string $service, array $command, array $environment = []): array
    {
        return [
            ...$this->buildComposeBase(),
            'run',
            '-T',
            '--rm',
            ...$this->buildContainerOptions($service),
            ...$this->buildEnvironmentOptions($environment),
            $service,
            ...$command,
        ];
    }

    /**
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    private function buildEnvironmentOptions(array $environment): array
    {
        $options = [];

        foreach ($environment as $name => $value) {
            $options[] = '-e';
            $options[] = sprintf('%s=%s', $name, $value);
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private function longRunningServices(): array
    {
        if ($this->checkout->isWorktree()) {
            return [];
        }

        return [
            ...($this->project->frankenPhpWorkerMode ? [$this->project->phpService] : []),
            ...$this->project->consumerServices,
        ];
    }

    private function prepareOneOffCommand(): void
    {
        $this->ensureDockerDaemonIsRunning();
        $this->project->warnBeforeBuild();
        new HostPlatformBaseImages($this)->warnBeforeImplicitBuild();
    }

    private function ensureDockerDaemonIsRunning(): void
    {
        if ($this->commandExitCode($this->buildDockerInfoCommand()) === 0) {
            return;
        }

        throw new RuntimeException($this->dockerUnavailableMessage());
    }

    private function ensureServiceIsRunning(string $service): void
    {
        if ($this->isServiceRunning($service)) {
            return;
        }

        new HostPlatformBaseImages($this)->warnBeforeImplicitBuild();

        $exitCode = $this->commandExitCode($this->buildStartServiceCommand($service));

        if ($exitCode !== 0) {
            throw new RuntimeException($this->serviceStartFailedMessage($service));
        }

        if (! $this->isServiceRunning($service)) {
            throw new RuntimeException($this->serviceStillStoppedMessage($service));
        }
    }

    /**
     * @phpstan-impure
     */
    private function isServiceRunning(string $service): bool
    {
        return $this->listsService($service, capture($this->buildRunningServicesCommand($service), onFailure: ''));
    }

    private function listsService(string $service, string $output): bool
    {
        return in_array($service, explode(PHP_EOL, $output), true);
    }

    /**
     * @param  list<string>  $command
     */
    private function outputOrReloadWarning(array $command): string
    {
        $process = run($command, context()->withAllowFailure()->withQuiet());

        if ($process->isSuccessful()) {
            return trim($process->getOutput());
        }

        io()->warning($this->longRunningReloadFailureMessage($command, trim($process->getOutput()."\n".$process->getErrorOutput())));

        return '';
    }

    /**
     * @param  list<string>  $command
     */
    private function commandExitCode(array $command): int
    {
        return exit_code($command, context()->withQuiet());
    }
}
