<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use InvalidArgumentException;

final readonly class Tasks
{
    public const array FrenchDescriptions = [
        'help' => 'Affiche les commandes du quotidien.',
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
    ];

    public const array ProjectDeclaredTasks = ['assetsDev', 'doctor'];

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
        public array $descriptions = [],
        public array $disabled = [],
        public ?string $default = null,
    ) {
        $this->refuseUnknownKeys('descriptions', array_keys($descriptions));
        $this->refuseUnknownKeys('disabled', $disabled);
        $this->refuseDefaultNoStandardTaskRuns($default);
    }

    public function command(string $task, string $arguments = ''): string
    {
        return trim(sprintf('%s %s %s', $this->executable, $task, $arguments));
    }

    /**
     * @return array<string, string>
     */
    public function names(): array
    {
        return [
            'start' => $this->start,
            'status' => $this->status,
            'logs' => $this->logs,
            'tls' => $this->tls,
            'hosts' => $this->hosts,
            'assetsDev' => $this->assetsDev,
            'doctor' => $this->doctor,
            'help' => $this->help,
            'stop' => $this->stop,
            'restart' => $this->restart,
            'rebuildContainers' => $this->rebuildContainers,
            'urls' => $this->urls,
            'qualityCheck' => $this->qualityCheck,
            'qualityFix' => $this->qualityFix,
        ];
    }

    public function isDisabled(string $key): bool
    {
        return in_array($key, $this->disabled, true);
    }

    public function isDefault(string $key): bool
    {
        return $key === $this->default;
    }

    private function refuseDefaultNoStandardTaskRuns(?string $default): void
    {
        if ($default === null) {
            return;
        }

        $this->refuseUnknownKeys('default', [$default]);

        if (in_array($default, self::ProjectDeclaredTasks, true) || $this->isDisabled($default)) {
            throw new InvalidArgumentException(sprintf('The "default" argument of Tasks names "%s", which no standard task runs: the package does not ship it or "disabled" drops it. Mark the project task with #[AsTask(default: true)] instead.', $default));
        }
    }

    /**
     * @param  list<string>  $keys
     */
    private function refuseUnknownKeys(string $argument, array $keys): void
    {
        $unknown = array_diff($keys, array_keys($this->names()));

        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown task "%s" in the "%s" argument of Tasks: use one of %s.', implode('", "', $unknown), $argument, implode(', ', array_keys($this->names()))));
        }
    }
}
