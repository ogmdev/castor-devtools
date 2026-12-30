<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use LogicException;
use RuntimeException;

use function Castor\context;

final class CurrentCheckout
{
    private static ?Checkout $checkout = null;

    public static function use(Checkout $checkout): void
    {
        self::$checkout = $checkout;
    }

    public static function get(): Checkout
    {
        return self::$checkout ??= Checkout::fromGit(self::directoryTheTasksRunIn());
    }

    public static function reset(): void
    {
        self::$checkout = null;
    }

    private static function directoryTheTasksRunIn(): string
    {
        try {
            return context()->workingDirectory;
        } catch (LogicException|RuntimeException) {
            return (string) getcwd();
        }
    }
}
