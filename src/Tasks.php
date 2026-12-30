<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use InvalidArgumentException;

final readonly class Tasks
{
    public const string ServiceOption = '--service';

    public const array FrenchDescriptions = [
        'help' => 'Affiche les commandes du quotidien.',
        'doctor' => "Diagnostique l'environnement local : sous-domaines, certificats, Docker, ingress et vhosts.",
        'start' => "Démarre l'ingress partagé puis les conteneurs, ou un service avec --service=.",
        'stop' => 'Arrête les conteneurs, ou un service avec --service=.',
        'restart' => 'Redémarre les conteneurs, ou un service avec --service=.',
        'status' => "Affiche l'état des conteneurs.",
        'logs' => 'Affiche les logs ; --service= et --follow pour le débogage.',
        'rebuildContainers' => 'Reconstruit les images Compose en tirant leurs images de base.',
        'tls' => 'Installe mkcert si besoin et génère les certificats servis en https sur le port 8443.',
        'urls' => "Affiche les URL de l'application.",
        'hosts' => 'Déclare les sous-domaines *.{domain} dans /etc/hosts.',
        'qualityCheck' => 'Lance toutes les vérifications en lecture seule : PHPStan, Rector, PHP CS Fixer et règles agent.',
        'qualityFix' => 'Applique Rector puis PHP CS Fixer, qui formate ce que Rector écrit.',
        'phpstan' => 'Compile le cache Symfony de dev, puis lance les analyses PHPStan du projet.',
        'rector' => 'Compile le cache Symfony de dev, puis lance Rector, qui réécrit le code ; --dry-run pour seulement lister les changements.',
        'console' => 'Lance une commande bin/console dans le conteneur PHP ; écrire -- avant une option que Castor lit aussi, comme --help.',
        'cacheClear' => 'Vide le cache Symfony.',
        'shell' => 'Ouvre un shell dans le conteneur PHP.',
        'test' => 'Lance la suite de tests dans le conteneur PHP ; écrire -- avant une option que Castor lit aussi, comme --help.',
        'composer' => 'Lance une commande Composer dans un conteneur jetable du service PHP, puis recharge workers et consumers quand elle a changé vendor ; écrire -- avant une option que Castor lit aussi, comme --help.',
        'worktreeInit' => 'Prépare un worktree git : clone, copie et lie depuis le checkout principal ce que le projet déclare.',
        self::ServiceOption => "Le service visé, tous les services si l'option est omise.",
    ];

    /**
     * @param  array<string, string>  $descriptions
     * @param  list<string>  $disabled
     */
    public function __construct(
        public string $executable = 'castor',
        public string $start = 'docker:start',
        public string $status = 'docker:status',
        public string $logs = 'docker:logs',
        public string $tls = 'env:tls',
        public string $hosts = 'env:hosts',
        public string $assetsDev = 'assets:dev',
        public string $doctor = 'dev:doctor',
        public string $help = 'dev:help',
        public string $stop = 'docker:stop',
        public string $restart = 'docker:restart',
        public string $rebuildContainers = 'docker:rebuild-containers',
        public string $urls = 'env:urls',
        public string $qualityCheck = 'quality:check',
        public string $qualityFix = 'quality:fix',
        public string $phpstan = 'quality:phpstan',
        public string $rector = 'quality:rector',
        public string $console = 'symfony:console',
        public string $cacheClear = 'symfony:cache-clear',
        public string $shell = 'symfony:shell',
        public string $test = 'test:run',
        public string $composer = 'composer:run',
        public string $worktreeInit = 'worktree:init',
        public array $descriptions = [],
        public array $disabled = [],
        public ?string $default = null,
    ) {
        $this->refuseUnknownKeys('descriptions', array_values(array_diff(array_keys($descriptions), [self::ServiceOption])));
        $this->refuseUnknownKeys('disabled', $disabled);
        $this->refuseDefaultNoStandardTaskRuns($default);
    }

    public function command(TaskKey|string $task, string $arguments = ''): string
    {
        return trim(sprintf('%s %s %s', $this->executable, $task instanceof TaskKey ? $this->name($task) : $task, $arguments));
    }

    public function name(TaskKey $key): string
    {
        return match ($key) {
            TaskKey::Start => $this->start,
            TaskKey::Status => $this->status,
            TaskKey::Logs => $this->logs,
            TaskKey::Tls => $this->tls,
            TaskKey::Hosts => $this->hosts,
            TaskKey::AssetsDev => $this->assetsDev,
            TaskKey::Doctor => $this->doctor,
            TaskKey::Help => $this->help,
            TaskKey::Stop => $this->stop,
            TaskKey::Restart => $this->restart,
            TaskKey::RebuildContainers => $this->rebuildContainers,
            TaskKey::Urls => $this->urls,
            TaskKey::QualityCheck => $this->qualityCheck,
            TaskKey::QualityFix => $this->qualityFix,
            TaskKey::PhpStan => $this->phpstan,
            TaskKey::Rector => $this->rector,
            TaskKey::Console => $this->console,
            TaskKey::CacheClear => $this->cacheClear,
            TaskKey::Shell => $this->shell,
            TaskKey::Test => $this->test,
            TaskKey::Composer => $this->composer,
            TaskKey::WorktreeInit => $this->worktreeInit,
        };
    }

    public function serviceOptionDescription(): string
    {
        return $this->descriptions[self::ServiceOption] ?? 'The service to act on, all of them when omitted.';
    }

    public function isDisabled(TaskKey $key): bool
    {
        return in_array($key->value, $this->disabled, true);
    }

    public function isDefault(TaskKey $key): bool
    {
        return $key->value === $this->default;
    }

    private function refuseDefaultNoStandardTaskRuns(?string $default): void
    {
        if ($default === null) {
            return;
        }

        $this->refuseUnknownKeys('default', [$default]);
        $key = TaskKey::from($default);

        if ($key->isDeclaredByTheProject() || $this->isDisabled($key)) {
            throw new InvalidArgumentException(sprintf('The "default" argument of Tasks names "%s", which no standard task runs: the package does not ship it or "disabled" drops it. Mark the project task with #[AsTask(default: true)] instead.', $default));
        }
    }

    /**
     * @param  list<string>  $keys
     */
    private function refuseUnknownKeys(string $argument, array $keys): void
    {
        $known = array_column(TaskKey::cases(), 'value');
        $unknown = array_diff($keys, $known);

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown task "%s" in the "%s" argument of Tasks: use one of %s.', implode('", "', $unknown), $argument, implode(', ', $known)));
        }
    }
}
