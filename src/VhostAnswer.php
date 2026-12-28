<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class VhostAnswer
{
    public const string CurlFormat = "\n%{http_code}";

    private const string PhpFatalErrorPattern = '/^(?:<b>Fatal error<\/b>|(?:PHP )?Fatal error): /m';

    private const string TraefikUnroutedPage = '404 page not found';

    private function __construct(
        public string $status,
        public bool $showsPhpFatalError,
        public bool $isUnroutedByTheIngress,
    ) {}

    public static function fromCurl(string $output): self
    {
        $lines = explode("\n", trim($output));
        $status = (string) array_pop($lines);
        $page = implode("\n", $lines);

        return new self(
            $status,
            preg_match(self::PhpFatalErrorPattern, $page) === 1,
            $status === '404' && trim($page) === self::TraefikUnroutedPage,
        );
    }

    public function isReachable(): bool
    {
        return ! in_array($this->status, ['', '000'], true);
    }

    public function describe(): string
    {
        return match (true) {
            ! $this->isReachable() => 'unreachable',
            $this->isUnroutedByTheIngress => 'HTTP 404 of the ingress, no container is routed',
            $this->showsPhpFatalError => sprintf('HTTP %s, with a PHP fatal error in the page', $this->status),
            default => 'HTTP '.$this->status,
        };
    }
}
