<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\CertificateAuthority;
use Ogmdev\CastorDevtools\FindingSeverity;

function certificateAuthority(): CertificateAuthority
{
    return new CertificateAuthority(sampleProject());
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

test('the wsl advice imports the mkcert authority into the windows user store', function (): void {
    expect(certificateAuthority()->wslCertificateTrustAdvice())->toContain('certutil.exe -user -addstore -f Root', 'wslpath -w', 'mkcert -CAROOT')
        ->and(certificateAuthority()->buildWindowsUserStoreImportCommand('C:\rootCA.pem'))->toBe(['certutil.exe', '-user', '-addstore', '-f', 'Root', 'C:\rootCA.pem']);
});

test('the windows store is matched on the sha1 of the authority, not on its name', function (): void {
    $der = 'the certificate bytes';
    $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 16, "\n")."-----END CERTIFICATE-----\n";
    $listing = 'Cert Hash(sha1): '.strtoupper(implode(' ', str_split(sha1($der), 2)))."\n";

    expect(certificateAuthority()->fingerprint($pem))->toBe(sha1($der))
        ->and(certificateAuthority()->fingerprint('not a certificate'))->toBeNull()
        ->and(certificateAuthority()->isWindowsCaTrusted($listing, sha1($der)))->toBeTrue()
        ->and(certificateAuthority()->isWindowsCaTrusted("Issuer: CN=mkcert\n", sha1($der)))->toBeFalse();
});

test('a certificate authority the system does not trust is reported with the command that trusts it', function (): void {
    $untrusted = certificateAuthority()->findingsFor(true, false);
    $trusted = certificateAuthority()->findingsFor(true, true);
    $missing = certificateAuthority()->findingsFor(false, null);
    $untrustedByWindows = certificateAuthority()->findingsFor(true, true, false);
    $outOfReachOfMkcert = certificateAuthority()->findingsFor(true, false, mkcertManagesSystemStore: false);
    $unreadable = certificateAuthority()->findingsFor(true, null, authorityReadable: false);

    expect($untrusted)->toHaveCount(1)
        ->and($untrusted[0]->severity)->toBe(FindingSeverity::Warning)
        ->and($untrusted[0]->remedy)->toContain('mkcert -install')
        ->and($trusted)->toHaveCount(1)
        ->and($trusted[0]->needsAction())->toBeFalse()
        ->and(certificateAuthority()->findingsFor(true, null))->toBe([])
        ->and($unreadable)->toHaveCount(1)
        ->and($unreadable[0]->severity)->toBe(FindingSeverity::Unknown)
        ->and($unreadable[0]->detail)->toStartWith('not checked: the rootCA.pem of mkcert cannot be read')
        ->and($missing)->toHaveCount(1)
        ->and($missing[0]->remedy)->toContain('"castor env:tls"')
        ->and($untrustedByWindows)->toHaveCount(1)
        ->and($untrustedByWindows[0]->subject)->toBe('Certificate authority (Windows)')
        ->and(certificateAuthority()->findingsFor(true, false, false))->toHaveCount(2)
        ->and($outOfReachOfMkcert)->toHaveCount(1)
        ->and($outOfReachOfMkcert[0]->remedy)->toContain('rootCA.pem')->not()->toContain('mkcert -install')
        ->and(certificateAuthority()->buildSystemTrustCommand('/ca/rootCA.pem'))->toBe(['security', 'verify-cert', '-l', '-L', '-p', 'ssl', '-c', '/ca/rootCA.pem']);
});

test('a certificate signed by a previous authority is reported even when the system trusts the current one', function (): void {
    $previous = issuedCertificate('previous authority');
    $current = issuedCertificate('current authority');
    $served = issuedCertificate('acme.localhost', $previous)['certificate'];
    $findings = certificateAuthority()->findingsFor(true, true, certificateSignedByAuthority: false);

    expect(certificateAuthority()->isCertificateSignedBy($served, $current['certificate']))->toBeFalse()
        ->and(certificateAuthority()->isCertificateSignedBy($served, $previous['certificate']))->toBeTrue()
        ->and(certificateAuthority()->isCertificateSignedBy('', $current['certificate']))->toBeNull()
        ->and($findings)->toHaveCount(1)
        ->and($findings[0]->remedy)->toContain('"castor env:tls"');
});
