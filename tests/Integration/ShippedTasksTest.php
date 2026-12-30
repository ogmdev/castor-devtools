<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

const RepositoryRoot = __DIR__.'/../..';
const CastorProjectFixture = __DIR__.'/../Fixtures/castor-project';
const FakeDockerDirectory = __DIR__.'/../Fixtures/fake-docker';

final readonly class CastorRun
{
    /**
     * @param  list<string>  $dockerCalls
     */
    public function __construct(public int $exitCode, public string $output, public array $dockerCalls) {}

    /**
     * @return list<string>
     */
    public function oneOffContainers(): array
    {
        return array_values(array_filter($this->dockerCalls, static fn (string $call): bool => str_starts_with($call, 'compose run ')));
    }

    /**
     * @return list<string>
     */
    public function linesOutsideTheCastorLog(): array
    {
        return array_values(array_filter(
            explode(PHP_EOL, $this->output),
            static fn (string $line): bool => $line !== '' && preg_match('/^\d{2}:\d{2}:\d{2} [A-Z]+ +\[castor\] /', $line) !== 1,
        ));
    }

    public function saysWhateverTheLineWrap(string $sentence): bool
    {
        return str_contains(self::withoutWhitespace($this->output), self::withoutWhitespace($sentence));
    }

    private static function withoutWhitespace(string $text): string
    {
        return (string) preg_replace('/\s+/', '', $text);
    }
}

function castorProject(): string
{
    /** @var string|null $directory */
    static $directory = null;

    return $directory ??= createCastorProject();
}

function createCastorProject(): string
{
    $directory = sys_get_temp_dir().'/castor-devtools-project-'.bin2hex(random_bytes(4));
    mkdir($directory, 0777, true);
    copy(CastorProjectFixture.'/castor.php', $directory.'/castor.php');
    file_put_contents($directory.'/castor.composer.json', json_encode([
        'repositories' => [
            ['type' => 'path', 'url' => (string) realpath(RepositoryRoot), 'options' => ['symlink' => true]],
            ['packagist.org' => false],
        ],
        'require' => ['ogmdev/castor-devtools' => '*@dev'],
    ], JSON_THROW_ON_ERROR));

    (new Process(['git', 'init', '--quiet'], $directory))->mustRun();
    (new Process(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--quiet', '--allow-empty', '--message', 'init'], $directory))->mustRun();

    return $directory;
}

function castor(string ...$arguments): CastorRun
{
    return castorIn(castorProject(), ...$arguments);
}

function castorIn(string $directory, string ...$arguments): CastorRun
{
    $project = castorProject();
    $dockerCalls = $project.'/docker-calls.log';
    file_put_contents($dockerCalls, '');

    $process = new Process([(string) realpath(RepositoryRoot.'/vendor/bin/castor'), ...$arguments], $directory, [
        'PATH' => realpath(FakeDockerDirectory).PATH_SEPARATOR.getenv('PATH'),
        'FAKE_DOCKER_CALLS' => $dockerCalls,
        'CASTOR_CACHE_DIR' => $project.'/.castor/cache',
        'CASTOR_GENERATE_STUBS' => '0',
        'CASTOR_DISABLE_VERSION_CHECK' => '1',
        'LOCAL_INGRESS_DATA_DIR' => $project.'/local-ingress',
        'COLUMNS' => '96',
    ], timeout: 120);
    $process->run();

    return new CastorRun(
        $process->getExitCode() ?? 1,
        $process->getOutput().$process->getErrorOutput(),
        array_values(array_filter(explode(PHP_EOL, (string) file_get_contents($dockerCalls)))),
    );
}

/**
 * @return array<string, string>
 */
function listedTasks(): array
{
    $tasks = [];

    foreach (explode(PHP_EOL, castor('list', '--raw')->output) as $line) {
        if (preg_match('/^([a-z][a-z:-]*:[a-z:-]+)\s+(.*)$/', $line, $matches) === 1 && ! str_starts_with($matches[1], 'castor:')) {
            $tasks[$matches[1]] = $matches[2];
        }
    }

    ksort($tasks);

    return $tasks;
}

afterAll(function (): void {
    removeDirectory(castorProject());
});

test('castor lists every imported task under the name Tasks gives it, and the project task of the same name wins', function (): void {
    $tasks = listedTasks();

    expect(array_keys($tasks))->toBe([
        'composer:run',
        'dev:doctor',
        'dev:help',
        'docker:logs',
        'docker:rebuild-containers',
        'docker:restart',
        'docker:shell',
        'docker:start',
        'docker:status',
        'docker:stop',
        'env:tls',
        'env:urls',
        'quality:check',
        'quality:fix',
        'quality:phpstan',
        'quality:rector',
        'symfony:cache-clear',
        'symfony:console',
        'test:run',
        'worktree:init',
    ])->and($tasks['docker:status'])->toBe('Shows the status the project computes itself.');

    $status = castor('docker:status');

    expect($status->output)->toContain('status computed by the project')
        ->and($status->dockerCalls)->toBe([]);
});

test('the shell completes --service with the services of the compose project', function (): void {
    castor('list', '--raw');

    foreach (['docker:start', 'docker:stop', 'docker:restart', 'docker:logs'] as $task) {
        $run = castor('_complete', '--no-interaction', '-sbash', '-c2', '-a1', '-icastor', '-i'.$task, '-i--service=');

        expect($run->exitCode)->toBe(0)
            ->and($run->linesOutsideTheCastorLog())->toBe(['php', 'worker'])
            ->and($run->dockerCalls)->toBe(['compose --profile * config --services']);
    }
});

test('test:run hands the test runner what follows the task name', function (): void {
    expect(castor('test:run', '--filter=InvoiceTest')->dockerCalls)->toContain('compose exec -T php php bin/phpunit --filter=InvoiceTest');
});

test('composer:run hands Composer what follows the task name in a one-off container, and reloads the workers and the consumers only when vendor changed', function (): void {
    $update = castor('composer:run', 'update', 'symfony/*', '--with-all-dependencies');

    expect($update->oneOffContainers())->toBe(['compose run -T --rm php composer update symfony/* --with-all-dependencies'])
        ->and(array_slice($update->dockerCalls, -2))->toBe([
            'compose exec -T php curl --silent --show-error --fail --max-time 60 --request POST http://localhost:2019/frankenphp/workers/restart',
            'compose restart worker',
        ])
        ->and(castor('composer:run', 'show', '--outdated')->dockerCalls)->toBe([
            'info --format {{.ServerVersion}}',
            'compose run -T --rm php composer show --outdated',
        ]);
});

test('quality:phpstan and quality:rector warm the dev container, then each runs its own tool', function (): void {
    expect(castor('quality:phpstan')->oneOffContainers())->toBe([
        'compose run -T --rm php php bin/console cache:warmup --env=dev --quiet',
        'compose run -T --rm php vendor/bin/phpstan analyse --memory-limit=512M --no-progress',
    ])->and(castor('quality:rector', '--dry-run')->oneOffContainers())->toBe([
        'compose run -T --rm php php bin/console cache:warmup --env=dev --quiet',
        'compose run -T --rm php vendor/bin/rector --dry-run',
    ])->and(castor('quality:phpstan', 'src/Invoice.php')->dockerCalls)->toBe([]);
});

test('worktree:init runs the worktree setup, which refuses the main checkout', function (): void {
    $run = castor('worktree:init');

    expect($run->exitCode)->toBe(1)
        ->and($run->saysWhateverTheLineWrap('is the main checkout, there is nothing to prepare'))->toBeTrue();
});

test('a task typed in a subdirectory of a worktree drives the main stack, in a project that leaves its checkout to git and Castor where it was started', function (): void {
    $main = (string) realpath(castorProject());
    $worktree = $main.'/worktrees/feature';
    (new Process(['git', 'worktree', 'add', '--quiet', $worktree], $main))->mustRun();
    copy($main.'/castor.composer.json', $worktree.'/castor.composer.json');
    file_put_contents($worktree.'/castor.php', str_replace(
        ["define('CASTOR_USE_CHDIR', true)", 'CurrentCheckout::use(Checkout::main(__DIR__));'],
        ["define('CASTOR_USE_CHDIR', false)", ''],
        (string) file_get_contents(CastorProjectFixture.'/castor.php'),
    ));
    mkdir($worktree.'/src');

    expect(castorIn($worktree.'/src', 'docker:stop')->dockerCalls)->toBe(['compose --project-directory '.$main.' stop']);
});

test('dev:doctor names the consumer that crashes between two restarts, even when a container vanishes while it reads them', function (): void {
    $doctor = castor('dev:doctor');

    expect($doctor->exitCode)->toBe(1)
        ->and($doctor->output)->toContain('worker keeps restarting.', '"castor docker:logs --service=worker"')
        ->and($doctor->output)->not()->toContain('php exited')
        ->and($doctor->dockerCalls)->toContain('inspect id-php id-worker id-of-a-run-that-just-ended');
});

test('dev:doctor blocks on a configuration compose refuses, and shows the error', function (): void {
    $composeError = castorProject().'/compose.error';
    file_put_contents($composeError, 'time="2026-12-29T21:00:00Z" level=warning msg="a warning"'.PHP_EOL.'required variable APP_IMAGE is missing a value'.PHP_EOL);

    try {
        $doctor = castor('dev:doctor');
    } finally {
        unlink($composeError);
    }

    expect($doctor->exitCode)->toBe(1)
        ->and($doctor->output)->toContain('docker compose refuses the project: its containers cannot be started.', 'required variable APP_IMAGE is missing a value')
        ->and($doctor->output)->not()->toContain('a warning');
});

test('dev:doctor still checks the stack when compose only refuses a service behind a profile, and names what it leaves out', function (): void {
    $profileError = castorProject().'/profile.error';
    file_put_contents($profileError, 'service "tools" has neither an image nor a build context specified'.PHP_EOL);

    try {
        $doctor = castor('dev:doctor');
    } finally {
        unlink($profileError);
    }

    expect($doctor->output)->toContain('worker keeps restarting.', 'not checked: php.', 'service "tools" has neither an image nor a build context specified')
        ->and($doctor->output)->not()->toContain('docker compose refuses the project');
});
