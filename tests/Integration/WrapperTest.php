<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

const WrapperScript = __DIR__.'/../../wrapper/castor';
const FakeCastorBinary = __DIR__.'/../Fixtures/fake-castor/castor';

final readonly class WrapperSandbox
{
    public string $project;

    public string $temporaryFiles;

    public function __construct(public string $root)
    {
        $this->project = $root.'/project';
        $this->temporaryFiles = $root.'/tmp';

        mkdir($this->project.'/.castor/bin', 0777, true);
        mkdir($this->temporaryFiles);
        copy(WrapperScript, $this->project.'/castor');
        copy(FakeCastorBinary, $this->project.'/.castor/bin/castor');
        chmod($this->project.'/castor', 0755);
        chmod($this->project.'/.castor/bin/castor', 0755);
    }

    public function home(string $name, bool $withDockerConfig = false): string
    {
        $home = $this->root.'/'.$name;
        mkdir($home);

        if ($withDockerConfig) {
            mkdir($home.'/.docker');
        }

        return $home;
    }

    public function cacheWithoutHome(): string
    {
        return $this->temporaryFiles.'/castor-'.posix_getuid();
    }

    public function dockerConfigWithoutHome(): string
    {
        return $this->temporaryFiles.'/castor-'.posix_getuid().'-docker';
    }

    /**
     * @param  array<string, string|false>  $environment
     * @return array{CASTOR_CACHE_DIR: string, DOCKER_CONFIG: string}
     */
    public function whatCastorReceivesWithReadOnlyHome(string $home, array $environment = []): array
    {
        chmod($home, 0555);

        try {
            return $this->whatCastorReceives(['HOME' => $home, ...$environment]);
        } finally {
            chmod($home, 0755);
        }
    }

    /**
     * @param  array<string, string|false>  $environment
     * @return array{CASTOR_CACHE_DIR: string, DOCKER_CONFIG: string}
     */
    public function whatCastorReceives(array $environment): array
    {
        $process = new Process([$this->project.'/castor', 'list'], $this->project, [
            'XDG_CACHE_HOME' => false,
            'CASTOR_CACHE_DIR' => false,
            'DOCKER_CONFIG' => false,
            'TMPDIR' => $this->temporaryFiles,
            'FAKE_CASTOR_VERSION' => pinnedCastorVersion(),
            ...$environment,
        ]);
        $process->mustRun();

        preg_match('/^CASTOR_CACHE_DIR=(.*)$/m', $process->getOutput(), $cache);
        preg_match('/^DOCKER_CONFIG=(.*)$/m', $process->getOutput(), $dockerConfig);

        return ['CASTOR_CACHE_DIR' => $cache[1] ?? 'not printed', 'DOCKER_CONFIG' => $dockerConfig[1] ?? 'not printed'];
    }

    /**
     * @return list<string>
     */
    public function entriesOf(string $directory): array
    {
        return array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
    }
}

function pinnedCastorVersion(): string
{
    preg_match('/^CASTOR_VERSION="([^"]+)"$/m', (string) file_get_contents(WrapperScript), $version);

    return $version[1] ?? '';
}

function wrapperSandbox(): WrapperSandbox
{
    return new WrapperSandbox(temporaryDirectory('castor-devtools-wrapper'));
}

test('a caller whose HOME is unset keeps the cache and the docker config of the home of the account', function (): void {
    $sandbox = wrapperSandbox();

    expect($sandbox->whatCastorReceives(['HOME' => false]))->toBe(['CASTOR_CACHE_DIR' => '', 'DOCKER_CONFIG' => ''])
        ->and($sandbox->entriesOf($sandbox->temporaryFiles))->toBe([]);
});

it('gives a home that cannot be written private directories in the temporary files, and the checkout nothing', function (): void {
    $sandbox = wrapperSandbox();

    expect($sandbox->whatCastorReceivesWithReadOnlyHome($sandbox->home('bare-home')))->toBe([
        'CASTOR_CACHE_DIR' => $sandbox->cacheWithoutHome(),
        'DOCKER_CONFIG' => $sandbox->dockerConfigWithoutHome(),
    ])
        ->and(fileperms($sandbox->cacheWithoutHome()) & 0777)->toBe(0700)
        ->and(fileperms($sandbox->dockerConfigWithoutHome()) & 0777)->toBe(0700)
        ->and($sandbox->entriesOf($sandbox->project.'/.castor'))->toBe(['bin']);
})->skip(fn (): bool => posix_getuid() === 0, 'root writes in a read-only directory');

it('keeps the docker config a read-only home already holds, and lets what the environment sets win', function (): void {
    $sandbox = wrapperSandbox();
    $homeWithDockerConfig = $sandbox->home('docker-home', withDockerConfig: true);

    expect($sandbox->whatCastorReceivesWithReadOnlyHome($homeWithDockerConfig)['DOCKER_CONFIG'])->toBe('')
        ->and($sandbox->whatCastorReceivesWithReadOnlyHome($sandbox->home('bare-home'), ['CASTOR_CACHE_DIR' => '/srv/cache', 'DOCKER_CONFIG' => '/srv/docker']))->toBe([
            'CASTOR_CACHE_DIR' => '/srv/cache',
            'DOCKER_CONFIG' => '/srv/docker',
        ]);
})->skip(fn (): bool => posix_getuid() === 0, 'root writes in a read-only directory');

it('refuses a link planted where the private directories go', function (): void {
    $sandbox = wrapperSandbox();
    mkdir($sandbox->root.'/elsewhere');
    symlink($sandbox->root.'/elsewhere', $sandbox->cacheWithoutHome());
    symlink($sandbox->root.'/elsewhere', $sandbox->dockerConfigWithoutHome());

    expect($sandbox->whatCastorReceivesWithReadOnlyHome($sandbox->home('bare-home')))->toBe(['CASTOR_CACHE_DIR' => '', 'DOCKER_CONFIG' => '']);
})->skip(fn (): bool => posix_getuid() === 0, 'root writes in a read-only directory');
