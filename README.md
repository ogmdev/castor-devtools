# castor-devtools

[![Packagist Version](https://img.shields.io/packagist/v/ogmdev/castor-devtools)](https://packagist.org/packages/ogmdev/castor-devtools)

Building blocks for [Castor](https://castor.jolicode.com) task files that drive a web application running in Docker Compose (Laravel by default, Symfony supported, every path configurable):

- compose commands that work from the main checkout and from git worktrees;
- Composer, Artisan or the Symfony console, Pest or PHPUnit, Pint, PHPStan and Rector run in the PHP container, and a quality gate chains them;
- npm and Vite in a throwaway Node container;
- **one local Traefik ingress shared by every project on the workstation**, with mkcert TLS, `*.localhost` subdomains and an http → https redirect, so each application runs on production-like hostnames;
- `/etc/hosts` management, an environment doctor, and a walking elephant while it checks;
- the everyday `docker:*`, `env:*` and `dev:help` tasks, and a Symfony quality gate, imported in one line, each replaced by a project task of the same name.

## Install

The package needs Castor 1.9 or later. Castor installs it from `castor.composer.json`, at the root of the project or in `.castor/`:

```json
{
    "require": {
        "ogmdev/castor-devtools": "^0.7"
    }
}
```

Run `castor composer update` once and commit `castor.composer.lock`. A project installed before the package was on Packagist declares a `vcs` repository for it: remove that `repositories` entry, run `castor composer update ogmdev/castor-devtools` and commit the lock file, so Composer stops querying GitHub for it. To move a project to a newer minor version, raise the constraint in `castor.composer.json`, run `castor composer update` again and commit the lock file: 0.3 adds `Project::symfony()`, `SymfonyApp` and `testCommands`, and `runArtisanCommand()` now allocates a terminal when Castor runs in one; 0.4 adds `LocalNetwork` (see [The local network](#the-local-network)); 0.5 serves the local network on a `lan` entrypoint of its own, on port 8444, and keeps ports 8000 and 8443 on `LOCAL_INGRESS_LISTEN_IP`: `Ingress::listeningOn()` is removed in favour of `openToLocalNetwork()` and `runsOpenToLocalNetwork()`, and a task that checks the local network through the ingress passes `Ingress::LanHttpsPort` to `check()` instead of `Ingress::HttpsPort`; 0.5.5 ships [standard tasks](#standard-tasks): a project that imports them drops its own copies, or keeps those it changed; 0.6 checks the base images against the platform of the Docker engine (see [Base images and the engine platform](#base-images-and-the-engine-platform)): `rebuildContainers()` keeps a local base image the registry does not publish for the engine, and the doctor gains an `Image platform` step; 0.7 reloads the FrankenPHP workers and the consumers a project declares (see [Long-running processes](#long-running-processes)), and the doctor reports a PHP fatal error served behind a 200; 0.8 ships `dev:doctor` as a standard task: a project whose own task only calls `Doctor::run()` drops it, and `Tasks(default: 'doctor')` is accepted; it ships `tasks/symfony.php`, with `symfony:console`, `symfony:cache-clear`, `symfony:shell` and `test:run`, `tasks/composer.php`, with `composer:run`, and `tasks/worktree.php`, with `worktree:init`, and adds `quality:phpstan` and `quality:rector` to `tasks/symfony-quality.php`: a project that imports them drops its own copies, or passes `shell: 'docker:shell'` to `Tasks` to keep the name it uses; it moves the shared ingress from Traefik 3.6 to 3.8 (see [The shared ingress](#the-shared-ingress)): the first project on this release recreates it, once, with the image `LOCAL_INGRESS_TRAEFIK_IMAGE` names when the workstation sets it; it also removes the public symbols the package no longer called: `Environment::showDoctor()` gives way to `Doctor::run()`, `Tasks::names()` to `Tasks::name()` and `Tasks::ProjectDeclaredTasks` to `TaskKey::isDeclaredByTheProject()`, while `Environment::detectsWsl()`, `Environment::wslForwardingAdvice()`, `Environment::buildHttpCheckCommand()`, `LocalNetwork::isWsl()` and `Assets::buildAssetShellCommand()` go without a replacement; `Tasks::isDisabled()` and `Tasks::isDefault()` take a `TaskKey` instead of a string; `CommandFailedException` and the `suppressCastorError` argument of `DockerCompose::runOneOffCommandInService()` are removed: `exitCodeOfOneOffCommandInService()` returns the exit code, and the closure `SymfonyQualityPreset` takes, now `exitCodeInPhpService`, returns it too; `PhpStan::run()` takes no argument any more: it ignored the ones it received; `Laravel` loses its aliases: `runArtisanCommand()`, `captureArtisanCommand()` and `clearLaravelCache()` give way to `runConsoleCommand()`, `captureConsoleCommand()` and `clearCache()`, and `buildArtisanCommand($arguments, $environment)` to `buildConsoleCommand($arguments, environment: $environment)`; `DockerCompose` exposes its project as the `project` property instead of relaying it: `$docker->phpService()` becomes `$docker->project->phpService`, `$docker->project()` becomes `$docker->project`, and `nginxServicesFor()` and `mountsProjectAsWorkingDirectory()` are called on that project; a step of `QualityGate` returns an exit code and nothing else: one that returned nothing, a boolean or a `Process` returns the code instead, and an exception stops the gate, where a `RuntimeException` counted as a failed step; the methods of `Environment` about the mkcert authority move to `CertificateAuthority` under the same names, but `certificateAuthorityFingerprint()`, now `fingerprint()`; `Environment` detects WSL by the rule of [the local network](#the-local-network), so a container on Docker Desktop for Windows is no longer taken for a distribution; the doctor blocks, so `dev:doctor` returns `1`, in three more cases, which a script or a CI job that runs it now sees as failures: a stack none of whose subdomains has a container behind the ingress, a container that keeps restarting and a configuration Compose refuses; a project that registers no checkout gets the one git describes in the working directory, so a task run from a worktree created outside the main checkout now stops on the error of [Git worktrees](#git-worktrees) instead of running as a main checkout; `WorktreeSetup` copies a file with its mode, so a `.env` at `0600` stays private; and [the wrapper](#the-castor-wrapper) gives Castor and Docker a private directory in the temporary files when the home directory cannot be written: copy it again. Castor loads `.castor/vendor/autoload.php` on every run. Remote imports are an experimental Castor feature, and `castor --no-remote` (or `CASTOR_NO_REMOTE=1`) disables this package along with every other remote import.

The package has no runtime dependency: the Castor binary provides the functions it calls, and a `conflict` on `jolicode/castor <1.9` refuses older ones. Tests that exercise these classes in the application can therefore also require it as a Composer `require-dev` from Packagist, without any version conflict.

### The ./castor wrapper

`wrapper/castor` pins one Castor version for the project: every developer and the CI run the same Castor without installing it. It downloads the static binary of the host's platform into `.castor/bin/`, refuses it when its SHA-256 differs from the one written in the script, then hands it every argument. Copy it to the root of the project once Castor has installed the package, ignore `/.castor/bin/` in `.gitignore`, and declare `executable: './castor'` in `Tasks`:

```bash
cp .castor/vendor/ogmdev/castor-devtools/wrapper/castor ./castor
```

To move to another Castor version, set `CASTOR_VERSION` and the four SHA-256 of the binaries: Castor publishes them in the `SHA256SUMS` file of each release.

```bash
curl -fsSL https://github.com/jolicode/castor/releases/download/v1.9.1/SHA256SUMS | grep -E ' castor\.(darwin|linux)-(amd64|arm64)$'
```

The script keeps the checksums instead of reading `SHA256SUMS` on each install: that file comes from the same release as the binary, so it catches a damaged download but not a replaced one, while a checksum in the project only changes through a reviewed diff. `gh attestation verify .castor/bin/castor --repo jolicode/castor` also checks that the binary was built by the Castor release workflow. The wrapper sets `CASTOR_DISABLE_VERSION_CHECK`, and a binary replaced by `castor self-update` is replaced again by the pinned one on the next run.

The wrapper leaves the Castor cache and the Docker configuration in the home directory of the caller, which it reads from the account when `HOME` is unset, as Castor and Docker do. When that home cannot hold the cache, because it is missing or read-only as for a service account, Castor gets `castor-<uid>/` in the temporary files (`TMPDIR`, else `/tmp`) as `CASTOR_CACHE_DIR` instead of failing on creating its directory. When that home has no `.docker` and cannot get one, Docker gets `castor-<uid>-docker/` there as `DOCKER_CONFIG`: a build no longer fails on creating `~/.docker`, and an existing `~/.docker` keeps its context, credentials and plugins. The wrapper creates both directories for their owner only and refuses a link or a directory of another account in their place; it writes neither in the checkout, so the registry credentials Docker may store there reach neither git, a Docker build context nor a container that mounts the project. A `CASTOR_CACHE_DIR` or `DOCKER_CONFIG` already set in the environment wins.

## Describe the project

```php
<?php

defined('CASTOR_USE_CHDIR') || define('CASTOR_USE_CHDIR', true);

use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\CurrentCheckout;
use Ogmdev\CastorDevtools\CurrentProject;
use Ogmdev\CastorDevtools\Project;
use Ogmdev\CastorDevtools\Tasks;

use function Castor\import;

import('composer://ogmdev/castor-devtools', file: 'tasks/standard.php');

CurrentCheckout::use(Checkout::fromGit(__DIR__));
CurrentProject::use(new Project(
    name: 'acme',
    domain: 'acme.localhost',
    subdomains: ['app', 'www', 'vite'],
    phpService: 'php',
    nginxServicesByPhpService: ['php' => ['nginx']],
    projectMountedServicePrefixes: ['php'],
    tasks: new Tasks(executable: 'castor'),
));
```

Every option of `Project` but `name`, `domain` and `subdomains` has a default, the Laravel one (`Project::symfony()` starts from the Symfony ones):

| Option | Default | Use |
|---|---|---|
| `phpService` | `php` | compose service that runs Composer, the framework console and the quality tools |
| `nginxServicesByPhpService` | `[]` | nginx services reloaded after their PHP service restarts |
| `projectMountedServicePrefixes` | `['php']` | services that mount the project, and so receive the worktree directory |
| `subdomainPaths` | `[]` | path appended to the URL printed for a subdomain, `['app' => '/admin']` for instance |
| `containerRoot` | `/var/www/html` | where the services and the Node container mount the project |
| `containerShell` | `sh` | shell opened by `DockerCompose::openShellInService()` |
| `viteSubdomain`, `vitePort` | `vite`, `5173` | Vite dev server route, `null` to disable it |
| `nodeImage` | `node:26-alpine` | throwaway Node container |
| `nodeMemoryLimit` | `null` | memory ceiling of the Node container, `1536m` for instance, `null` for none |
| `npmCacheDirectory` | `storage/docker/cache/npm` | npm cache, relative to `containerRoot` |
| `phpstanCommands`, `rectorAnalysedPaths` | Laravel paths | quality tools |
| `testCommands` | `null` | commands of `runTests()`, `null` for those of the framework class |
| `worktreeClonedDirectories`, `worktreeCopiedFiles`, `worktreeSymlinks` | `vendor`, `public/build`, `.env` | what `WorktreeSetup` brings from the main checkout |
| `tasks` | `new Tasks` | names and descriptions of the [standard tasks](#standard-tasks), which the messages also tell the developer to run |
| `supportContact` | `null` | who the doctor sends the developer to, if anyone |
| `setupDocumentationUrl`, `troubleshootingDocumentationUrl` | `null` | links printed with the findings |
| `guideSections`, `documentationLinks` | `[]` | content of `DeveloperGuide` |
| `beforeBuild` | `null` | closure called before anything is built or pulled |
| `baseImagePlatformGuard` | `BaseImagePlatformGuard::Warn` | checks that the base images fit the platform of the Docker engine; `Off` builds as Compose does: see [Base images and the engine platform](#base-images-and-the-engine-platform) |
| `hostPlatformBaseImagesCommand` | `null` | command that rebuilds the base images locally, offered when the registry does not publish them for the engine |

## Standard tasks

`tasks/standard.php` declares the tasks every project repeats, and `castor.php` imports it after `castor.composer.json` requires the package:

```php
use function Castor\import;

import('composer://ogmdev/castor-devtools', file: 'tasks/standard.php');
```

| `Tasks` argument | Default name | Runs |
|---|---|---|
| `help` | `dev:help` | `DeveloperGuide::showEverydayCommands()` |
| `doctor` | `dev:doctor` | `Doctor::run()`, with the generic checks |
| `start` | `docker:start` | `Ingress::ensureRunning()`, `DockerCompose::startContainers()`, `Environment::ensureTlsOnStart()`; `--service=` |
| `stop` | `docker:stop` | `DockerCompose::stopContainers()`; `--service=` |
| `restart` | `docker:restart` | `DockerCompose::restartContainers()`; `--service=` |
| `status` | `docker:status` | `DockerCompose::showContainerStatus()` |
| `logs` | `docker:logs` | `DockerCompose::streamLogs()`; `--service=`, `--tail=100`, `--follow` |
| `rebuildContainers` | `docker:rebuild-containers` | `DockerCompose::rebuildContainers()`; `--no-cache` |
| `tls` | `env:tls` | `Environment::enableTls()` |
| `urls` | `env:urls` | `Environment::showUrls()` |
| `hosts` | `env:hosts` | `Environment::applyHosts()` |

`tasks/symfony-quality.php` adds `quality:check` and `quality:fix` (`qualityCheck` and `qualityFix` in `Tasks`), then `quality:phpstan` and `quality:rector` (`phpstan` and `rector`), for a project on `ogmdev/symfony-quality-preset`: see [Quality gate](#quality-gate). Import it the same way.

`tasks/symfony.php` adds the tasks a Symfony project repeats around `SymfonyApp` (see [Laravel and Symfony](#laravel-and-symfony)). Import it the same way:

| `Tasks` argument | Default name | Runs |
|---|---|---|
| `console` | `symfony:console` | `SymfonyApp::runConsoleCommand()`, with everything written after the task name |
| `cacheClear` | `symfony:cache-clear` | `SymfonyApp::clearCache()` |
| `shell` | `symfony:shell` | `SymfonyApp::openPhpShell()` |
| `test` | `test:run` | `SymfonyApp::runTests()`, with everything written after the task name |

`castor symfony:console doctrine:migrations:migrate --no-interaction` hands `bin/console` everything written after the task name, so a task of the project that only names one console command can go. Castor still reads its own options wherever they are written: `--help` and `--version` answer for Castor and `bin/console` never runs, and `-v` raises the verbosity of both. Write `--` before the console command to keep them for `bin/console`: `castor symfony:console -- make:entity --help`.

`castor test:run --filter=InvoiceTest` appends what follows the task name to the last of the project's `testCommands`, `php bin/phpunit` by default. Castor reads `--help` and `--version` here too: `castor test:run -- --help` prints the help of the test runner. `-v` written after the task name also reaches the runner, with or without `--`, and a current PHPUnit refuses it as an unknown option: write it before the task name, `castor -v test:run`, to raise the verbosity of Castor alone. The tests run with `docker compose exec` in the container of the PHP service, which the task starts first when it is stopped.

`tasks/composer.php` adds `composer:run` (`composer` in `Tasks`), for any framework: it hands Composer everything written after the task name, in a one-off container of the PHP service, so it works before the stack has started. `castor composer:run update 'symfony/*' --with-all-dependencies`, `castor composer:run require acme/billing` and `castor composer:run show --outdated` are the commands typed on the host, behind one prefix. The name is not `composer`: Castor keeps that one for its own `castor.composer.json`. Composer and Castor share most of their options: `-v`, `-q` and `--no-interaction` apply to both, and `castor composer:run -- install --help` prints the help of Composer.

After `install`, `update`, `require`, `remove`, `reinstall` or `dump-autoload`, under the aliases and abbreviations Composer accepts, the task ends with `DockerCompose::reloadLongRunningProcesses()`, so the workers and consumers a project declares load the new `vendor` and the cache Composer's scripts cleared: see [Long-running processes](#long-running-processes). Any other command, and any of these with `--dry-run`, `--no-install`, `--no-update` or `--help`, leaves them running. `Composer::runComposerCommandThenReload()` is the same rule for a task of the project.

`tasks/worktree.php` adds `worktree:init` (`worktreeInit` in `Tasks`), which runs `WorktreeSetup::run()` on the current checkout: see [Git worktrees](#git-worktrees). Import it the same way, in a project that works from worktrees. The task reads the checkout `castor.php` registers with `CurrentCheckout::use(Checkout::fromGit(__DIR__))`, as in the example above. Without that line the checkout is read from git in the working directory of the Castor context, the directory of `castor.php` unless a context sets another, wherever `castor` is typed.

A task declared in `castor.php`, or in a file it imports from the project, replaces the standard task of the same name: a project that unlocks secrets before its containers start keeps its own `docker:start`. Castor loads a package after the project's own files, and keeps the last task it reads under a name, so the standard file steps aside for any name already taken instead of overriding it. `disabled` drops a standard task without replacing it:

```php
tasks: new Tasks(disabled: ['hosts', 'rebuildContainers']),
```

`default` names the standard task `castor` runs without a task name, in place of the task list:

```php
tasks: new Tasks(default: 'help'),
```

A project that replaces that task, or wants its own `assetsDev` task by default, marks it with `#[AsTask(default: true)]` instead: the boot fails when `default` names a task the project declares or `disabled` drops, rather than falling back to the task list.

`Tasks` names the standard tasks, and the messages name them through the same arguments, so a renamed task and the message that tells the developer to run it stay in step. `executable` is the command the messages print, `castor` by default and `./castor` for [the wrapper script](#the-castor-wrapper); `assetsDev` (`assets:dev`) names a task the project declares itself. A message of the project's own names a task the same way, with `$project->task(TaskKey::Tls)`: `TaskKey` has one case per argument.

The descriptions are in English. `descriptions` replaces them, keyed by `Tasks` argument like `disabled`, and `Tasks::FrenchDescriptions` holds a French set; `{domain}` stands for the domain of the project, and the key `Tasks::ServiceOption` describes the `--service=` option. A key `Tasks` does not know fails the boot, so a typo never leaves a task on:

```php
tasks: new Tasks(
    executable: './castor',
    descriptions: [...Tasks::FrenchDescriptions, 'start' => 'Démarre la stack et déverrouille les secrets.'],
),
```

The standard files are remote imports: `castor --no-remote` leaves them out with the rest of the package.

The `--service=` option of `docker:start`, `docker:stop`, `docker:restart` and `docker:logs` completes in the shell with the services of the Compose project, those behind a profile included.

## Quality tools

`PhpStan::run()`, `Pint::run()` and `Rector::run()` return the exit code of the tool: return it from the task, so Castor exits with it.

### Quality gate

`QualityGate` runs labelled steps in order and returns the exit code of the first one that failed, after a summary of every failure. A step returns the exit code of what it ran, as `Pint::run()` and Castor's `exit_code()` do, and fails when that code is not zero. An exception stops the gate. Steps given as a list are labelled `Step 1`, `Step 2`…

By default every step runs, so one check reports every problem. With `stopOnFailure: true` the gate stops at the first failure and names the steps it skipped: a fix chain needs it, because the formatter must format what Rector wrote.

Name the two tasks `quality:check` (read-only) and `quality:fix`: `ogmdev/symfony-quality-preset` tells coding agents to run these two by default.

A project on `ogmdev/symfony-quality-preset` imports them from `tasks/symfony-quality.php`. `SymfonyQualityPreset` builds both gates, every command in a one-off container of the PHP service:

| Gate | Steps |
|---|---|
| `check()` | `php bin/console cache:warmup --env=dev --quiet`, each of `phpstanCommands`, `vendor/bin/rector process --dry-run`, `vendor/bin/php-cs-fixer fix --dry-run --diff`, `vendor/bin/sync-agent-rules --check` |
| `fix()`, with `stopOnFailure` | the same warmup, `vendor/bin/rector process`, `vendor/bin/php-cs-fixer fix` |

The warmup compiles the dev container that PHPStan and Rector read. The preset ships two PHPStan configurations: list both analyses in `phpstanCommands`, the second with `--configuration=phpstan.tests.dist.neon`.

The same file runs one tool at a time. `castor quality:phpstan` runs the warmup, then each of `phpstanCommands`, and takes no argument, so the analysis stays the one CI runs. `castor quality:rector` runs the same warmup, then hands Rector what follows the task name, `castor quality:rector --dry-run` to list the changes without writing them.

The snippet below formats with Pint, as a Laravel project does:

```php
use Ogmdev\CastorDevtools\PhpStan;
use Ogmdev\CastorDevtools\Pint;
use Ogmdev\CastorDevtools\QualityGate;
use Ogmdev\CastorDevtools\Rector;

#[AsTask(name: 'quality:check')]
function quality_check(): int
{
    return (new QualityGate([
        'Rector' => fn (): int => (new Rector)->run(['process', '--dry-run']),
        'Pint' => fn (): int => (new Pint)->run(['--test']),
        'PHPStan' => fn (): int => (new PhpStan)->run(),
    ]))->run();
}

#[AsTask(name: 'quality:fix')]
function quality_fix(): int
{
    return (new QualityGate([
        'Rector' => fn (): int => (new Rector)->run(),
        'Pint' => fn (): int => (new Pint)->run(['--format', 'agent']),
    ], stopOnFailure: true))->run();
}
```

## Laravel and Symfony

`Laravel` drives Artisan and Pest, `SymfonyApp` drives `bin/console` and `bin/phpunit`, both in the PHP service and through the same methods:

| Method | Laravel | Symfony |
|---|---|---|
| `runConsoleCommand()`, `captureConsoleCommand()`, `buildConsoleCommand()` | `php artisan …` | `php bin/console …` |
| `clearCache()`, then the [reload](#long-running-processes) of what the project declares | `php artisan optimize:clear` | `php bin/console cache:clear` |
| `runTests()`, `buildTestCommands()` | `php artisan config:clear`, then `php artisan test --compact --parallel …` | `php bin/phpunit …` |
| `openPhpShell()` | the container shell | the container shell |

`runConsoleCommand()` allocates a terminal when Castor runs in one, so the console stays interactive: MakerBundle and Laravel Prompts ask their questions, and `doctrine:fixtures:load` or `migrate` ask before they purge or migrate. Pass `tty: false` for a command whose output a script reads.

`testCommands` on `Project` replaces the default test commands, for Pest on Symfony or `vendor/bin/phpunit` without a Flex recipe: the arguments of `runTests()` go to the last one.

The class is not named `Symfony`: imported in a task file, a class of that name would capture every `Symfony\…` name written there.

### A Symfony project

`Project::symfony()` starts from the Symfony defaults instead of the Laravel ones:

```php
CurrentProject::use(Project::symfony(
    name: 'acme',
    domain: 'acme.localhost',
    subdomains: ['app'],
));
```

| Option | Symfony default |
|---|---|
| `viteSubdomain` | `null`: AssetMapper needs no dev server |
| `containerRoot` | `/app`, the working directory of the official FrankenPHP image |
| `phpstanCommands` | `vendor/bin/phpstan analyse --memory-limit=512M --no-progress` |
| `rectorAnalysedPaths` | `src/`, `config/`, `tests/` |
| `worktreeClonedDirectories`, `worktreeCopiedFiles` | `vendor`, `assets/vendor`, `.env.local` |
| `npmCacheDirectory` | `var/docker/cache/npm`, ignored with `var/` |

Every other named argument of `Project` overrides them, `containerRoot: '/var/www/html'` for an nginx and PHP-FPM stack for instance. A FrankenPHP service serves the application on its own, without nginx: leave `nginxServicesByPhpService` empty.

Set `SERVER_NAME=:80` on the FrankenPHP service, so it serves plain http behind the ingress, which terminates TLS, and trust the ingress as a proxy so Symfony generates https URLs: Traefik gets a new address on the `local-ingress` network each time it is recreated, so trust `private_ranges` (Symfony 7.2 or later) in `framework.trusted_proxies` rather than one address.

The official FrankenPHP image declares a healthcheck without an interval, and Traefik routes a container only once it reports healthy: the vhosts answer 404 for the first 30 seconds after each start, Docker's default interval. Probe sooner from the start (Docker Engine 25 or later); the doctor names the containers still waiting:

```yaml
services:
  php:
    healthcheck:
      start_period: 60s
      start_interval: 1s
```

The image's healthcheck, the official one or the one a symfony-docker Dockerfile declares, queries Caddy's admin endpoint on port 2019. A Messenger worker built from that image runs `messenger:consume` and no Caddy, so the check fails: the container turns `unhealthy` and `docker compose up --wait` exits with 1. The doctor reports it. Turn the healthcheck off on every service built from the image that does not start FrankenPHP's server, whether it overrides `command` or `entrypoint`, and keep the ingress labels off those services: without a healthcheck, Traefik would route requests to them.

```yaml
services:
  worker:
    command: ['php', 'bin/console', 'messenger:consume', 'async', '--time-limit=3600']
    restart: unless-stopped
    healthcheck:
      disable: true
    depends_on:
      php:
        condition: service_healthy
```

`restart` starts the worker again each time `--time-limit` ends it. `depends_on` holds it back until `php` is healthy, when the entrypoint installs dependencies and runs migrations for every `php` command, as symfony-docker's does.

### Long-running processes

FrankenPHP in worker mode and a Messenger consumer keep the compiled container in memory. `cache:clear` deletes its directory and `composer install` runs `cache:clear`: until they restart, those processes serve the previous wiring, then fail on the files that are gone, often with a PHP fatal error behind a 200. The file watcher of FrankenPHP only sees the paths it is given, rarely `var/cache`. Declare them:

```php
CurrentProject::use(Project::symfony(
    name: 'acme',
    domain: 'acme.localhost',
    subdomains: ['app'],
    frankenPhpWorkerMode: true,
    consumerServices: ['messenger', 'scheduler'],
));
```

`clearCache()` then ends with `DockerCompose::reloadLongRunningProcesses()`; call it yourself at the end of an install task, or of any task that clears the cache another way. It restarts the workers through Caddy's admin endpoint, on port 2019 of the PHP service, whose image must hold `curl`, and restarts the consumers. A stopped service stays stopped, a failure is a warning, as is a declared service Compose does not know, and nothing is reloaded from a worktree, since those processes serve the main checkout.

`asset-map:compile` writes `manifest.json`, `importmap.json` and `entrypoint.*.json` to `public/assets`, and AssetMapper reads them in every environment: once they exist, pages load the compiled copies and no longer see changes under `assets/`. `AssetMapper::verifyCompilation()` compiles with `--env=prod --no-debug` in the PHP service, then deletes, even when the compilation fails, the files the compilation added and those compiled manifests; the files that were already in the directory stay. It fails when no manifest remains to delete, as when the project compiles to another directory: pass it as `compiledAssetsDirectory` when `framework.asset_mapper.public_prefix` or the public directory differ. The PHP service holds the development dependencies, so a compilation that passes there can still fail in an image built without them.

A doctor step reports compiled manifests left behind. Run from a worktree, it checks the main checkout, whose pages the stack serves, and the worktree, whose files the commands run from it read:

```php
use Ogmdev\CastorDevtools\AssetMapper;

#[AsTask(name: 'assets:verify')]
function assets_verify(): void
{
    (new AssetMapper)->verifyCompilation();
}

#[AsTask(name: 'dev:doctor')]
function doctor(): int
{
    return (new Doctor(steps: [
        'Compiled assets' => fn (): array => (new AssetMapper)->compiledAssetsFindings(),
    ]))->run();
}
```

## The doctor

`Doctor::run()` walks through the checks, draws an elephant that leaves one footprint per check (coloured by its result) in an interactive terminal, then prints only what needs a gesture: the finding, the fix, the time it takes and the documentation. It changes nothing on the stack, and returns `1` when something blocks.

The generic checks come first: local subdomains, TLS certificates and whether the system trusts the authority that signed them, Docker, the platform of the built images, a configuration Compose refuses, the containers of the project that keep restarting, exited on an error, did not start or fail their healthcheck, the local ingress and, while it is stopped, the processes of the machine that hold its ports, then the stack vhosts, where a page that is a PHP fatal error blocks even behind a 200, and so does a stack none of whose subdomains has a container behind the ingress. A container that restarted several times and runs is judged on the events Docker holds for the last ten minutes: when they do not go back that far, the doctor says the restart loop is not checked instead of counting the container as running. A container whose last exit was a graceful one, a consumer that recycles itself for instance, is in no loop, however far back the events go. A project adds its own after them, or replaces them, in a `dev:doctor` task of its own, which replaces the [standard one](#standard-tasks):

```php
(new Doctor(steps: [
    'Secrets' => fn (): array => [Finding::ok('Secrets', 'present in every container.')],
]))->run();

(new Doctor(steps: $mySteps, withDefaultSteps: false))->run();
```

A step returns a list of `Finding`. A finding with `halts: true` stops the walk, for the checks that make every later one meaningless. When `supportContact` is set, the report ends with a plain text summary to hand over to that contact.

## Base images and the engine platform

A base image published for one platform only, amd64 for instance, still builds on an arm64 engine: Compose takes it without a word, and the project image runs under emulation. `docker compose build --check` reports it as the BuildKit rule `InvalidBaseImagePlatform`, without building anything, and the package reads it:

- `DockerCompose::rebuildContainers()` checks the base images with `--pull` first. When the registry serves one for another platform only, it still pulls every other service, builds the services on that base without `--pull` when the local image of the same tag fits the engine, and says which local base it used and when it was built. Where no local base fits either, it builds as before and says so. When the check itself fails, a registry refusing the credentials for instance, it says so and builds as before.
- Before `up` and `run`, which build a missing image, the services whose image is missing are checked without `--pull`, and a mismatch is reported: on start, on a one-off command, before `exec` starts a stopped service, and for the services of a profile.
- The doctor reports a built image whose platform differs from the engine.

Each message offers `hostPlatformBaseImagesCommand` in an interactive terminal, and only prints it otherwise; without it, it points to `troubleshootingDocumentationUrl`. The package runs the command as given and knows nothing of what it builds:

```php
$buildScript = getenv('BASE_IMAGES_BUILD_SCRIPT');

CurrentProject::use(new Project(
    name: 'acme',
    domain: 'acme.localhost',
    subdomains: ['app'],
    hostPlatformBaseImagesCommand: is_string($buildScript) && is_file($buildScript) ? [$buildScript] : null,
));
```

On an engine whose platform the base images are published for, the check finds nothing and the builds run as before. `baseImagePlatformGuard: BaseImagePlatformGuard::Off` removes the checks.

## The shared ingress

`Ingress::ensureRunning()` starts the `local-ingress` compose project shipped in `ingress/compose.yaml`: Traefik on `127.0.0.1:8000` (http) and `127.0.0.1:8443` (https), attached to the external Docker network `local-ingress`. A third entrypoint, `lan`, is only published while a project is served on the local network (see [The local network](#the-local-network)): `web` and `websecure` are the default entrypoints, so a router that names none never lands on it.

It works the same with one project, several, or any number of them: no project depends on another, none breaks or downgrades the ingress of another.

- The ingress carries the version of the ingress stack shipped by the package that started it (`Ingress::Version`, raised only when `ingress/compose.yaml` changes, so it can lag behind the package version). A running ingress of the same version or newer is kept as is, whichever project started it; a newer one only adds a warning to update castor-devtools in the project that is behind. An older one is recreated, once, with a message, and stays open to the local network when it was. When its image is neither on the workstation nor within reach of a pull, offline for instance, the running one is kept with a warning and the next start tries again.
- When another container publishes port 8000 or 8443 (a former project-local Traefik, typically), the start stops before compose and names that container, its compose project and the command that frees the port.
- The doctor reports the containers that carry Traefik labels the ingress ignores (no opt-in label, or not on the network), and the router names or `Host` rules claimed by two projects.
- `Ingress::restart()` recreates the ingress on purpose.

Traefik only routes containers that opt in. A project exposes a service by joining the network and labelling it:

```yaml
services:
  nginx:
    networks: [default, local-ingress]
    labels:
      local-ingress.enable: "true"
      traefik.http.routers.acme-app.rule: Host(`app.acme.localhost`)
      traefik.http.routers.acme-app.entrypoints: web,websecure

networks:
  local-ingress:
    external: true
```

Prefix router names with the project name: every project shares the same Traefik. A labelled container without router labels gets the Traefik default rule, and one that exposes several ports needs `traefik.http.services.<name>.loadbalancer.server.port`.

### Add a project

1. Pick a domain of its own under `.localhost`, such as `acme.localhost`.
2. Label each exposed service with `local-ingress.enable: "true"` and its routers, named `<project>-<service>`.
3. Join those services to the external `local-ingress` network, declared with `external: true`.
4. Describe the project with `Project` in `castor.php` (name, domain, subdomains, task names), and import the [standard tasks](#standard-tasks): their `docker:start` runs `Ingress::ensureRunning()` before `DockerCompose::startContainers()`.
5. Run the TLS task once, then the doctor.

Without Castor, a project still joins the ingress the same way: create the network once with `docker network create local-ingress`, and start the ingress with `docker compose --project-name local-ingress --file ingress/compose.yaml up -d` from a checkout of this package.

`Environment::enableTls()` asks mkcert for a `<domain>` and `*.<domain>` certificate and writes two files named after the domain: the certificate declaration, and a router that redirects that domain only from http to https. Two projects never overwrite each other.

The ingress belongs to the workstation, not to a project, so its settings are environment variables:

| Variable | Default | Use |
|---|---|---|
| `LOCAL_INGRESS_DATA_DIR` | `${XDG_DATA_HOME:-~/.local/share}/local-ingress` | certificates and dynamic configuration |
| `LOCAL_INGRESS_TRAEFIK_IMAGE` | `traefik:v3.8` | Traefik image, for instance from a registry mirror |
| `LOCAL_INGRESS_DOCKER_SOCKET` | `/var/run/docker.sock` | Docker socket, for rootless Docker or Podman |
| `LOCAL_INGRESS_TRUST_FORWARDED_HEADERS` | `false` | trust the `X-Forwarded-*` headers received on port 8000, behind a tunnel for instance |
| `LOCAL_INGRESS_LISTEN_IP` | `127.0.0.1` | the address ports 8000 and 8443 are published on; `LocalNetwork` leaves it alone |

Traefik reads the Docker socket to discover the containers. Mounted read-only or not, the socket gives full access to the Docker engine: the ingress only publishes the vhosts on the loopback, the local network only ever reaches the `lan` entrypoint (see below), and both route on the `Host` header only.

The dashboard answers on http://ingress.localhost:8000/dashboard/. Port 8000 is also the default of `php artisan serve` and `symfony server:start`: stop them before starting the ingress.

## The local network

`LocalNetwork` serves the project over https to the other devices of the local network, a phone or a tablet for instance, to try a PWA or a responsive layout on the real thing. It names the workstation by its Bonjour name (`scutil --get LocalHostName` on macOS, `hostname -s` elsewhere, plus `.local`, which phones resolve without any DNS) and by the address of the interface its default route leaves by (the one the other devices reach, rather than a Docker bridge or a VPN), asks mkcert for a certificate covering both, and serves it one of two ways:

| Method | Server | Port |
|---|---|---|
| `startSymfonyServer()` | the Symfony CLI server, on every interface, with the certificate as a p12 without password (openssl converts it: the CLI reads no other) | `8001` by default |
| `startTraefik()` | the shared ingress: a route for the workstation names on the `lan` entrypoint, forwarded to the project's own Traefik service, and the ingress recreated with that entrypoint published on every interface | `8444` |

Then `check()` reads the certificate the server sends, asked for the Bonjour name and then by the address alone as a browser opens it, and verifies it covers the names, `showStatus()` says what runs, and `stop()` stops the Symfony server it started (the one on the port remembered at start, never a `symfony serve` of your own), removes the route and recreates the ingress without the `lan` port, unless another project is still served through it.

```php
#[AsTask(name: 'lan:start', description: 'Serves the project on the local network; --via=symfony for the Symfony CLI server.')]
function lan_start(string $via = LocalNetwork::Traefik, int $port = LocalNetwork::SymfonyCliPort): void
{
    $via === LocalNetwork::SymfonyCli ? (new LocalNetwork)->startSymfonyServer($port) : (new LocalNetwork)->startTraefik();
}

#[AsTask(name: 'lan:stop', description: 'Stops serving the project on the local network.')]
function lan_stop(): void
{
    (new LocalNetwork)->stop();
}
```

A fresh certificate is issued on every start, since the address changes with the network (a running Symfony CLI server started here is restarted to serve it). The authority does not: each device trusts `rootCA.pem` from `mkcert -CAROOT` once, in its own settings, and the vhosts of every project follow. A browser sends no server name to an address, so the route also makes its certificate the default one of the ingress while it exists: the address URL gets it, and so does a request on port 8443 for a name no certificate covers, instead of the Traefik default certificate; `stop()` removes the route and the default certificate with it. Traefik keeps the first default certificate it reads in its dynamic directory: when a file of your own there already sets one, `startTraefik()` leaves it in place, writes the route without it and only advertises the name. The route forwards to the Docker service the project labels on a router of its first subdomain, on a container the ingress routes: that router needs `traefik.http.services.<router>.loadbalancer.server.port` or `traefik.http.routers.<router>.service`; routers served by another provider, such as the `noop@internal` of a redirect, are passed over.

Under WSL (`WSL_DISTRO_NAME` is set, or `/proc/version` mentions Microsoft outside a container), the distribution has the name and address of its virtual machine, which no device reaches in the default NAT networking mode, while Docker Desktop publishes the ports of the ingress on Windows. `LocalNetwork` reads the name of Windows with `hostname.exe` and the address its default route leaves by with `Find-NetRoute` through `powershell.exe`, so the Windows interop must stay on. `startTraefik()` then gives the inbound firewall rule port 8444 may need, and `check()` reminds that it reaches Windows from the virtual machine, not from the local network. A server listening inside the virtual machine is refused unless WSL shares the network of Windows: the Symfony CLI server, and the ingress when Docker Engine runs in the distribution rather than Docker Desktop. Serve through Docker Desktop, or set `networkingMode=mirrored` under `[wsl2]` in `%UserProfile%\.wslconfig`, where the Hyper-V firewall must also let the port in.

Ports 8000 and 8443 stay on `LOCAL_INGRESS_LISTEN_IP` the whole time. A device on the network only reaches port 8444, whose entrypoint serves the routes `startTraefik()` writes and nothing else: a forged `Host` header finds no other vhost there, of this project or of another. An ingress a former release left with ports 8000 and 8443 on every interface is recreated by the next `Ingress::ensureRunning()`, `startTraefik()` or `stop()` of a project on this release.

## Vite through the ingress

`Assets::buildAssets('dev')` runs the Vite dev server on the ingress network, as the host user and group, and routes `vite.<domain>` to it. It refuses to start when the ingress is down. It passes the origin to use in `VITE_DEV_SERVER_ORIGIN`: https once certificates exist, http before. In `vite.config.js`:

```js
const devServerOrigin = new URL(process.env.VITE_DEV_SERVER_ORIGIN ?? 'https://vite.acme.localhost:8443');

export default defineConfig({
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        origin: devServerOrigin.origin,
        cors: { origin: new RegExp(`^${devServerOrigin.protocol}//(?:[\\w-]+\\.)+localhost:${devServerOrigin.port}$`) },
        hmr: {
            protocol: devServerOrigin.protocol === 'https:' ? 'wss' : 'ws',
            host: devServerOrigin.hostname,
            clientPort: Number(devServerOrigin.port),
        },
    },
});
```

## Git worktrees

The containers mount the main checkout only, so a worktree must live inside it (any ignored directory will do). Tasks run from the worktree then drive the main stack on the worktree files, and `WorktreeSetup` clones `vendor` and copies `.env` from the main checkout: `castor worktree:init`, from [`tasks/worktree.php`](#standard-tasks), runs it from the worktree and refuses to run from the main checkout.

A project may live in a subdirectory of its repository, `app/` of a monorepo for instance: `Checkout::fromGit()` takes that subdirectory as the main checkout, a worktree lives inside it too, and tasks run from the worktree's own copy of the subdirectory. The repository's git directory then lies outside what the containers mount, so git commands run in a container find no repository. A checkout whose git directory lives elsewhere, a submodule for instance, is a main checkout like any other, and a worktree of a bare repository, which has no main checkout, is its own.

Compose runs with the main checkout as project directory and the worktree's compose file, plus the personal override of the main checkout when the worktree has none. A `COMPOSE_FILE` chain is kept in order, each file taken from the worktree when it has a copy. Build contexts and relative paths still resolve against the main checkout, and the stack is shared: the last checkout to start it decides the topology.

## Development

```bash
composer install
composer test
composer phpstan
composer pint
```

## Credits

- [Castor](https://github.com/jolicode/castor) by JoliCode (MIT) runs these task files.
- [Traefik](https://github.com/traefik/traefik) by Traefik Labs (MIT) serves the shared ingress.
- [mkcert](https://github.com/FiloSottile/mkcert) by Filippo Valsorda (BSD-3-Clause) issues the local certificates.

This package is not affiliated with JoliCode or Traefik Labs. Traefik is a trademark of Traefik Labs.

## License

Apache-2.0, see [LICENSE](LICENSE). Versions up to v0.1.1 were published under the MIT license.
