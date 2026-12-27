<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

enum TaskKey: string
{
    case Start = 'start';
    case Status = 'status';
    case Logs = 'logs';
    case Tls = 'tls';
    case Hosts = 'hosts';
    case AssetsDev = 'assetsDev';
    case Doctor = 'doctor';
    case Help = 'help';
    case Stop = 'stop';
    case Restart = 'restart';
    case RebuildContainers = 'rebuildContainers';
    case Urls = 'urls';
    case QualityCheck = 'qualityCheck';
    case QualityFix = 'qualityFix';

    public function isDeclaredByTheProject(): bool
    {
        return $this === self::AssetsDev || $this === self::Doctor;
    }
}
