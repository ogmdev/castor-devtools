<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Symfony\Component\Process\ExecutableFinder;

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
}
