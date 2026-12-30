<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use RuntimeException;

use function Castor\context;
use function Castor\exit_code;
use function Castor\fs;
use function Castor\io;
use function Castor\run;

/**
 * @phpstan-type RunningIngress array{version: string, dataDirectory: string, listenIp: string, localNetwork: bool}
 */
final readonly class Ingress
{
    public const string Network = 'local-ingress';

    public const string ProjectName = 'local-ingress';

    public const string Service = 'traefik';

    public const string EnableLabel = 'local-ingress.enable';

    public const string VersionLabel = 'local-ingress.version';

    public const string DataDirectoryLabel = 'local-ingress.data-dir';

    public const string ListenIpLabel = 'local-ingress.listen-ip';

    public const string LocalNetworkLabel = 'local-ingress.local-network';

    public const string Version = '0.5.0';

    public const string DefaultImage = 'traefik:v3.8';

    public const int HttpPort = 8000;

    public const int HttpsPort = 8443;

    public const int LanHttpsPort = 8444;

    public const string LanEntryPoint = 'lan';

    public const int DynamicFileBlockLevels = 6;

    public const string DashboardUrl = 'http://ingress.localhost:8000/dashboard/';

    public const string Loopback = '127.0.0.1';

    public const string EveryInterface = '0.0.0.0';

    private const string CertificatesDirectoryInContainer = '/etc/traefik/certs';

    private string $traefikImage;

    private string $dataDirectory;

    private string $listenIp;

    public function __construct(?string $traefikImage = null, ?string $dataDirectory = null, ?string $listenIp = null, private bool $localNetwork = false)
    {
        $this->traefikImage = $traefikImage ?? self::environmentValue('LOCAL_INGRESS_TRAEFIK_IMAGE') ?? self::DefaultImage;
        $this->dataDirectory = rtrim($dataDirectory ?? self::defaultDataDirectory(), '/');
        $this->listenIp = $listenIp ?? self::environmentValue('LOCAL_INGRESS_LISTEN_IP') ?? self::Loopback;
    }

    public static function defaultDataDirectory(): string
    {
        $configured = self::environmentValue('LOCAL_INGRESS_DATA_DIR');

        if ($configured !== null) {
            return rtrim($configured, '/');
        }

        $dataHome = self::environmentValue('XDG_DATA_HOME');

        if ($dataHome !== null && str_starts_with($dataHome, '/')) {
            return rtrim($dataHome, '/').'/local-ingress';
        }

        $home = self::environmentValue('HOME') ?? throw new RuntimeException('The HOME environment variable is required to locate the local ingress data directory.');

        return rtrim($home, '/').'/.local/share/local-ingress';
    }

    public function dataDirectory(): string
    {
        return $this->dataDirectory;
    }

    public function traefikImage(): string
    {
        return $this->traefikImage;
    }

    /**
     * The address the ingress publishes the ports of every project on: the loopback, unless the workstation sets another.
     */
    public function listenIp(): string
    {
        return $this->listenIp;
    }

    public function runningListenIp(): ?string
    {
        return $this->runningIngress()['listenIp'] ?? null;
    }

    /**
     * The same ingress, publishing on every interface the one port whose entrypoint only serves the routes written for the local network.
     */
    public function openToLocalNetwork(): self
    {
        return new self($this->traefikImage, $this->dataDirectory, $this->listenIp, true);
    }

    public function runsOpenToLocalNetwork(): bool
    {
        return $this->runningIngress()['localNetwork'] ?? false;
    }

    public function certificatesDirectory(): string
    {
        return $this->dataDirectory.'/certs';
    }

    public function dynamicDirectory(): string
    {
        return $this->dataDirectory.'/dynamic';
    }

    /**
     * @return list<string>
     */
    public function dataDirectories(): array
    {
        return [$this->certificatesDirectory(), $this->dynamicDirectory()];
    }

    public function certificatePathInContainer(string $certificateFile): string
    {
        return self::CertificatesDirectoryInContainer.'/'.basename($certificateFile);
    }

    public function composeFile(): string
    {
        return dirname(__DIR__).'/ingress/compose.yaml';
    }

    public function localNetworkComposeFile(): string
    {
        return dirname(__DIR__).'/ingress/compose.lan.yaml';
    }

    public function ensureRunning(): void
    {
        $this->ensureDataDirectories();

        $running = $this->runningIngress();

        if ($running !== null && $this->isUpToDate($running['version'])) {
            foreach ($this->runningIngressWarnings($running['version'], $running['dataDirectory'], $running['listenIp']) as $warning) {
                io()->warning($warning);
            }

            return;
        }

        $this->ensureNetwork();

        if ($running !== null) {
            if (! $this->hasImage() && ! $this->pullsImage()) {
                io()->warning($this->imageUnavailableMessage($running['version']));

                return;
            }

            io()->note($this->upgradeMessage($running['version']));
            $replacement = $this->replacementFor($running);
            $replacement->up($replacement->buildRestartCommand());

            return;
        }

        $this->ensurePortsAreFree();
        $this->up($this->buildUpCommand());
    }

    /**
     * The ingress that replaces a running one: this one, still open to the local network when the running one is.
     *
     * @param  RunningIngress  $running
     */
    public function replacementFor(array $running): self
    {
        return $running['localNetwork'] ? $this->openToLocalNetwork() : $this;
    }

    public function restart(): void
    {
        $this->ensureDataDirectories();
        $this->ensureNetwork();
        // The running ingress is not a holder of its own ports: the check also covers a recreate that publishes one more.
        $this->ensurePortsAreFree();
        $this->up($this->buildRestartCommand());
    }

    public function isUpToDate(string $runningVersion): bool
    {
        return $runningVersion !== '' && version_compare($runningVersion, self::Version, '>=');
    }

    public function upgradeMessage(string $runningVersion): string
    {
        return sprintf(
            'The local ingress runs %s, older than the %s this project ships: recreating it. The other projects keep their routes, they only need a recent castor-devtools to keep it from being recreated again.',
            self::describeVersion($runningVersion),
            self::Version,
        );
    }

    public function imageUnavailableMessage(string $runningVersion): string
    {
        return sprintf(
            'The local ingress runs %s, older than the %s this project ships, and the image %s is not on this workstation and could not be pulled: the running ingress is kept as is. The next start tries again; "docker pull %s" shows why the pull fails.',
            self::describeVersion($runningVersion),
            self::Version,
            $this->traefikImage,
            $this->traefikImage,
        );
    }

    public function isRunning(): bool
    {
        return $this->runningIngress() !== null;
    }

    /**
     * @return list<string>
     */
    public function runningIngressWarnings(string $version, string $dataDirectory, string $listenIp = self::Loopback): array
    {
        $warnings = [];

        if ($listenIp !== '' && $listenIp !== self::Loopback && $listenIp !== $this->listenIp) {
            $warnings[] = sprintf(
                'The local ingress listens on %s rather than %s, as a release that opened every vhost to the local network left it, or as LOCAL_INGRESS_LISTEN_IP asks elsewhere: every device reaching that address reaches the vhosts of every project. LocalNetwork::stop() brings it back.',
                $listenIp,
                $this->listenIp,
            );
        }

        if ($version !== '' && version_compare($version, self::Version, '>')) {
            $warnings[] = sprintf(
                'The local ingress runs version %s, newer than the %s this project ships: it is kept as is. Update ogmdev/castor-devtools in this project.',
                $version,
                self::Version,
            );
        }

        if (rtrim($dataDirectory, '/') !== $this->dataDirectory) {
            $warnings[] = sprintf(
                'The local ingress reads its certificates from %s, while this project writes them to %s: set LOCAL_INGRESS_DATA_DIR to the same directory everywhere.',
                $dataDirectory === '' ? 'an unknown directory' : $dataDirectory,
                $this->dataDirectory,
            );
        }

        return $warnings;
    }

    /**
     * @return RunningIngress|null
     */
    public function parseRunningIngress(string $output): ?array
    {
        $line = trim(strtok($output, "\n") ?: '');

        if ($line === '') {
            return null;
        }

        [$version, $dataDirectory, $listenIp, $localNetwork] = array_pad(explode("\t", $line, 4), 4, '');

        return ['version' => trim($version), 'dataDirectory' => trim($dataDirectory), 'listenIp' => trim($listenIp), 'localNetwork' => trim($localNetwork) === 'true'];
    }

    /**
     * @return list<array{name: string, project: string, service: string}>
     */
    public function parsePortHolders(string $output): array
    {
        $holders = [];

        foreach (explode("\n", trim($output)) as $line) {
            if (trim($line) === '') {
                continue;
            }

            [$name, $project, $service] = array_pad(explode("\t", trim($line), 3), 3, '');

            if ($project !== self::ProjectName) {
                $holders[] = ['name' => $name, 'project' => $project, 'service' => $service];
            }
        }

        return $holders;
    }

    /**
     * @param  array<int, list<array{name: string, project: string, service: string}>>  $holdersByPort
     */
    public function portConflictMessage(array $holdersByPort): ?string
    {
        $lines = [];

        foreach ($holdersByPort as $port => $holders) {
            foreach ($holders as $holder) {
                // Without a service, "docker compose stop" would stop the whole project, so the container is stopped by name.
                $lines[] = match (true) {
                    $holder['project'] === '' => sprintf('- port %d is published by the container %s: docker stop %s', $port, $holder['name'], $holder['name']),
                    $holder['service'] === '' => sprintf('- port %d is published by the container %s of the compose project %s: docker stop %s', $port, $holder['name'], $holder['project'], $holder['name']),
                    default => sprintf(
                        '- port %d is published by the container %s of the compose project %s: docker compose --project-name %s stop %s',
                        $port,
                        $holder['name'],
                        $holder['project'],
                        $holder['project'],
                        $holder['service'],
                    ),
                };
            }
        }

        if ($lines === []) {
            return null;
        }

        return implode(PHP_EOL, [
            sprintf('The local ingress needs %s, shared by every project, and another container holds them:', $this->publishedPorts()),
            ...array_values(array_unique($lines)),
            'Stop it, move that project to the local ingress (label local-ingress.enable and the external network local-ingress), then start again.',
        ]);
    }

    /**
     * @return list<string>
     */
    public function buildPortHoldersCommand(int $port): array
    {
        return [
            'docker',
            'ps',
            '--filter',
            'publish='.$port,
            '--format',
            '{{.Names}}{{"\t"}}{{.Label "com.docker.compose.project"}}{{"\t"}}{{.Label "com.docker.compose.service"}}',
        ];
    }

    /**
     * @return list<string>
     */
    public function buildEngineAddressCommand(): array
    {
        return ['docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'];
    }

    public function engineAddress(): ?string
    {
        $process = run($this->buildEngineAddressCommand(), context()->withAllowFailure()->withQuiet()->withVerboseArguments());
        $address = trim($process->getOutput());

        return $process->getExitCode() === 0 && $address !== '' ? $address : null;
    }

    public static function isEngineOnThisMachine(?string $engineAddress): bool
    {
        return $engineAddress !== null && preg_match('#^(?:(?:unix|npipe|fd)://|(?:tcp|https?)://(?:localhost|127(?:\.\d+){3}|\[::1])(?:[:/]|$))#', $engineAddress) === 1;
    }

    /**
     * @return list<string>
     */
    public function buildSsListenerCommand(int $port): array
    {
        return ['ss', '-Hltnp', sprintf('( sport = :%d )', $port)];
    }

    /**
     * @return list<string>
     */
    public function buildLsofListenerCommand(int $port): array
    {
        return ['lsof', '-nP', '-iTCP:'.$port, '-sTCP:LISTEN', '-Fpcn'];
    }

    public function parseSsListener(string $output, string $ingressAddress): ?string
    {
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/(?:^|\s)(?<address>\S+):\d+\s/', $line, $socket) !== 1 || ! self::occupies($socket['address'], $ingressAddress)) {
                continue;
            }

            return preg_match('/users:\(\("(?<name>[^"]+)",pid=(?<pid>\d+)/', $line, $listener) === 1
                ? sprintf('%s (pid %s)', $listener['name'], $listener['pid'])
                : '';
        }

        return null;
    }

    public function parseLsofListener(string $output, string $ingressAddress): ?string
    {
        $pid = '';
        $name = '';
        $holderOfEveryAddress = null;

        foreach (explode("\n", $output) as $line) {
            $value = trim(substr($line, 1));

            match (substr($line, 0, 1)) {
                'p' => $pid = $value,
                'c' => $name = $value,
                default => null,
            };

            if (preg_match('/^n(?<address>.+):\d+$/', $line, $socket) !== 1 || ! self::occupies($socket['address'], $ingressAddress)) {
                continue;
            }

            if ($socket['address'] !== '*') {
                return sprintf('%s (pid %s)', $name, $pid);
            }

            $holderOfEveryAddress ??= sprintf('%s (pid %s)', $name, $pid);
        }

        return $holderOfEveryAddress;
    }

    /**
     * @param  array<int, string|null>  $publishedByPort
     * @return list<int>
     */
    public function portsNoContainerPublishes(array $publishedByPort): array
    {
        return array_keys(array_filter($publishedByPort, static fn (?string $published): bool => $published !== null && trim($published) === ''));
    }

    /**
     * @param  array<int, string>  $listenersByPort
     */
    public function hostPortConflictMessage(array $listenersByPort): ?string
    {
        if ($listenersByPort === []) {
            return null;
        }

        $lines = [];

        foreach ($listenersByPort as $port => $listener) {
            $lines[] = $listener === ''
                ? sprintf('- port %1$d is held by a process that could not be named: find it with "sudo lsof -nP -iTCP:%1$d -sTCP:LISTEN" on macOS or "sudo ss -ltnp \'sport = :%1$d\'" on Linux', $port)
                : sprintf('- port %d is held by %s', $port, $listener);
        }

        return implode(PHP_EOL, [
            sprintf('The local ingress needs %s, shared by every project, and a process of this machine already listens there:', $this->publishedPorts()),
            ...$lines,
            'Stop it, then start again.',
        ]);
    }

    /**
     * @return array<int, string|null>
     */
    public function publishedByPort(): array
    {
        $publishedByPort = [];

        foreach ($this->hostPorts() as $port) {
            $process = run($this->buildPortHoldersCommand($port), context()->withAllowFailure()->withQuiet());
            $publishedByPort[$port] = ($process->getExitCode() ?? 1) === 0 ? $process->getOutput() : null;
        }

        return $publishedByPort;
    }

    /**
     * @param  array<int, string|null>  $publishedByPort
     * @return array<int, string>
     */
    public function hostPortListeners(array $publishedByPort, ?string $engineAddress): array
    {
        if (! self::isEngineOnThisMachine($engineAddress)) {
            return [];
        }

        $listenersByPort = [];

        foreach ($this->portsNoContainerPublishes($publishedByPort) as $port) {
            $listener = $this->portListener($port);

            if ($listener !== null) {
                $listenersByPort[$port] = $listener;
            }
        }

        return $listenersByPort;
    }

    public function failureMessage(int $exitCode, string $errorOutput): string
    {
        if (str_contains($errorOutput, 'port is already allocated') || str_contains($errorOutput, 'address already in use')) {
            return sprintf(
                'The local ingress cannot listen on %s: another process already uses one of these ports (a former Traefik, "php artisan serve", "symfony server:start"...). Free them, then start again.',
                $this->publishedPorts(),
            );
        }

        return sprintf('The local ingress did not start (exit code %d). Inspect it with: %s', $exitCode, implode(' ', [...$this->buildComposeBase(), 'logs', self::Service]));
    }

    /**
     * @return array<string, string>
     */
    public function composeEnvironment(): array
    {
        return [
            'LOCAL_INGRESS_DATA_DIR' => $this->dataDirectory,
            'LOCAL_INGRESS_TRAEFIK_IMAGE' => $this->traefikImage,
            'LOCAL_INGRESS_LISTEN_IP' => $this->listenIp,
        ];
    }

    /**
     * @return list<string>
     */
    public function buildNetworkInspectCommand(): array
    {
        return ['docker', 'network', 'inspect', self::Network];
    }

    /**
     * @return list<string>
     */
    public function buildNetworkCreateCommand(): array
    {
        return ['docker', 'network', 'create', self::Network];
    }

    /**
     * @return list<string>
     */
    public function buildImageInspectCommand(): array
    {
        return ['docker', 'image', 'inspect', $this->traefikImage];
    }

    /**
     * @return list<string>
     */
    public function buildImagePullCommand(): array
    {
        return ['docker', 'pull', $this->traefikImage];
    }

    /**
     * @return list<string>
     */
    public function buildUpCommand(): array
    {
        return [...$this->buildComposeBase(), 'up', '-d', '--wait'];
    }

    /**
     * @return list<string>
     */
    public function buildRestartCommand(): array
    {
        return [...$this->buildUpCommand(), '--force-recreate'];
    }

    /**
     * @return list<string>
     */
    public function buildRunningCommand(): array
    {
        return [
            'docker',
            'ps',
            '--filter',
            'label=com.docker.compose.project='.self::ProjectName,
            '--filter',
            'label=com.docker.compose.service='.self::Service,
            '--format',
            sprintf('{{.Label "%s"}}{{"\t"}}{{.Label "%s"}}{{"\t"}}{{.Label "%s"}}{{"\t"}}{{.Label "%s"}}', self::VersionLabel, self::DataDirectoryLabel, self::ListenIpLabel, self::LocalNetworkLabel),
        ];
    }

    /**
     * @return list<string>
     */
    private function buildComposeBase(): array
    {
        return [
            'docker',
            'compose',
            '--project-name',
            self::ProjectName,
            '--file',
            $this->composeFile(),
            ...($this->localNetwork ? ['--file', $this->localNetworkComposeFile()] : []),
        ];
    }

    /**
     * @return list<int>
     */
    private function hostPorts(): array
    {
        return [self::HttpPort, self::HttpsPort, ...($this->localNetwork ? [self::LanHttpsPort] : [])];
    }

    private function publishedPorts(): string
    {
        $ports = sprintf('%1$s:%2$d and %1$s:%3$d', $this->listenIp, self::HttpPort, self::HttpsPort);

        return $this->localNetwork ? sprintf('%s, and %s:%d for the local network', $ports, self::EveryInterface, self::LanHttpsPort) : $ports;
    }

    /**
     * @return RunningIngress|null
     */
    private function runningIngress(): ?array
    {
        $process = run($this->buildRunningCommand(), context()->withAllowFailure()->withQuiet());

        return ($process->getExitCode() ?? 1) === 0 ? $this->parseRunningIngress($process->getOutput()) : null;
    }

    public function ensureDataDirectories(): void
    {
        fs()->mkdir($this->dataDirectories(), 0755);
    }

    private function ensurePortsAreFree(): void
    {
        $publishedByPort = $this->publishedByPort();
        $holdersByPort = array_map(fn (?string $published): array => $this->parsePortHolders($published ?? ''), $publishedByPort);

        $message = $this->portConflictMessage($holdersByPort)
            ?? $this->hostPortConflictMessage($this->hostPortListeners($publishedByPort, $this->engineAddress()));

        if ($message !== null) {
            throw new RuntimeException($message);
        }
    }

    private function publishedAddress(int $port): string
    {
        return $port === self::LanHttpsPort ? self::EveryInterface : $this->listenIp;
    }

    private static function occupies(string $listeningAddress, string $ingressAddress): bool
    {
        $listeningAddress = (string) preg_replace('/^::ffff:/', '', trim($listeningAddress, '[]'));

        return match (true) {
            in_array($listeningAddress, ['*', self::EveryInterface], true) => true,
            $ingressAddress === self::EveryInterface => ! str_contains($listeningAddress, ':'),
            default => $listeningAddress === trim($ingressAddress, '[]'),
        };
    }

    public static function isTaken(string $address, int $port): bool
    {
        $listener = self::listenerOrError(sprintf('%s:%d', $address, $port));

        if (is_string($listener)) {
            return self::meansAddressInUse($listener, self::addressInUseErrorOfThisSystem());
        }

        fclose($listener);

        return false;
    }

    public static function meansAddressInUse(string $error, ?string $addressInUseErrorOfThisSystem): bool
    {
        return $error !== '' && $error === $addressInUseErrorOfThisSystem;
    }

    private static function addressInUseErrorOfThisSystem(): ?string
    {
        $listener = self::listenerOrError(self::Loopback.':0');

        if (is_string($listener)) {
            return null;
        }

        $error = self::listenerOrError((string) stream_socket_get_name($listener, false));
        fclose($listener);

        return is_string($error) ? $error : null;
    }

    /**
     * @return resource|string
     */
    private static function listenerOrError(string $socketAddress)
    {
        set_error_handler(static fn (): bool => true);

        try {
            $listener = stream_socket_server('tcp://'.$socketAddress, $errorCode, $errorMessage);
        } finally {
            restore_error_handler();
        }

        return $listener === false ? (string) $errorMessage : $listener;
    }

    private function portListener(int $port): ?string
    {
        return self::isTaken($this->publishedAddress($port), $port) ? $this->listenerName($port) ?? '' : null;
    }

    private function listenerName(int $port): ?string
    {
        $context = context()->withAllowFailure()->withQuiet()->withPty(false)->withVerboseArguments();

        if (Shell::hasBinary('ss')) {
            $process = run($this->buildSsListenerCommand($port), $context);

            if ($process->getExitCode() === 0) {
                return $this->parseSsListener($process->getOutput(), $this->publishedAddress($port));
            }
        }

        if (Shell::hasBinary('lsof')) {
            return $this->parseLsofListener(run($this->buildLsofListenerCommand($port), $context)->getOutput(), $this->publishedAddress($port));
        }

        return null;
    }

    private function ensureNetwork(): void
    {
        if ($this->networkExists()) {
            return;
        }

        run($this->buildNetworkCreateCommand(), context()->withAllowFailure()->withQuiet());

        if (! $this->networkExists()) {
            throw new RuntimeException(sprintf('Unable to create the Docker network %s: run "%s" to see why.', self::Network, implode(' ', $this->buildNetworkCreateCommand())));
        }
    }

    /**
     * @phpstan-impure
     */
    private function networkExists(): bool
    {
        return exit_code($this->buildNetworkInspectCommand(), context()->withQuiet()) === 0;
    }

    private function hasImage(): bool
    {
        return exit_code($this->buildImageInspectCommand(), context()->withQuiet()) === 0;
    }

    private function pullsImage(): bool
    {
        return exit_code($this->buildImagePullCommand()) === 0;
    }

    private static function describeVersion(string $version): string
    {
        return $version === '' ? 'an unversioned release' : 'version '.$version;
    }

    /**
     * @param  list<string>  $command
     */
    private function up(array $command): void
    {
        $process = run($command, context()->withEnvironment($this->composeEnvironment())->withAllowFailure());
        $exitCode = $process->getExitCode() ?? 1;

        if ($exitCode !== 0) {
            throw new RuntimeException($this->failureMessage($exitCode, $process->getErrorOutput().$process->getOutput()));
        }
    }

    private static function environmentValue(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
