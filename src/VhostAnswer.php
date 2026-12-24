<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class VhostAnswer
{
    public const string CurlFormat = "\n%{http_code}";

    private const string PhpFatalErrorPattern = '/^(?:<b>Fatal error<\/b>|(?:PHP )?Fatal error): /m';

    private function __construct(
        public string $status,
        public bool $showsPhpFatalError,
    ) {}

    public static function fromCurl(string $output): self
    {
        $lines = explode("\n", trim($output));

        return new self((string) array_pop($lines), preg_match(self::PhpFatalErrorPattern, implode("\n", $lines)) === 1);
    }

    public function isReachable(): bool
    {
        return ! in_array($this->status, ['', '000'], true);
    }

    public function describe(): string
    {
        return match (true) {
            ! $this->isReachable() => 'unreachable',
            $this->showsPhpFatalError => sprintf('HTTP %s, with a PHP fatal error in the page', $this->status),
            default => 'HTTP '.$this->status,
        };
    }
}
