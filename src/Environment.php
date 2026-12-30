<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use RuntimeException;

use function Castor\context;
use function Castor\exit_code;
use function Castor\fs;
use function Castor\io;
use function Castor\parallel;
use function Castor\run;
use function Castor\yaml_dump;

/**
 * @phpstan-import-type RunningContainer from IngressRouting
 */
final readonly class Environment
{
    private const int ProbeTimeout = 3;

    private const int UpstreamProbeTimeout = 10;

    private Project $project;

    private Ingress $ingress;

    private CertificateAuthority $certificateAuthority;

    public function __construct(?Project $project = null, ?Ingress $ingress = null, private IngressRouting $routing = new IngressRouting, ?CertificateAuthority $certificateAuthority = null)
    {
        $this->project = $project ?? CurrentProject::get();
        $this->ingress = $ingress ?? new Ingress;
        $this->certificateAuthority = $certificateAuthority ?? new CertificateAuthority($this->project);
    }

    public function enableTls(): void
    {
        $this->ensureMkcertInstalled();
        $this->prepareTlsDirectories();
        $this->ensureTlsDirectoriesAreWritable();
        $this->certificateAuthority->trust();

        run([
            'mkcert',
            '-cert-file',
            $this->certificateFile(),
            '-key-file',
            $this->keyFile(),
            $this->project->domain,
            '*.'.$this->project->domain,
        ]);

        fs()->dumpFile($this->tlsDynamicFile(), $this->buildTlsDynamicConfig());
        fs()->dumpFile($this->redirectFile(), $this->buildHttpsRedirectConfig());

        io()->success(sprintf('TLS enabled on the local ingress for *.%s: port %d now redirects to https, like a production edge.', $this->project->domain, Ingress::HttpPort));

        foreach ($this->project->subdomains as $subdomain) {
            io()->writeln(sprintf('  %-12s %s', $subdomain, $this->httpsServiceUrl($subdomain)));
        }

        if (Shell::isWsl()) {
            $this->certificateAuthority->trustOnWindows();
        }
    }

    public function prepareTlsDirectories(): void
    {
        foreach ($this->tlsDirectories() as $directory) {
            if (! is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
        }
    }

    /**
     * @return list<string>
     */
    public function tlsDirectories(): array
    {
        return $this->ingress->dataDirectories();
    }

    public function certificateFile(): string
    {
        return sprintf('%s/%s.pem', $this->ingress->certificatesDirectory(), $this->project->domain);
    }

    public function keyFile(): string
    {
        return sprintf('%s/%s.key.pem', $this->ingress->certificatesDirectory(), $this->project->domain);
    }

    public function tlsDynamicFile(): string
    {
        return sprintf('%s/%s-tls.yaml', $this->ingress->dynamicDirectory(), $this->project->domain);
    }

    public function redirectFile(): string
    {
        return sprintf('%s/%s-redirect.yaml', $this->ingress->dynamicDirectory(), $this->project->domain);
    }

    /**
     * @param  list<string>  $directories
     * @return list<string>
     */
    public function buildTlsDirectoryOwnershipCommand(string $owner, array $directories): array
    {
        return ['sudo', 'chown', '-R', $owner, ...$directories];
    }

    /**
     * @param  list<string>  $directories
     */
    public function tlsDirectoryOwnershipAdvice(array $directories): string
    {
        return sprintf(
            'Certificate directories are not writable: %s. Docker creates missing bind-mount sources as root on the first "docker compose up". Take them back, then run "%s" again: sudo chown -R "$(id -u):$(id -g)" %s',
            implode(', ', $directories),
            $this->project->task(TaskKey::Tls),
            implode(' ', $directories),
        );
    }

    public function ensureTls(): void
    {
        if ($this->isTlsConfigured()) {
            return;
        }

        $this->enableTls();
    }

    public function ensureTlsOnStart(?string $service): void
    {
        if ($service !== null) {
            return;
        }

        try {
            if ($this->isTlsConfigured()) {
                if (Shell::isWsl()) {
                    $this->certificateAuthority->trustOnWindows(quietWhenTrusted: true);
                }

                return;
            }

            $this->enableTls();
        } catch (RuntimeException $exception) {
            io()->warning($exception->getMessage());
        }
    }

    public function ensureIngressIsRunning(): void
    {
        if ($this->ingress->isRunning()) {
            return;
        }

        throw new RuntimeException(sprintf(
            'The local ingress is not running, so no vhost would serve the Vite dev server. Run "%s", then run the command again.',
            $this->project->task(TaskKey::Start),
        ));
    }

    public function mkcertInstallAdvice(bool $wsl, string $osFamily, bool $hasApt = true): string
    {
        $then = sprintf('then "%s"', $this->project->task(TaskKey::Tls));

        if ($osFamily === 'Darwin') {
            return sprintf('mkcert is required for local TLS: brew install mkcert, %s.', $then);
        }

        if (($wsl || $osFamily === 'Linux') && $hasApt) {
            return sprintf('mkcert is required for local TLS: sudo apt install mkcert libnss3-tools, %s.', $then);
        }

        return sprintf('mkcert is required for local TLS: install it with your package manager (https://github.com/FiloSottile/mkcert#installation), %s.', $then);
    }

    /**
     * @return list<string>|null
     */
    public function mkcertInstallCommand(bool $wsl, string $osFamily, bool $hasApt, bool $hasBrew): ?array
    {
        if ($wsl || $osFamily === 'Linux') {
            return $hasApt ? ['sudo', 'apt-get', 'install', '-y', 'mkcert', 'libnss3-tools'] : null;
        }

        if ($osFamily === 'Darwin') {
            return $hasBrew ? ['brew', 'install', 'mkcert'] : null;
        }

        return null;
    }

    public function buildTlsDynamicConfig(): string
    {
        return yaml_dump(['tls' => ['certificates' => [[
            'certFile' => $this->ingress->certificatePathInContainer($this->certificateFile()),
            'keyFile' => $this->ingress->certificatePathInContainer($this->keyFile()),
        ]]]], Ingress::DynamicFileBlockLevels);
    }

    public function buildHttpsRedirectConfig(): string
    {
        $name = 'https-redirect-'.$this->project->domainSlug();

        return yaml_dump(['http' => [
            'routers' => [$name => [
                'rule' => 'HostRegexp(`^(?:[^.]+\.)?'.preg_quote($this->project->domain, '/').'$`)',
                'entryPoints' => ['web'],
                'priority' => 1000,
                'middlewares' => [$name],
                'service' => 'noop@internal',
            ]],
            'middlewares' => [$name => ['redirectScheme' => [
                'scheme' => 'https',
                'port' => (string) Ingress::HttpsPort,
                'permanent' => true,
            ]]],
        ]], Ingress::DynamicFileBlockLevels);
    }

    public function isTlsConfigured(): bool
    {
        return file_exists($this->certificateFile())
            && file_exists($this->keyFile())
            && file_exists($this->tlsDynamicFile())
            && file_exists($this->redirectFile());
    }

    public function showUrls(): void
    {
        io()->section('Local environment URLs');

        $tls = $this->isTlsConfigured();

        foreach ($this->urls($tls) as $label => $url) {
            io()->writeln(sprintf('  %-12s %s', $label, $url));
        }

        io()->writeln($tls
            ? sprintf('Port %d redirects to these addresses, like a production edge.', Ingress::HttpPort)
            : sprintf('TLS is inactive: "%s" enables https and the redirect of port %d.', $this->project->task(TaskKey::Tls), Ingress::HttpPort));

        if ($this->project->viteSubdomain !== null) {
            io()->writeln(sprintf('%s only answers while "%s" runs.', $this->project->viteSubdomain, $this->project->task(TaskKey::AssetsDev)));
        }

        io()->writeln(sprintf('Ingress dashboard: %s', Ingress::DashboardUrl));
    }

    public function applyHosts(): void
    {
        $hostsContent = Shell::readableFileContents('/etc/hosts') ?? '';
        $missing = $this->missingFromHostsFile($hostsContent);

        if ($missing === []) {
            io()->success('/etc/hosts already declares every subdomain.');

            return;
        }

        io()->writeln('Subdomains missing from /etc/hosts: '.implode(', ', $missing));
        io()->writeln('Browsers resolve *.localhost on their own; the line serves tools that go through the system resolver (Safari, CLI).');

        $command = $this->buildHostsAppendCommand($hostsContent);

        if (InteractiveContext::confirm('Append the line now (sudo)?')) {
            run(['sh', '-c', $command], InteractiveContext::whenSupported());
        } else {
            io()->writeln('Command to run: '.$command);
        }

        if (Shell::isWsl()) {
            io()->writeln($this->windowsHostsAdvice());
        }
    }

    /**
     * @return list<Finding>
     */
    public function ingressFindings(): array
    {
        if ($this->ingress->isRunning()) {
            return [Finding::ok('Local ingress', sprintf('running, dashboard on %s.', Ingress::DashboardUrl))];
        }

        $publishedByPort = $this->ingress->publishedByPort();
        $engineAddress = $this->ingress->engineAddress();

        return [
            new Finding(
                subject: 'Local ingress',
                severity: FindingSeverity::Blocking,
                detail: sprintf('the shared Traefik is stopped: nothing answers on ports %d and %d.', Ingress::HttpPort, Ingress::HttpsPort),
                remedy: sprintf('Start it with "%s".', $this->project->task(TaskKey::Start)),
                effort: 'one command, a few seconds',
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            ),
            ...$this->ingressPortFindings($this->ingress->hostPortListeners($publishedByPort, $engineAddress), array_keys($publishedByPort, null, true)),
            ...$this->engineElsewhereFindings($engineAddress),
        ];
    }

    /**
     * @return list<Finding>
     */
    public function engineElsewhereFindings(?string $engineAddress): array
    {
        if (Ingress::isEngineOnThisMachine($engineAddress)) {
            return [];
        }

        return [new Finding(
            subject: 'Ingress ports',
            severity: FindingSeverity::Unknown,
            detail: $engineAddress === null
                ? 'not checked: Docker does not say which machine its engine runs on.'
                : sprintf('not checked: the Docker engine answers on %s, and the ports of another machine cannot be read from here.', $engineAddress),
            remedy: $engineAddress === null
                ? 'Run "docker context inspect" to read why.'
                : sprintf('If "%s" fails on a port, look for the process that holds it on that machine.', $this->project->task(TaskKey::Start)),
            effort: 'a minute',
            documentationUrl: $this->project->troubleshootingDocumentationUrl,
        )];
    }

    /**
     * @param  array<int, string>  $listenersByPort
     * @param  list<int>  $portsDockerCouldNotRead
     * @return list<Finding>
     */
    public function ingressPortFindings(array $listenersByPort, array $portsDockerCouldNotRead = []): array
    {
        $findings = [];

        if ($listenersByPort !== []) {
            $held = array_map(
                static fn (int $port, string $listener): string => sprintf('port %d is held by %s', $port, $listener === '' ? 'a process that could not be named' : $listener),
                array_keys($listenersByPort),
                $listenersByPort,
            );

            $findings[] = new Finding(
                subject: 'Ingress ports',
                severity: FindingSeverity::Blocking,
                detail: sprintf('a process of this machine already listens on the ports of the ingress: %s.', implode('; ', $held)),
                remedy: sprintf('Stop that process, then run "%s".', $this->project->task(TaskKey::Start)),
                effort: 'a minute',
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            );
        }

        if ($portsDockerCouldNotRead !== []) {
            $findings[] = new Finding(
                subject: 'Ingress ports',
                severity: FindingSeverity::Unknown,
                detail: sprintf('not checked: "docker ps" failed, so nothing tells a process holding port %s from a container.', implode(' or ', $portsDockerCouldNotRead)),
                remedy: sprintf('Run "docker ps" to read why it fails, then "%s" again.', $this->project->task(TaskKey::Doctor)),
                effort: 'a minute',
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            );
        }

        return $findings;
    }

    /**
     * @param  list<RunningContainer>|null  $containers
     * @return list<Finding>
     */
    public function routingFindings(?array $containers = null): array
    {
        $containers ??= $this->routing->runningContainers();
        $findings = [];
        $unrouted = $this->routing->unroutedContainers($containers);
        $duplicates = $this->routing->duplicateRoutes($containers);
        $skipped = $this->routing->skippedUnhealthyContainers($containers);

        if ($duplicates !== []) {
            $findings[] = new Finding(
                subject: 'Ingress routes',
                severity: FindingSeverity::Blocking,
                detail: sprintf('two projects claim the same route, so the ingress serves only one of them, or neither: %s.', implode('; ', $duplicates)),
                remedy: 'Prefix every router name with its project name, and give each project its own domain.',
                effort: 'a label to rename, then a restart of the project',
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            );
        }

        if ($skipped !== []) {
            $unhealthy = in_array('unhealthy', $skipped, true);
            $findings[] = new Finding(
                subject: 'Unhealthy containers',
                severity: $unhealthy ? FindingSeverity::Blocking : FindingSeverity::Warning,
                detail: sprintf(
                    'Traefik routes a container only once its healthcheck passes, so their vhosts answer 404: %s.',
                    implode('; ', array_map(static fn (string $container, string $health): string => sprintf('%s (%s)', $container, $health), array_keys($skipped), $skipped)),
                ),
                remedy: $unhealthy
                    ? sprintf('Read why the healthcheck fails with "%s".', $this->project->task(TaskKey::Logs, '--service=...'))
                    : sprintf('Wait for the first healthcheck, or shorten it with healthcheck.start_interval in compose, then check "%s".', $this->project->task(TaskKey::Status)),
                effort: $unhealthy ? 'a few minutes' : 'up to the healthcheck interval, 30 seconds by default',
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            );
        }

        if ($unrouted !== []) {
            $findings[] = new Finding(
                subject: 'Unrouted containers',
                severity: FindingSeverity::Warning,
                detail: sprintf('these containers carry Traefik labels the local ingress ignores: %s. A personal compose override often keeps former labels.', implode('; ', $unrouted)),
                remedy: sprintf('Give them the %s: "true" label and the external %s network, or drop their Traefik labels.', Ingress::EnableLabel, Ingress::Network),
                effort: 'a few lines of compose, then a restart of the project',
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            );
        }

        return $findings === [] ? [Finding::ok('Ingress routes', 'every labelled container is routed and healthy, and no two projects share a route.')] : $findings;
    }

    /**
     * @return list<Finding>
     */
    public function hostsFindings(): array
    {
        $missing = $this->missingFromHostsFile(Shell::readableFileContents('/etc/hosts') ?? '');

        if ($missing === []) {
            return [Finding::ok('Local subdomains', 'all declared in /etc/hosts.')];
        }

        return [new Finding(
            subject: 'Local subdomains',
            severity: FindingSeverity::Warning,
            detail: sprintf('missing from /etc/hosts: %s. Browsers resolve *.localhost on their own, tools using the system resolver do not.', implode(', ', $missing)),
            remedy: sprintf('Declare them with "%s".', $this->project->task(TaskKey::Hosts)),
            effort: 'one command, a few seconds',
            documentationUrl: $this->project->setupDocumentationUrl,
        )];
    }

    /**
     * @return list<Finding>
     */
    public function tlsFindings(): array
    {
        if ($this->isTlsConfigured()) {
            return [Finding::ok('TLS certificates', 'present, the vhosts are served over https.')];
        }

        return [new Finding(
            subject: 'TLS certificates',
            severity: FindingSeverity::Blocking,
            detail: 'mkcert certificates are missing: the https URLs do not answer.',
            remedy: sprintf('Generate them with "%s".', $this->project->task(TaskKey::Tls)),
            effort: 'one command, a minute the first time',
            documentationUrl: $this->project->setupDocumentationUrl,
        )];
    }

    /**
     * @return list<Finding>
     */
    public function certificateAuthorityFindings(): array
    {
        if (! $this->isTlsConfigured()) {
            return [];
        }

        if (! Shell::hasBinary('mkcert')) {
            return [$this->uncheckedCertificateAuthorityFinding()];
        }

        return $this->certificateAuthority->findings($this->certificateFile());
    }

    /**
     * @return list<Finding>
     */
    public function vhostFindings(): array
    {
        if (! $this->isTlsConfigured()) {
            return [new Finding(
                subject: 'Stack vhosts',
                severity: FindingSeverity::Unknown,
                detail: 'not checked: without a certificate the https URLs cannot answer. This is not an extra problem.',
                remedy: sprintf('Come back to this point after "%s".', $this->project->task(TaskKey::Tls)),
                documentationUrl: $this->project->troubleshootingDocumentationUrl,
            )];
        }

        $subdomains = $this->routedSubdomains();

        return $this->vhostFindingsFor(array_combine($subdomains, $this->probeAll($this->buildHttpsCheckCommand(...), $subdomains)));
    }

    /**
     * @param  array<string, VhostAnswer>  $answersBySubdomain
     * @return list<Finding>
     */
    public function vhostFindingsFor(array $answersBySubdomain): array
    {
        $unreachable = array_keys(array_filter($answersBySubdomain, static fn (VhostAnswer $answer): bool => ! $answer->isReachable()));
        $unrouted = array_keys(array_filter($answersBySubdomain, static fn (VhostAnswer $answer): bool => $answer->isUnroutedByTheIngress));
        $failing = array_keys(array_filter($answersBySubdomain, static fn (VhostAnswer $answer): bool => $answer->showsPhpFatalError));

        if ($unreachable === [] && $unrouted === [] && $failing === []) {
            return [Finding::ok('Stack vhosts', sprintf('all %d subdomains answer over https.', count($answersBySubdomain)))];
        }

        return [
            ...($unreachable === [] ? [] : [$this->unreachableVhostsFinding($unreachable, count($answersBySubdomain))]),
            ...($unrouted === [] ? [] : [$this->unroutedVhostsFinding($unrouted, count($answersBySubdomain))]),
            ...($failing === [] ? [] : [$this->phpFatalErrorFinding($failing)]),
        ];
    }

    public function windowsHostsAdvice(): string
    {
        return 'WSL workstation: this line only covers the Linux resolver. Windows browsers resolve *.localhost on their own; for a Windows tool using the system resolver (Postman, PowerShell), add the same line to C:\Windows\System32\drivers\etc\hosts.';
    }

    /**
     * @return array<string, string>
     */
    public function urls(bool $tls = false): array
    {
        $urls = [];

        foreach ($this->project->subdomains as $subdomain) {
            $urls[$subdomain] = ($tls ? $this->httpsServiceUrl($subdomain) : $this->serviceUrl($subdomain)).($this->project->subdomainPaths[$subdomain] ?? '');
        }

        return $urls;
    }

    public function serviceUrl(string $subdomain): string
    {
        return sprintf('http://%s:%d', $this->hostName($subdomain), Ingress::HttpPort);
    }

    public function httpsServiceUrl(string $subdomain): string
    {
        return sprintf('https://%s:%d', $this->hostName($subdomain), Ingress::HttpsPort);
    }

    public function hostName(string $subdomain): string
    {
        return $subdomain.'.'.$this->project->domain;
    }

    public function httpsStatus(string $subdomain, int $timeout = self::ProbeTimeout): string
    {
        return VhostAnswer::fromCurl($this->probe($this->buildHttpsCheckCommand($subdomain, $timeout)))->status;
    }

    public function isSubdomainServing(string $subdomain): bool
    {
        return ! in_array($this->httpsStatus($subdomain, self::UpstreamProbeTimeout), ['', '000', '502'], true);
    }

    /**
     * @return list<string>
     */
    public function buildHttpsCheckCommand(string $subdomain, int $timeout = self::ProbeTimeout): array
    {
        return [
            'curl',
            '--silent',
            '--insecure',
            '--resolve',
            sprintf('%s:%d:127.0.0.1', $this->hostName($subdomain), Ingress::HttpsPort),
            '--write-out',
            VhostAnswer::CurlFormat,
            '--max-time',
            (string) $timeout,
            $this->httpsServiceUrl($subdomain),
        ];
    }

    /**
     * @return list<string>
     */
    public function hostNames(): array
    {
        return array_map($this->hostName(...), $this->project->subdomains);
    }

    public function buildHostsLine(): string
    {
        return '127.0.0.1 '.implode(' ', $this->hostNames());
    }

    public function buildHostsAppendCommand(string $hostsContent): string
    {
        $separator = $hostsContent === '' || str_ends_with($hostsContent, "\n") ? '' : "\n";

        return sprintf("printf '%%s' %s | sudo tee -a /etc/hosts > /dev/null", escapeshellarg($separator.$this->buildHostsLine()."\n"));
    }

    /**
     * @return list<string>
     */
    public function missingFromHostsFile(string $hostsContent): array
    {
        $declared = $this->declaredHostNames($hostsContent);

        return array_values(array_filter(
            $this->hostNames(),
            static fn (string $host): bool => ! in_array($host, $declared, true),
        ));
    }

    /**
     * @return list<string>
     */
    public function declaredHostNames(string $hostsContent): array
    {
        $names = [];

        foreach (explode("\n", $hostsContent) as $line) {
            $fields = preg_split('/\s+/', trim(explode('#', $line, 2)[0])) ?: [];
            array_push($names, ...array_slice($fields, 1));
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public function viteContainerOptions(): array
    {
        if ($this->project->viteSubdomain === null) {
            return [];
        }

        $name = $this->project->name.'-vite';

        return [
            '--network',
            Ingress::Network,
            '-e',
            'VITE_DEV_SERVER_ORIGIN='.$this->viteDevServerOrigin(),
            '--label',
            Ingress::EnableLabel.'=true',
            '--label',
            sprintf('traefik.http.routers.%s.rule=Host(`%s`)', $name, $this->hostName($this->project->viteSubdomain)),
            '--label',
            sprintf('traefik.http.routers.%s.entrypoints=web,websecure', $name),
            '--label',
            sprintf('traefik.http.services.%s.loadbalancer.server.port=%d', $name, $this->project->vitePort),
        ];
    }

    public function viteDevServerOrigin(): string
    {
        $subdomain = $this->project->viteSubdomain ?? throw new RuntimeException('The project declares no Vite subdomain.');

        return $this->isTlsConfigured() ? $this->httpsServiceUrl($subdomain) : $this->serviceUrl($subdomain);
    }

    /**
     * @param  list<string>  $failing
     */
    private function phpFatalErrorFinding(array $failing): Finding
    {
        return new Finding(
            subject: 'Stack vhosts',
            severity: FindingSeverity::Blocking,
            detail: sprintf('PHP fatal error in the page of: %s.', implode(', ', $failing)),
            remedy: sprintf(
                'Read it with "%s". When it names a compiled container, clear the cache, then run "%s".',
                $this->project->task(TaskKey::Logs, '--service='.$this->project->phpService),
                $this->project->task(TaskKey::Restart, '--service='.$this->project->phpService),
            ),
            effort: 'a few minutes',
            documentationUrl: $this->project->troubleshootingDocumentationUrl,
        );
    }

    /**
     * @param  list<string>  $unreachable
     */
    private function unreachableVhostsFinding(array $unreachable, int $subdomainCount): Finding
    {
        $allDown = count($unreachable) === $subdomainCount;

        return new Finding(
            subject: 'Stack vhosts',
            severity: FindingSeverity::Blocking,
            detail: $allDown
                ? 'no subdomain answers: the stack is not running.'
                : sprintf('no answer from: %s.', implode(', ', $unreachable)),
            remedy: $allDown
                ? sprintf('Start the stack with "%s".', $this->project->task(TaskKey::Start))
                : sprintf('Inspect the service with "%s", then "%s".', $this->project->task(TaskKey::Status), $this->project->task(TaskKey::Logs, '--service=...')),
            effort: $allDown ? 'one command, a few minutes on the first start' : 'a few minutes',
            documentationUrl: $this->project->troubleshootingDocumentationUrl,
        );
    }

    /**
     * @param  list<string>  $unrouted
     */
    private function unroutedVhostsFinding(array $unrouted, int $subdomainCount): Finding
    {
        return new Finding(
            subject: 'Stack vhosts',
            severity: count($unrouted) === $subdomainCount ? FindingSeverity::Blocking : FindingSeverity::Warning,
            detail: sprintf('the ingress answers 404 because no container serves: %s. The containers are stopped, or their healthcheck has not passed yet.', implode(', ', $unrouted)),
            remedy: sprintf('Look at the containers with "%s", then start those that are stopped with "%s".', $this->project->task(TaskKey::Status), $this->project->task(TaskKey::Start)),
            effort: 'one command, a few minutes on the first start',
            documentationUrl: $this->project->troubleshootingDocumentationUrl,
        );
    }

    /**
     * @return list<string>
     */
    private function routedSubdomains(): array
    {
        return array_values(array_filter(
            $this->project->subdomains,
            fn (string $subdomain): bool => $subdomain !== $this->project->viteSubdomain,
        ));
    }

    /**
     * @param  callable(string): list<string>  $command
     * @param  list<string>  $subdomains
     * @return list<VhostAnswer>
     */
    private function probeAll(callable $command, array $subdomains): array
    {
        return array_values(parallel(...array_map(
            fn (string $subdomain): callable => fn (): VhostAnswer => VhostAnswer::fromCurl($this->probe($command($subdomain))),
            $subdomains,
        )));
    }

    /**
     * @param  list<string>  $command
     */
    private function probe(array $command): string
    {
        return trim(run($command, context()->withAllowFailure()->withQuiet())->getOutput());
    }

    private function ensureMkcertInstalled(): void
    {
        if ($this->isMkcertAvailable()) {
            return;
        }

        $hasApt = Shell::hasBinary('apt-get');
        $advice = $this->mkcertInstallAdvice(Shell::isWsl(), PHP_OS_FAMILY, $hasApt);

        $command = $this->mkcertInstallCommand(
            Shell::isWsl(),
            PHP_OS_FAMILY,
            $hasApt,
            Shell::hasBinary('brew'),
        );

        if ($command === null) {
            throw new RuntimeException($advice);
        }

        io()->writeln('mkcert is missing from this workstation, and local https depends on it.');

        if (! InteractiveContext::confirm(sprintf('Install mkcert now (%s)?', implode(' ', $command)))) {
            throw new RuntimeException($advice);
        }

        run($command, InteractiveContext::whenSupported()->withAllowFailure());

        if (! $this->isMkcertAvailable()) {
            throw new RuntimeException($advice);
        }
    }

    private function ensureTlsDirectoriesAreWritable(): void
    {
        $unwritable = $this->unwritableTlsDirectories();

        if ($unwritable === []) {
            return;
        }

        io()->writeln('Certificate directories are unusable, missing or owned by root: Docker creates missing bind-mount sources on the first "docker compose up", before mkcert could write into them.');

        $command = $this->buildTlsDirectoryOwnershipCommand(
            Shell::hostUser(),
            $unwritable,
        );

        if (InteractiveContext::confirm(sprintf('Take them back now (%s)?', implode(' ', $command)))) {
            run($command, InteractiveContext::whenSupported()->withAllowFailure());
            clearstatcache();
        }

        if ($this->unwritableTlsDirectories() !== []) {
            throw new RuntimeException($this->tlsDirectoryOwnershipAdvice($unwritable));
        }
    }

    /**
     * @return list<string>
     */
    private function unwritableTlsDirectories(): array
    {
        return array_values(array_filter(
            $this->tlsDirectories(),
            static fn (string $directory): bool => ! is_dir($directory) || ! is_writable($directory),
        ));
    }

    private function uncheckedCertificateAuthorityFinding(): Finding
    {
        return new Finding(
            subject: 'Certificate authority',
            severity: FindingSeverity::Unknown,
            detail: 'not checked: mkcert is not installed, so the authority that signs the certificates cannot be found.',
            remedy: $this->mkcertInstallAdvice(Shell::isWsl(), PHP_OS_FAMILY, Shell::hasBinary('apt-get')),
            documentationUrl: $this->project->setupDocumentationUrl,
        );
    }

    /**
     * @phpstan-impure
     */
    private function isMkcertAvailable(): bool
    {
        return exit_code(['mkcert', '-version'], context()->withQuiet()) === 0;
    }
}
