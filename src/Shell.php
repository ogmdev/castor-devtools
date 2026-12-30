<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

use function Castor\capture;

/**
 * @internal
 */
final readonly class Shell
{
    /**
     * @phpstan-impure
     */
    public static function hasBinary(string $binary): bool
    {
        return new ExecutableFinder()->find($binary) !== null;
    }

    public static function readableFileContents(string $path): ?string
    {
        try {
            return new Filesystem()->readFile($path);
        } catch (IOException) {
            return null;
        }
    }

    public static function hostUser(): string
    {
        return sprintf('%s:%s', capture('id -u'), capture('id -g'));
    }

    public static function isWsl(): bool
    {
        return PHP_OS_FAMILY === 'Linux' && self::detectsWsl(
            self::readableFileContents('/proc/version') ?? '',
            getenv('WSL_DISTRO_NAME') ?: null,
            file_exists('/.dockerenv') || file_exists('/run/.containerenv'),
        );
    }

    /**
     * A container on Docker Desktop for Windows runs the kernel of WSL without being a WSL distribution.
     */
    public static function detectsWsl(string $kernelVersion, ?string $distroName, bool $inContainer): bool
    {
        return ($distroName !== null && $distroName !== '') || (! $inContainer && stripos($kernelVersion, 'microsoft') !== false);
    }
}
