<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Castor\Context;
use RuntimeException;

use function Castor\context;
use function Castor\io;

final readonly class InteractiveContext
{
    public static function command(?Context $context = null): Context
    {
        return ($context ?? context())->withStdioInherited()->withTimeout(null)->withAllowFailure(false);
    }

    public static function session(?Context $context = null): Context
    {
        $context ??= context();

        if (! $context->supportsInteraction()) {
            throw new RuntimeException('An interactive session needs a terminal: run the task from one, outside CI or an agent.');
        }

        return $context->withStdioInherited()->withTimeout(null)->withAllowFailure();
    }

    public static function confirm(string $question, bool $default = false): bool
    {
        return context()->supportsInteraction() && io()->confirm($question, $default);
    }
}
