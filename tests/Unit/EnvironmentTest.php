<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\Assets;
use Ogmdev\CastorDevtools\Environment;
use Ogmdev\CastorDevtools\FindingSeverity;
use Ogmdev\CastorDevtools\Ingress;
use Ogmdev\CastorDevtools\VhostAnswer;
use Symfony\Component\Yaml\Yaml;

/**
 * @param  array<string, mixed>  $overrides
 */
function environment(array $overrides = [], ?string $dataDirectory = null): Environment
{
    return new Environment(sampleProject($overrides), new Ingress(dataDirectory: $dataDirectory ?? '/data'));
}

function environmentWithTls(bool $tls): Environment
{
    $directory = temporaryDirectory('castor-devtools-tls');
    $environment = environment(dataDirectory: $directory);
    $environment->prepareTlsDirectories();

    if ($tls) {
        foreach ([$environment->certificateFile(), $environment->keyFile(), $environment->tlsDynamicFile(), $environment->redirectFile()] as $file) {
            touch($file);
        }
    }

    return $environment;
}

/**
 * @param  array{certificate: string, key: string}|null  $authority
 * @return array{certificate: string, key: string}
 */
function issuedCertificate(string $commonName, ?array $authority = null): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]) ?: throw new RuntimeException('no key');
    $request = openssl_csr_new(['commonName' => $commonName], $key);
    $request instanceof OpenSSLCertificateSigningRequest || throw new RuntimeException('no signing request');
    $certificate = openssl_csr_sign($request, $authority['certificate'] ?? null, $authority['key'] ?? $key, 1) ?: throw new RuntimeException('no certificate');

    openssl_x509_export($certificate, $certificatePem);
    openssl_pkey_export($key, $keyPem);

    return ['certificate' => $certificatePem, 'key' => $keyPem];
}

test('urls target the shared ingress entrypoints', function (): void {
    expect(environment()->serviceUrl('app'))->toBe('http://app.acme.localhost:8000')
        ->and(environment()->httpsServiceUrl('www'))->toBe('https://www.acme.localhost:8443')
        ->and(environment(['subdomainPaths' => ['app' => '/health']])->urls(tls: true))->toBe([
            'app' => 'https://app.acme.localhost:8443/health',
            'www' => 'https://www.acme.localhost:8443',
            'vite' => 'https://vite.acme.localhost:8443',
        ]);
});

test('probes reach the vhost on the loopback with the host header a browser sends', function (): void {
    expect(environment()->buildHttpsCheckCommand('www'))->toContain('--resolve', 'www.acme.localhost:8443:127.0.0.1', 'https://www.acme.localhost:8443');
});

test('a php fatal error behind a 200 is told from a page that answers', function (): void {
    $descriptions = array_map(static fn (string $output): string => VhostAnswer::fromCurl($output)->describe(), [
        'html errors' => "<br />\n<b>Fatal error</b>:  Uncaught TypeError: App\\Provider::__construct()\n200",
        'text errors' => "PHP Fatal error:  Uncaught TypeError\n\nFatal error: Uncaught TypeError\n500",
        'a page quoting one' => "<p>What does \"Fatal error: Uncaught\" mean?</p>\n200",
        'no body' => "\n302",
        'status alone' => '301',
        'no answer' => "\n000",
        'no container behind the ingress' => "404 page not found\n\n404",
        'a missing page of the application' => "<h1>404 page not found</h1>\n404",
    ]);

    expect($descriptions)->toBe([
        'html errors' => 'HTTP 200, with a PHP fatal error in the page',
        'text errors' => 'HTTP 500, with a PHP fatal error in the page',
        'a page quoting one' => 'HTTP 200',
        'no body' => 'HTTP 302',
        'status alone' => 'HTTP 301',
        'no answer' => 'unreachable',
        'no container behind the ingress' => 'HTTP 404 of the ingress, no container is routed',
        'a missing page of the application' => 'HTTP 404',
    ]);
});

test('a stopped stack blocks even though the ingress answers for it, and a single stopped service is only to watch', function (): void {
    $unrouted = VhostAnswer::fromCurl("404 page not found\n\n404");
    [$stopped] = environment()->vhostFindingsFor(['app' => $unrouted, 'www' => $unrouted]);
    [$partial] = environment()->vhostFindingsFor(['app' => VhostAnswer::fromCurl("ok\n200"), 'www' => $unrouted]);

    expect($stopped->severity)->toBe(FindingSeverity::Blocking)
        ->and($stopped->detail)->toContain('no container serves: app, www.')
        ->and($stopped->remedy)->toContain('"castor docker:start"')
        ->and($partial->severity)->toBe(FindingSeverity::Warning)
        ->and($partial->detail)->toContain('no container serves: www.');
});

test('the doctor blocks on a vhost whose page is a php fatal error', function (): void {
    $findings = environment()->vhostFindingsFor([
        'app' => VhostAnswer::fromCurl("<b>Fatal error</b>:  Uncaught\n200"),
        'www' => VhostAnswer::fromCurl("\n000"),
        'api' => VhostAnswer::fromCurl("ok\n200"),
    ]);

    expect(array_column($findings, 'severity'))->toBe([FindingSeverity::Blocking, FindingSeverity::Blocking])
        ->and(array_column($findings, 'detail'))->toBe(['no answer from: www.', 'PHP fatal error in the page of: app.'])
        ->and($findings[1]->remedy)->toContain('docker:logs --service=php-app');
});

test('certificates and dynamic files are named after the project domain', function (): void {
    $environment = environment();

    expect($environment->certificateFile())->toBe('/data/certs/acme.localhost.pem')
        ->and($environment->keyFile())->toBe('/data/certs/acme.localhost.key.pem')
        ->and($environment->tlsDynamicFile())->toBe('/data/dynamic/acme.localhost-tls.yaml')
        ->and($environment->redirectFile())->toBe('/data/dynamic/acme.localhost-redirect.yaml')
        ->and(Yaml::parse($environment->buildTlsDynamicConfig()))->toBe(['tls' => ['certificates' => [[
            'certFile' => '/etc/traefik/certs/acme.localhost.pem',
            'keyFile' => '/etc/traefik/certs/acme.localhost.key.pem',
        ]]]]);
});

test('each project redirects only its own domain, so two projects never collide on the shared ingress', function (): void {
    $acme = Yaml::parse(environment()->buildHttpsRedirectConfig());
    $other = environment(['domain' => 'other.localhost'])->buildHttpsRedirectConfig();

    expect($acme)->toBe(['http' => [
        'routers' => ['https-redirect-acme-localhost' => [
            'rule' => 'HostRegexp(`^(?:[^.]+\.)?acme\.localhost$`)',
            'entryPoints' => ['web'],
            'priority' => 1000,
            'middlewares' => ['https-redirect-acme-localhost'],
            'service' => 'noop@internal',
        ]],
        'middlewares' => ['https-redirect-acme-localhost' => ['redirectScheme' => ['scheme' => 'https', 'port' => '8443', 'permanent' => true]]],
    ]])
        ->and($other)->toContain('https-redirect-other-localhost:')
        ->and($other)->not()->toContain('acme');
});

test('the redirect host pattern matches the domain and the one level of subdomains the certificate covers', function (): void {
    preg_match('/HostRegexp\(`(.+)`\)/', Yaml::parse(environment()->buildHttpsRedirectConfig())['http']['routers']['https-redirect-acme-localhost']['rule'], $rule);
    $pattern = '/'.($rule[1] ?? 'no rule').'/';

    expect(preg_match($pattern, 'app.acme.localhost'))->toBe(1)
        ->and(preg_match($pattern, 'acme.localhost'))->toBe(1)
        ->and(preg_match($pattern, 'app.notacme.localhost'))->toBe(0)
        ->and(preg_match($pattern, 'acme.localhost.evil'))->toBe(0)
        ->and(preg_match($pattern, 'a.b.acme.localhost'))->toBe(0);
});

test('tls counts as configured only when the four files exist', function (): void {
    expect(environmentWithTls(true)->isTlsConfigured())->toBeTrue()
        ->and(environmentWithTls(false)->isTlsConfigured())->toBeFalse();
});

test('the hosts line declares every subdomain and is appended on a line of its own', function (): void {
    $environment = environment();
    $line = '127.0.0.1 app.acme.localhost www.acme.localhost vite.acme.localhost';

    expect($environment->buildHostsLine())->toBe($line)
        ->and($environment->buildHostsAppendCommand("127.0.0.1 localhost\n"))
        ->toBe("printf '%s' ".escapeshellarg($line."\n").' | sudo tee -a /etc/hosts > /dev/null')
        ->and($environment->buildHostsAppendCommand('255.255.255.255 broadcasthost'))
        ->toBe("printf '%s' ".escapeshellarg("\n".$line."\n").' | sudo tee -a /etc/hosts > /dev/null');
});

test('hosts detection ignores comments and names that only contain a subdomain', function (): void {
    $hosts = "# 127.0.0.1 app.acme.localhost\n127.0.0.1 xwww.acme.localhost\n127.0.0.1\tvite.acme.localhost # dev server\n";

    expect(environment()->missingFromHostsFile($hosts))->toBe(['app.acme.localhost', 'www.acme.localhost']);
});

test('the vite dev server joins the shared network, opts in and is routed by its project name', function (): void {
    $directory = temporaryDirectory('castor-devtools-assets');
    $command = (new Assets($directory, environmentWithTls(true), sampleProject()))->buildDockerRunCommand('dev', user: '1234:1234');
    $image = array_search('node:26-alpine', $command, true);

    expect(array_slice($command, (int) $image - 12, 12))->toBe([
        '--network', 'local-ingress',
        '-e', 'VITE_DEV_SERVER_ORIGIN=https://vite.acme.localhost:8443',
        '--label', 'local-ingress.enable=true',
        '--label', 'traefik.http.routers.acme-vite.rule=Host(`vite.acme.localhost`)',
        '--label', 'traefik.http.routers.acme-vite.entrypoints=web,websecure',
        '--label', 'traefik.http.services.acme-vite.loadbalancer.server.port=5173',
    ])
        ->and($command)->not()->toContain('-p')
        ->and((new Assets($directory, environmentWithTls(true), sampleProject()))->buildDockerRunCommand('build'))->not()->toContain('--network');
});

test('without certificates the vite dev server is served over http like the pages', function (): void {
    expect(environmentWithTls(false)->viteDevServerOrigin())->toBe('http://vite.acme.localhost:8000')
        ->and(environmentWithTls(true)->viteDevServerOrigin())->toBe('https://vite.acme.localhost:8443')
        ->and(environment(['viteSubdomain' => null])->viteContainerOptions())->toBe([]);
});

test('mkcert install advice and command match the workstation platform', function (): void {
    $environment = environment();

    expect($environment->mkcertInstallAdvice(true, 'Linux'))->toContain('apt install mkcert libnss3-tools', '"castor env:tls"')
        ->and($environment->mkcertInstallAdvice(false, 'Darwin'))->toContain('brew install mkcert')
        ->and($environment->mkcertInstallAdvice(false, 'Linux', hasApt: false))->toContain('your package manager', 'github.com/FiloSottile/mkcert')
        ->and($environment->mkcertInstallAdvice(false, 'Windows'))->toContain('github.com/FiloSottile/mkcert')
        ->and($environment->mkcertInstallCommand(false, 'Linux', hasApt: true, hasBrew: false))->toBe(['sudo', 'apt-get', 'install', '-y', 'mkcert', 'libnss3-tools'])
        ->and($environment->mkcertInstallCommand(false, 'Darwin', hasApt: false, hasBrew: true))->toBe(['brew', 'install', 'mkcert'])
        ->and($environment->mkcertInstallCommand(false, 'Darwin', hasApt: false, hasBrew: false))->toBeNull();
});

test('wsl advices route the mkcert authority and the hosts to windows', function (): void {
    $environment = environment();

    expect($environment->windowsHostsAdvice())->toContain('C:\Windows\System32\drivers\etc\hosts')
        ->and($environment->wslCertificateTrustAdvice())->toContain('certutil.exe -user -addstore -f Root', 'wslpath -w', 'mkcert -CAROOT')
        ->and($environment->buildWindowsUserStoreImportCommand('C:\rootCA.pem'))->toBe(['certutil.exe', '-user', '-addstore', '-f', 'Root', 'C:\rootCA.pem']);
});

test('the windows store is matched on the sha1 of the authority, not on its name', function (): void {
    $der = 'the certificate bytes';
    $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 16, "\n")."-----END CERTIFICATE-----\n";
    $listing = 'Cert Hash(sha1): '.strtoupper(implode(' ', str_split(sha1($der), 2)))."\n";

    expect(environment()->certificateAuthorityFingerprint($pem))->toBe(sha1($der))
        ->and(environment()->certificateAuthorityFingerprint('not a certificate'))->toBeNull()
        ->and(environment()->isWindowsCaTrusted($listing, sha1($der)))->toBeTrue()
        ->and(environment()->isWindowsCaTrusted("Issuer: CN=mkcert\n", sha1($der)))->toBeFalse();
});

test('the ownership repair hands the directories back to the current user', function (): void {
    expect(environment()->buildTlsDirectoryOwnershipCommand('501:20', ['/a', '/b']))->toBe(['sudo', 'chown', '-R', '501:20', '/a', '/b'])
        ->and(environment()->tlsDirectoryOwnershipAdvice(['/a', '/b']))->toContain('sudo chown -R "$(id -u):$(id -g)" /a /b');
});

test('the tls findings report missing certificates as blocking with the remedy', function (): void {
    [$missing] = environmentWithTls(false)->tlsFindings();
    [$present] = environmentWithTls(true)->tlsFindings();

    expect($missing->needsAction())->toBeTrue()
        ->and($missing->remedy)->toContain('"castor env:tls"')
        ->and($present->needsAction())->toBeFalse();
});

test('a certificate authority the system does not trust is reported with the command that trusts it', function (): void {
    $untrusted = environment()->certificateAuthorityFindingsFor(true, false);
    $trusted = environment()->certificateAuthorityFindingsFor(true, true);
    $missing = environment()->certificateAuthorityFindingsFor(false, null);
    $untrustedByWindows = environment()->certificateAuthorityFindingsFor(true, true, false);
    $outOfReachOfMkcert = environment()->certificateAuthorityFindingsFor(true, false, mkcertManagesSystemStore: false);

    expect($untrusted)->toHaveCount(1)
        ->and($untrusted[0]->severity)->toBe(FindingSeverity::Warning)
        ->and($untrusted[0]->remedy)->toContain('mkcert -install')
        ->and($trusted)->toHaveCount(1)
        ->and($trusted[0]->needsAction())->toBeFalse()
        ->and(environment()->certificateAuthorityFindingsFor(true, null))->toBe([])
        ->and($missing)->toHaveCount(1)
        ->and($missing[0]->remedy)->toContain('"castor env:tls"')
        ->and($untrustedByWindows)->toHaveCount(1)
        ->and($untrustedByWindows[0]->subject)->toBe('Certificate authority (Windows)')
        ->and(environment()->certificateAuthorityFindingsFor(true, false, false))->toHaveCount(2)
        ->and($outOfReachOfMkcert)->toHaveCount(1)
        ->and($outOfReachOfMkcert[0]->remedy)->toContain('rootCA.pem')->not()->toContain('mkcert -install')
        ->and(environment()->buildSystemTrustCommand('/ca/rootCA.pem'))->toBe(['security', 'verify-cert', '-l', '-L', '-p', 'ssl', '-c', '/ca/rootCA.pem']);
});

test('a certificate signed by a previous authority is reported even when the system trusts the current one', function (): void {
    $previous = issuedCertificate('previous authority');
    $current = issuedCertificate('current authority');
    $served = issuedCertificate('acme.localhost', $previous)['certificate'];
    $findings = environment()->certificateAuthorityFindingsFor(true, true, certificateSignedByAuthority: false);

    expect(environment()->isCertificateSignedBy($served, $current['certificate']))->toBeFalse()
        ->and(environment()->isCertificateSignedBy($served, $previous['certificate']))->toBeTrue()
        ->and(environment()->isCertificateSignedBy('', $current['certificate']))->toBeNull()
        ->and($findings)->toHaveCount(1)
        ->and($findings[0]->remedy)->toContain('"castor env:tls"');
});

test('a workstation without mkcert is told the authority was not checked, not that browsers reject it', function (): void {
    $environment = environmentWithTls(true);
    $path = getenv('PATH');
    putenv('PATH=/nonexistent');

    try {
        $findings = $environment->certificateAuthorityFindings();
    } finally {
        putenv('PATH='.$path);
    }

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->severity)->toBe(FindingSeverity::Unknown)
        ->and($findings[0]->remedy)->toContain('mkcert is required')->not()->toContain('mkcert -install');
});
