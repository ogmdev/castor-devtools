<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use function Castor\capture;
use function Castor\context;
use function Castor\exit_code;
use function Castor\io;
use function Castor\run;

final readonly class CertificateAuthority
{
    private const array MkcertLinuxAnchorDirectories = [
        '/etc/pki/ca-trust/source/anchors',
        '/usr/local/share/ca-certificates',
        '/etc/ca-certificates/trust-source/anchors',
        '/usr/share/pki/trust/anchors',
    ];

    private Project $project;

    public function __construct(?Project $project = null)
    {
        $this->project = $project ?? CurrentProject::get();
    }

    public function trust(): void
    {
        $process = run(['mkcert', '-install'], InteractiveContext::whenSupported()->withAllowFailure());

        if (($process->getExitCode() ?? 1) === 0) {
            return;
        }

        io()->warning('The mkcert authority could not be added to the local trust stores: run "mkcert -install", otherwise browsers will reject the certificate.');
    }

    public function trustOnWindows(bool $quietWhenTrusted = false): void
    {
        $pemPath = $this->pemPath();

        if ($pemPath === null || ! Shell::hasBinary('certutil.exe')) {
            io()->writeln($this->wslCertificateTrustAdvice());

            return;
        }

        $windowsPemPath = capture(['wslpath', '-w', $pemPath], onFailure: '');

        if ($windowsPemPath === '') {
            io()->writeln($this->wslCertificateTrustAdvice());

            return;
        }

        $fingerprint = $this->fingerprint(Shell::readableFileContents($pemPath) ?? '');
        $store = run($this->buildWindowsRootStoreQueryCommand(), context()->withAllowFailure()->withQuiet());

        if ($fingerprint !== null && $this->isWindowsCaTrusted($store->getOutput(), $fingerprint)) {
            if (! $quietWhenTrusted) {
                io()->writeln('The mkcert authority is already in the Windows user store: Windows browsers trust the vhosts.');
            }

            return;
        }

        io()->writeln('Importing the mkcert authority into the Windows user store: Windows asks for a confirmation, accept it.');

        $import = run($this->buildWindowsUserStoreImportCommand($windowsPemPath), InteractiveContext::whenSupported()->withAllowFailure());

        if (($import->getExitCode() ?? 1) !== 0) {
            io()->warning('Windows import cancelled: the confirmation was refused, or the certificate is not reachable from Windows.');
            io()->writeln($this->wslCertificateTrustAdvice());

            return;
        }

        io()->success('Windows accepted the mkcert authority: the vhosts answer over https without warning.');
        io()->writeln($this->firefoxWindowsAdvice());
    }

    /**
     * @return list<Finding>
     */
    public function findings(string $certificateFile): array
    {
        $pemPath = $this->pemPath();

        if ($pemPath === null) {
            return $this->findingsFor(false, null);
        }

        $pem = Shell::readableFileContents($pemPath);

        if ($pem === null) {
            return $this->findingsFor(true, null, authorityReadable: false);
        }

        return $this->findingsFor(
            true,
            $this->isTrustedBySystem($pemPath, $pem),
            Shell::isWsl() ? $this->isTrustedByWindows($pem) : null,
            $this->isCertificateSignedBy(Shell::readableFileContents($certificateFile) ?? '', $pem),
            $this->mkcertManagesSystemStore(),
        );
    }

    /**
     * @return list<Finding>
     */
    public function findingsFor(
        bool $authorityFound,
        ?bool $trustedBySystem,
        ?bool $trustedByWindows = null,
        ?bool $certificateSignedByAuthority = null,
        bool $mkcertManagesSystemStore = true,
        bool $authorityReadable = true,
    ): array {
        if (! $authorityFound) {
            return [$this->missingCertificateAuthorityFinding()];
        }

        if (! $authorityReadable) {
            return [$this->unreadableCertificateAuthorityFinding()];
        }

        $warnings = [
            ...($certificateSignedByAuthority === false ? [$this->certificateOfAnotherAuthorityFinding()] : []),
            ...($trustedBySystem === false ? [$this->authorityUntrustedBySystemFinding($mkcertManagesSystemStore)] : []),
            ...($trustedByWindows === false ? [$this->authorityUntrustedByWindowsFinding()] : []),
        ];

        if ($warnings !== []) {
            return $warnings;
        }

        return $trustedBySystem === true
            ? [Finding::ok('Certificate authority', 'the system trusts the mkcert authority.')]
            : [];
    }

    public function isCertificateSignedBy(string $certificatePem, string $authorityPem): ?bool
    {
        if (! function_exists('openssl_x509_verify')) {
            return null;
        }

        return match (@openssl_x509_verify($certificatePem, $authorityPem)) {
            1 => true,
            0 => false,
            default => null,
        };
    }

    public function fingerprint(string $pemContents): ?string
    {
        if (preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pemContents, $matches) !== 1) {
            return null;
        }

        $der = base64_decode((string) preg_replace('/\s+/', '', $matches[1]), true);

        return $der === false || $der === '' ? null : sha1($der);
    }

    public function isWindowsCaTrusted(string $rootStoreOutput, string $fingerprint): bool
    {
        return str_contains(
            strtolower((string) preg_replace('/\s+/', '', $rootStoreOutput)),
            strtolower($fingerprint),
        );
    }

    /**
     * @return list<string>
     */
    public function buildWindowsUserStoreImportCommand(string $windowsPemPath): array
    {
        return ['certutil.exe', '-user', '-addstore', '-f', 'Root', $windowsPemPath];
    }

    /**
     * @return list<string>
     */
    public function buildWindowsRootStoreQueryCommand(): array
    {
        return ['certutil.exe', '-user', '-store', 'Root'];
    }

    /**
     * @return list<string>
     */
    public function buildSystemTrustCommand(string $pemPath): array
    {
        return ['security', 'verify-cert', '-l', '-L', '-p', 'ssl', '-c', $pemPath];
    }

    public function firefoxWindowsAdvice(): string
    {
        return 'Firefox on Windows keeps its own trust store: enable security.enterprise_roots.enabled in about:config so it follows the mkcert authority.';
    }

    public function wslCertificateTrustAdvice(): string
    {
        return 'WSL workstation: the mkcert authority lives in Linux. For Windows browsers, import it into the Windows user store from this shell: certutil.exe -user -addstore -f Root "$(wslpath -w "$(mkcert -CAROOT)/rootCA.pem")"';
    }

    private function pemPath(): ?string
    {
        $caRoot = capture(['mkcert', '-CAROOT'], onFailure: '');

        if ($caRoot === '') {
            return null;
        }

        $pemPath = $caRoot.'/rootCA.pem';

        return is_file($pemPath) ? $pemPath : null;
    }

    private function certificateOfAnotherAuthorityFinding(): Finding
    {
        return new Finding(
            subject: 'TLS certificates',
            severity: FindingSeverity::Warning,
            detail: 'signed by another authority than the current one of mkcert: browsers reject them, unless they still trust the previous one.',
            remedy: sprintf('Issue them again with "%s".', $this->project->task(TaskKey::Tls)),
            effort: 'one command, a few seconds',
            documentationUrl: $this->project->setupDocumentationUrl,
        );
    }

    private function missingCertificateAuthorityFinding(): Finding
    {
        return new Finding(
            subject: 'Certificate authority',
            severity: FindingSeverity::Warning,
            detail: 'the certificates are in place but mkcert has no authority on this workstation: browsers reject them.',
            remedy: sprintf('Run "mkcert -install", then "%s".', $this->project->task(TaskKey::Tls)),
            effort: 'two commands, a minute',
            documentationUrl: $this->project->setupDocumentationUrl,
        );
    }

    private function unreadableCertificateAuthorityFinding(): Finding
    {
        return new Finding(
            subject: 'Certificate authority',
            severity: FindingSeverity::Unknown,
            detail: 'not checked: the rootCA.pem of mkcert cannot be read, so nothing tells whether the system trusts it or whether it signed the certificates.',
            remedy: sprintf('Make "$(mkcert -CAROOT)/rootCA.pem" readable by your user, then run "%s" again.', $this->project->task(TaskKey::Doctor)),
            documentationUrl: $this->project->setupDocumentationUrl,
        );
    }

    private function authorityUntrustedBySystemFinding(bool $mkcertManagesSystemStore): Finding
    {
        return new Finding(
            subject: 'Certificate authority',
            severity: FindingSeverity::Warning,
            detail: 'the system does not trust the mkcert authority: browsers and curl reject the certificates of the vhosts.',
            remedy: $mkcertManagesSystemStore
                ? 'Run "mkcert -install", then restart the browser.'
                : 'mkcert cannot write to the system store of this Linux: add "$(mkcert -CAROOT)/rootCA.pem" to it the way the distribution documents.',
            effort: $mkcertManagesSystemStore ? 'one command, it may ask for the session password' : 'a few minutes',
            documentationUrl: $this->project->setupDocumentationUrl,
        );
    }

    private function authorityUntrustedByWindowsFinding(): Finding
    {
        return new Finding(
            subject: 'Certificate authority (Windows)',
            severity: FindingSeverity::Warning,
            detail: 'Windows does not trust the mkcert authority: a browser running on Windows rejects the certificates of the vhosts.',
            remedy: $this->wslCertificateTrustAdvice(),
            effort: 'one command, a Windows confirmation',
            documentationUrl: $this->project->setupDocumentationUrl,
        );
    }

    private function isTrustedBySystem(string $pemPath, string $pem): ?bool
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => exit_code($this->buildSystemTrustCommand($pemPath), context()->withQuiet()) === 0,
            'Linux' => $this->isTrustedByOpenSsl($pem),
            default => null,
        };
    }

    private function mkcertManagesSystemStore(): bool
    {
        return PHP_OS_FAMILY !== 'Linux'
            || array_any(self::MkcertLinuxAnchorDirectories, static fn (string $directory): bool => is_dir($directory));
    }

    private function isTrustedByOpenSsl(string $pem): ?bool
    {
        if (! function_exists('openssl_x509_checkpurpose')) {
            return null;
        }

        $stores = $this->openSslTrustStores();

        if ($stores === []) {
            return null;
        }

        $trusted = @openssl_x509_checkpurpose($pem, X509_PURPOSE_ANY, $stores);

        return is_bool($trusted) ? $trusted : null;
    }

    /**
     * @return list<string>
     */
    private function openSslTrustStores(): array
    {
        $locations = openssl_get_cert_locations();

        return array_values(array_filter([
            $locations['default_cert_file'],
            $locations['default_cert_dir'],
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
            '/etc/ssl/certs',
        ], file_exists(...)));
    }

    private function isTrustedByWindows(string $pem): ?bool
    {
        $fingerprint = $this->fingerprint($pem);

        if ($fingerprint === null || ! Shell::hasBinary('certutil.exe')) {
            return null;
        }

        $store = run($this->buildWindowsRootStoreQueryCommand(), context()->withAllowFailure()->withQuiet());

        return $store->isSuccessful() ? $this->isWindowsCaTrusted($store->getOutput(), $fingerprint) : null;
    }
}
