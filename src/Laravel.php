<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class Laravel extends Framework
{
    protected function consoleCommand(): array
    {
        return ['php', 'artisan'];
    }

    protected function cacheClearArguments(): array
    {
        return ['optimize:clear'];
    }

    protected function defaultTestCommands(): array
    {
        return [
            ['php', 'artisan', 'config:clear', '--ansi'],
            ['php', 'artisan', 'test', '--compact', '--parallel'],
        ];
    }
}
