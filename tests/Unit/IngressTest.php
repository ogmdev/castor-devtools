<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\Ingress;
use Symfony\Component\Yaml\Yaml;

/**
 * @return array<string, mixed>
 */
function ingressCompose(): array
{
    return Yaml::parseFile(dirname(__DIR__, 2).'/ingress/compose.yaml', Yaml::PARSE_CUSTOM_TAGS);
}

/**
 * @param  array<string, string|null>  $variables
 */
function withEnvironment(array $variables, Closure $callback): mixed
{
    $previous = [];

    foreach ($variables as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === null ? $name : $name.'='.$value);
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
    }
}

test('the ingress lives in its own compose project on a shared external network', function (): void {
    $compose = ingressCompose();

    expect($compose['name'])->toBe(Ingress::ProjectName)
        ->and($compose['networks'][Ingress::Network])->toBe(['external' => true])
        ->and($compose['services'][Ingress::Service]['networks'])->toBe([Ingress::Network]);
});

test('traefik routes every container that opts in with the one label, and nothing else, on loopback ports unless the workstation opens them', function (): void {
    $traefik = ingressCompose()['services'][Ingress::Service];

    expect($traefik['command'])->toContain(
        '--providers.docker.exposedbydefault=true',
        '--providers.docker.network='.Ingress::Network,
        '--providers.docker.constraints=Label(`'.Ingress::EnableLabel.'`, `true`)',
        '--entrypoints.websecure.http.tls=true',
    )
        ->and($traefik['ports'])->toBe([
            sprintf('${LOCAL_INGRESS_LISTEN_IP:-%s}:%d:80', Ingress::Loopback, Ingress::HttpPort),
            sprintf('${LOCAL_INGRESS_LISTEN_IP:-%s}:%d:443', Ingress::Loopback, Ingress::HttpsPort),
        ])
        ->and($traefik['labels'][Ingress::EnableLabel])->toBe('true');
});

test('the local network reaches an entrypoint of its own, published on demand, which no router joins unless it names it', function (): void {
    $traefik = ingressCompose()['services'][Ingress::Service];
    $localNetwork = Yaml::parseFile((new Ingress(dataDirectory: '/data'))->localNetworkComposeFile())['services'][Ingress::Service];
    $ingress = new Ingress(dataDirectory: '/data');

    expect($traefik['command'])->toContain(
        '--entrypoints.web.asdefault=true',
        '--entrypoints.websecure.asdefault=true',
        sprintf('--entrypoints.%s.address=:%d', Ingress::LanEntryPoint, Ingress::LanHttpsPort),
        sprintf('--entrypoints.%s.http.tls=true', Ingress::LanEntryPoint),
    )
        ->and(implode(' ', $traefik['ports']))->not->toContain((string) Ingress::LanHttpsPort)
        ->and($traefik['labels'])->not->toHaveKey(Ingress::LocalNetworkLabel)
        ->and($localNetwork)->toBe([
            'ports' => [sprintf('%s:%2$d:%2$d', Ingress::EveryInterface, Ingress::LanHttpsPort)],
            'labels' => [Ingress::LocalNetworkLabel => 'true'],
        ])
        ->and($ingress->buildUpCommand())->not->toContain($ingress->localNetworkComposeFile())
        ->and($ingress->openToLocalNetwork()->buildUpCommand())->toBe([
            'docker', 'compose', '--project-name', Ingress::ProjectName, '--file', $ingress->composeFile(), '--file', $ingress->localNetworkComposeFile(), 'up', '-d', '--wait',
        ])
        ->and($ingress->openToLocalNetwork()->composeEnvironment())->toBe($ingress->composeEnvironment());
});

test('forwarded headers are only trusted when the workstation asks for it', function (): void {
    expect(ingressCompose()['services'][Ingress::Service]['command'])
        ->toContain('--entrypoints.web.forwardedheaders.insecure=${LOCAL_INGRESS_TRUST_FORWARDED_HEADERS:-false}');
});

test('the docker socket can be moved for rootless docker or podman', function (): void {
    expect(ingressCompose()['services'][Ingress::Service]['volumes'])
        ->toContain('${LOCAL_INGRESS_DOCKER_SOCKET:-/var/run/docker.sock}:/var/run/docker.sock:ro');
});

test('the compose file labels the running ingress with the package version and the data directory the code expects', function (): void {
    $traefik = ingressCompose()['services'][Ingress::Service];
    $dataDirectory = '${LOCAL_INGRESS_DATA_DIR:-${XDG_DATA_HOME:-${HOME}/.local/share}/local-ingress}';

    expect($traefik['labels'][Ingress::VersionLabel])->toBe(Ingress::Version)
        ->and($traefik['labels'][Ingress::DataDirectoryLabel])->toBe($dataDirectory)
        ->and($traefik['labels'][Ingress::ListenIpLabel])->toBe('${LOCAL_INGRESS_LISTEN_IP:-'.Ingress::Loopback.'}')
        ->and($traefik['volumes'])->toContain(
            $dataDirectory.'/dynamic:/etc/traefik/dynamic:ro',
            $dataDirectory.'/certs:/etc/traefik/certs:ro',
        )
        ->and($traefik['image'])->toBe('${LOCAL_INGRESS_TRAEFIK_IMAGE:-'.Ingress::DefaultImage.'}');
});

test('certificates and dynamic files live in one data directory every project shares', function (): void {
    $ingress = new Ingress('traefik:v3.6', '/home/dev/.local/share/local-ingress/');

    expect($ingress->certificatesDirectory())->toBe('/home/dev/.local/share/local-ingress/certs')
        ->and($ingress->dynamicDirectory())->toBe('/home/dev/.local/share/local-ingress/dynamic')
        ->and($ingress->composeEnvironment())->toBe([
            'LOCAL_INGRESS_DATA_DIR' => '/home/dev/.local/share/local-ingress',
            'LOCAL_INGRESS_TRAEFIK_IMAGE' => 'traefik:v3.6',
            'LOCAL_INGRESS_LISTEN_IP' => Ingress::Loopback,
        ]);
});

test('the ingress publishes the ports of every project on the loopback unless the workstation sets another address', function (): void {
    expect(withEnvironment(['LOCAL_INGRESS_LISTEN_IP' => null], fn (): string => (new Ingress(dataDirectory: '/data'))->listenIp()))->toBe(Ingress::Loopback)
        ->and(withEnvironment(['LOCAL_INGRESS_LISTEN_IP' => '192.168.1.10'], fn (): string => (new Ingress(dataDirectory: '/data'))->listenIp()))->toBe('192.168.1.10')
        ->and(withEnvironment(['LOCAL_INGRESS_LISTEN_IP' => '192.168.1.10'], fn (): array => (new Ingress('traefik:v3.6', '/data'))->openToLocalNetwork()->composeEnvironment()))->toBe([
            'LOCAL_INGRESS_DATA_DIR' => '/data',
            'LOCAL_INGRESS_TRAEFIK_IMAGE' => 'traefik:v3.6',
            'LOCAL_INGRESS_LISTEN_IP' => '192.168.1.10',
        ]);
});

test('the data directory follows LOCAL_INGRESS_DATA_DIR, then an absolute XDG_DATA_HOME, then HOME', function (): void {
    $home = rtrim((string) getenv('HOME'), '/');

    expect(withEnvironment(['LOCAL_INGRESS_DATA_DIR' => '/srv/ingress/', 'XDG_DATA_HOME' => '/srv/data'], Ingress::defaultDataDirectory(...)))->toBe('/srv/ingress')
        ->and(withEnvironment(['LOCAL_INGRESS_DATA_DIR' => null, 'XDG_DATA_HOME' => '/srv/data'], Ingress::defaultDataDirectory(...)))->toBe('/srv/data/local-ingress')
        ->and(withEnvironment(['LOCAL_INGRESS_DATA_DIR' => null, 'XDG_DATA_HOME' => 'relative/data'], Ingress::defaultDataDirectory(...)))->toBe($home.'/.local/share/local-ingress')
        ->and(withEnvironment(['LOCAL_INGRESS_DATA_DIR' => null, 'XDG_DATA_HOME' => null], Ingress::defaultDataDirectory(...)))->toBe($home.'/.local/share/local-ingress');
});

test('the traefik image comes from the workstation, never from a project', function (): void {
    expect(withEnvironment(['LOCAL_INGRESS_TRAEFIK_IMAGE' => 'mirror.example/traefik:v3.6'], fn (): string => (new Ingress(dataDirectory: '/data'))->traefikImage()))->toBe('mirror.example/traefik:v3.6')
        ->and(withEnvironment(['LOCAL_INGRESS_TRAEFIK_IMAGE' => null], fn (): string => (new Ingress(dataDirectory: '/data'))->traefikImage()))->toBe(Ingress::DefaultImage);
});

test('a running ingress of the same version or newer is kept, an older or unversioned one is recreated as open to the local network as it was, unless its image is out of reach', function (): void {
    $ingress = new Ingress(dataDirectory: '/data');
    $mirrored = new Ingress('mirror.example/traefik:v3.8', '/data');
    $older = ['version' => '0.1.1', 'dataDirectory' => '/data', 'listenIp' => Ingress::Loopback];

    expect($ingress->isUpToDate(Ingress::Version))->toBeTrue()
        ->and($ingress->isUpToDate('9.0.0'))->toBeTrue()
        ->and($ingress->isUpToDate('0.1.1'))->toBeFalse()
        ->and($ingress->isUpToDate(''))->toBeFalse()
        ->and($ingress->upgradeMessage(''))->toContain('an unversioned release', Ingress::Version)
        ->and($ingress->upgradeMessage('0.1.1'))->toContain('version 0.1.1')
        ->and($ingress->replacementFor([...$older, 'localNetwork' => true])->buildRestartCommand())->toContain($ingress->localNetworkComposeFile(), '--force-recreate')
        ->and($ingress->replacementFor([...$older, 'localNetwork' => false])->buildRestartCommand())->not->toContain($ingress->localNetworkComposeFile())
        ->and($mirrored->buildImageInspectCommand())->toBe(['docker', 'image', 'inspect', 'mirror.example/traefik:v3.8'])
        ->and($mirrored->buildImagePullCommand())->toBe(['docker', 'pull', 'mirror.example/traefik:v3.8'])
        ->and($mirrored->imageUnavailableMessage('0.1.1'))->toContain('version 0.1.1', Ingress::Version, 'mirror.example/traefik:v3.8', 'kept as is')
        ->and($mirrored->imageUnavailableMessage(''))->toContain('an unversioned release');
});

test('a kept ingress is only reported when it is newer than this project or reads another data directory', function (): void {
    $ingress = new Ingress(dataDirectory: '/data');

    expect($ingress->parseRunningIngress(''))->toBeNull()
        ->and($ingress->parseRunningIngress(Ingress::Version."\t/data\n"))->toBe(['version' => Ingress::Version, 'dataDirectory' => '/data', 'listenIp' => '', 'localNetwork' => false])
        ->and($ingress->parseRunningIngress("0.3.0\t/data\t0.0.0.0\t\n"))->toBe(['version' => '0.3.0', 'dataDirectory' => '/data', 'listenIp' => '0.0.0.0', 'localNetwork' => false])
        ->and($ingress->parseRunningIngress(Ingress::Version."\t/data\t127.0.0.1\ttrue\n"))->toBe(['version' => Ingress::Version, 'dataDirectory' => '/data', 'listenIp' => '127.0.0.1', 'localNetwork' => true])
        ->and($ingress->runningIngressWarnings(Ingress::Version, '/data'))->toBe([])
        ->and($ingress->runningIngressWarnings(Ingress::Version, '/data', ''))->toBe([])
        ->and($ingress->runningIngressWarnings(Ingress::Version, '/data', Ingress::EveryInterface)[0])->toContain('0.0.0.0', 'local network', 'LocalNetwork::stop()')
        ->and((new Ingress('traefik:v3.6', '/data', '192.168.1.10'))->runningIngressWarnings(Ingress::Version, '/data', '192.168.1.10'))->toBe([])
        ->and((new Ingress('traefik:v3.6', '/data', '192.168.1.10'))->runningIngressWarnings(Ingress::Version, '/data', Ingress::EveryInterface)[0])->toContain('0.0.0.0')
        ->and($ingress->runningIngressWarnings('9.0.0', '/data')[0])->toContain('version 9.0.0', 'Update ogmdev/castor-devtools in this project')
        ->and($ingress->runningIngressWarnings(Ingress::Version, '/elsewhere')[0])->toContain('/elsewhere', '/data', 'LOCAL_INGRESS_DATA_DIR');
});

test('a port held by another container names that container, its compose project and the command that frees it', function (): void {
    $ingress = new Ingress(dataDirectory: '/data');
    $holders = $ingress->parsePortHolders("acme-traefik-1\tacme\ttraefik\nlocal-ingress-traefik-1\tlocal-ingress\ttraefik\nacme-proxy\tacme\t\nstray\t\t\n");
    $message = (string) $ingress->portConflictMessage([8000 => $holders, 8443 => []]);

    expect($holders)->toBe([
        ['name' => 'acme-traefik-1', 'project' => 'acme', 'service' => 'traefik'],
        ['name' => 'acme-proxy', 'project' => 'acme', 'service' => ''],
        ['name' => 'stray', 'project' => '', 'service' => ''],
    ])
        ->and($message)->toContain('port 8000 is published by the container acme-traefik-1 of the compose project acme: docker compose --project-name acme stop traefik')
        ->and($message)->toContain('port 8000 is published by the container acme-proxy of the compose project acme: docker stop acme-proxy')
        ->and($message)->not->toContain('docker compose --project-name acme stop'.PHP_EOL)
        ->and($message)->toContain('port 8000 is published by the container stray: docker stop stray')
        ->and($ingress->portConflictMessage([8000 => [], 8443 => []]))->toBeNull()
        ->and($ingress->buildPortHoldersCommand(8443))->toContain('publish=8443');
});

test('the ingress commands target one compose project and find it by its compose labels', function (): void {
    $ingress = new Ingress(dataDirectory: '/data');
    $base = ['docker', 'compose', '--project-name', Ingress::ProjectName, '--file', $ingress->composeFile()];

    expect($ingress->buildUpCommand())->toBe([...$base, 'up', '-d', '--wait'])
        ->and($ingress->buildRestartCommand())->toBe([...$base, 'up', '-d', '--wait', '--force-recreate'])
        ->and($ingress->buildRunningCommand())->toContain('label=com.docker.compose.project='.Ingress::ProjectName, 'label=com.docker.compose.service='.Ingress::Service)
        ->and($ingress->buildNetworkInspectCommand())->toBe(['docker', 'network', 'inspect', Ingress::Network])
        ->and($ingress->buildNetworkCreateCommand())->toBe(['docker', 'network', 'create', Ingress::Network])
        ->and($ingress->composeFile())->toBeFile();
});

test('a port already taken is explained instead of the raw compose error', function (): void {
    $ingress = new Ingress(dataDirectory: '/data');

    expect($ingress->failureMessage(1, 'Bind for 127.0.0.1:8000 failed: port is already allocated'))->toContain('another process', '127.0.0.1:8000', '127.0.0.1:8443')
        ->and($ingress->failureMessage(1, 'address already in use'))->not->toContain('8444')
        ->and($ingress->openToLocalNetwork()->failureMessage(1, 'address already in use'))->toContain('127.0.0.1:8000 and 127.0.0.1:8443, and 0.0.0.0:8444 for the local network')
        ->and((string) (new Ingress('traefik:v3.6', '/data', '192.168.1.10'))->portConflictMessage([8000 => [['name' => 'stray', 'project' => '', 'service' => '']]]))->toContain('needs 192.168.1.10:8000 and 192.168.1.10:8443,')
        ->and($ingress->failureMessage(17, 'something else'))->toContain('exit code 17', 'logs traefik');
});

test('a host process holding an ingress port is named before compose fails', function (): void {
    $ingress = new Ingress(dataDirectory: '/data');

    expect($ingress->parseLsofListener("p99691\ncphp\nf5\nn127.0.0.1:8000\n", Ingress::Loopback))->toBe('php (pid 99691)')
        ->and($ingress->parseLsofListener("p68112\ncOrbStack Helper\nf174\nn127.0.0.1:8000\nf175\nn127.0.0.1:8000\np68113\ncOrbStack Network Helper\nf20\nn127.0.0.1:8000\n", Ingress::Loopback))->toBe('OrbStack Helper (pid 68112)')
        ->and($ingress->parseLsofListener("p1\ncbystander\nf3\nn*:8000\np2\ncphp\nf4\nn127.0.0.1:8000\n", Ingress::Loopback))->toBe('php (pid 2)')
        ->and($ingress->parseLsofListener('', Ingress::Loopback))->toBeNull()
        ->and($ingress->parseSsListener('LISTEN 0 511 127.0.0.1:8000 0.0.0.0:* users:(("nginx",pid=812,fd=6))', Ingress::Loopback))->toBe('nginx (pid 812)')
        ->and($ingress->parseSsListener('LISTEN 0 511 127.0.0.1:8000 0.0.0.0:*', Ingress::Loopback))->toBe('')
        ->and($ingress->parseSsListener('', Ingress::Loopback))->toBeNull()
        ->and($ingress->buildLsofListenerCommand(8000))->toBe(['lsof', '-nP', '-iTCP:8000', '-sTCP:LISTEN', '-Fpcn'])
        ->and($ingress->hostPortConflictMessage([8000 => 'php (pid 99691)', 8443 => '']))->toContain(
            'port 8000 is held by php (pid 99691)',
            'port 8443 is held by a process that could not be named',
        )
        ->and($ingress->hostPortConflictMessage([]))->toBeNull();
});

test('a process on an address the ingress does not publish is no conflict, and does not hide the one that is', function (): void {
    foreach ([
        'the ipv6 loopback' => ['[::1]', Ingress::Loopback, false],
        'the ipv6 loopback, port open to the local network' => ['[::1]', Ingress::EveryInterface, false],
        'another address' => ['192.168.1.10', Ingress::Loopback, false],
        'an ipv4 address, port open to the local network' => ['127.0.0.1', Ingress::EveryInterface, true],
        'the address set for the workstation' => ['192.168.1.10', '192.168.1.10', true],
        'the ipv4 loopback seen from an ipv6 socket' => ['[::ffff:127.0.0.1]', Ingress::Loopback, true],
        'every interface' => ['*', Ingress::Loopback, true],
        'every ipv4 interface' => ['0.0.0.0', Ingress::Loopback, true],
        'every ipv6 interface and no ipv4 one' => ['[::]', Ingress::Loopback, false],
    ] as $case => [$listening, $ingressAddress, $conflicts]) {
        $ingress = new Ingress(dataDirectory: '/data');
        $lsof = "p1\ncbystander\nf3\nn[2001:db8::1]:8000\np2\ncphp\nf4\nn{$listening}:8000\n";
        $ss = "LISTEN 0 511 [2001:db8::1]:8000 [::]:* users:((\"bystander\",pid=1,fd=3))\nLISTEN 0 511 {$listening}:8000 0.0.0.0:* users:((\"php\",pid=2,fd=4))\n";

        expect($ingress->parseLsofListener($lsof, $ingressAddress))->toBe($conflicts ? 'php (pid 2)' : null, $case)
            ->and($ingress->parseSsListener($ss, $ingressAddress))->toBe($conflicts ? 'php (pid 2)' : null, $case);
    }
});

test('a port is taken only when the ingress could not listen on its address, whoever holds it', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    assert($listener !== false);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);

    expect(Ingress::isTaken(Ingress::Loopback, $port))->toBeTrue()
        ->and(Ingress::isTaken('192.0.2.1', $port))->toBeFalse();

    fclose($listener);

    expect(Ingress::isTaken(Ingress::Loopback, $port))->toBeFalse();
});

test('a taken port is recognised under a libc that words the error its own way, and no other error passes for it', function (): void {
    foreach ([
        'macOS' => ['Address already in use', "Can't assign requested address"],
        'glibc' => ['Address already in use', 'Cannot assign requested address'],
        'musl' => ['Address in use', 'Address not available'],
    ] as $case => [$addressInUse, $addressOfAnotherMachine]) {
        expect(Ingress::meansAddressInUse($addressInUse, $addressInUse))->toBeTrue($case)
            ->and(Ingress::meansAddressInUse($addressOfAnotherMachine, $addressInUse))->toBeFalse($case)
            ->and(Ingress::meansAddressInUse('Permission denied', $addressInUse))->toBeFalse($case)
            ->and(Ingress::meansAddressInUse('', $addressInUse))->toBeFalse($case)
            ->and(Ingress::meansAddressInUse($addressInUse, null))->toBeFalse($case);
    }
});

test('a port any container publishes, the ingress included, or that docker could not read, is not probed on the host', function (): void {
    $published = [8000 => "local-ingress-traefik-1\tlocal-ingress\ttraefik\n", 8443 => "\n", 8444 => null];

    expect((new Ingress(dataDirectory: '/data'))->portsNoContainerPublishes($published))->toBe([8443]);
});

test('the ports of this machine say nothing of an engine that runs on another one, where a tunnel to the ingress would pass for a conflict', function (): void {
    foreach ([
        'the socket of the engine' => ['unix:///var/run/docker.sock', true],
        'the pipe of Docker Desktop' => ['npipe:////./pipe/docker_engine', true],
        'a port of this machine' => ['tcp://127.0.0.1:2375', true],
        'a port of this machine, by name' => ['tcp://localhost:2375', true],
        'a machine reached over ssh' => ['ssh://me@devbox', false],
        'a machine reached over tcp' => ['tcp://192.168.1.20:2376', false],
        'a machine whose name starts like this one' => ['tcp://localhost.example.com:2376', false],
        'an engine docker does not locate' => [null, false],
    ] as $case => [$engineAddress, $onThisMachine]) {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        assert($listener !== false);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);

        expect(Ingress::isEngineOnThisMachine($engineAddress))->toBe($onThisMachine, $case);

        if (! $onThisMachine) {
            expect((new Ingress(dataDirectory: '/data', listenIp: Ingress::Loopback))->hostPortListeners([$port => ''], $engineAddress))->toBe([], $case);
        }

        fclose($listener);
    }
});
