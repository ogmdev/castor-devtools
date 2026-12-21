<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

final readonly class BaseImageMismatch
{
    private const string BuildKitRule = '/^WARNING: InvalidBaseImagePlatform\b/';

    private const string BuildKitDetail = '/^Base image (\S+) was pulled with platform "([^"]+)", expected "([^"]+)"/';

    private const string TerminalEscapeSequence = '/\e\[[0-9;?]*[A-Za-z]/';

    public function __construct(
        public string $service,
        public ?string $baseImage = null,
        public ?string $pulledPlatform = null,
        public ?string $expectedPlatform = null,
        public bool $attributed = true,
    ) {}

    /**
     * @param  list<string>  $services
     * @return list<self>|null
     */
    public static function readComposeBuildCheck(string $output, int $exitCode, array $services): ?array
    {
        $mismatches = self::parseComposeBuildCheck($output, $services);

        return $mismatches === [] && $exitCode !== 0 ? null : $mismatches;
    }

    /**
     * @param  list<string>  $services
     * @return list<self>
     */
    public static function parseComposeBuildCheck(string $output, array $services): array
    {
        $currentService = null;
        $unattributed = '';
        $flagged = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim((string) preg_replace(self::TerminalEscapeSequence, '', $line));

            if (in_array($line, $services, true)) {
                $currentService = $line;

                continue;
            }

            $key = $currentService ?? $unattributed;

            if (preg_match(self::BuildKitRule, $line) === 1) {
                $flagged[$key] ??= new self($key);

                continue;
            }

            if (($flagged[$key] ?? null)?->baseImage === null && preg_match(self::BuildKitDetail, $line, $detail) === 1) {
                $flagged[$key] = new self($key, $detail[1], $detail[2], $detail[3]);
            }
        }

        $mismatches = [];

        foreach ($services as $service) {
            $mismatch = $flagged[$service] ?? $flagged[$unattributed] ?? null;

            if ($mismatch !== null) {
                $mismatches[] = new self($service, $mismatch->baseImage, $mismatch->pulledPlatform, $mismatch->expectedPlatform, isset($flagged[$service]) || count($services) === 1);
            }
        }

        return $mismatches;
    }

    /**
     * @param  list<self>  $mismatches
     */
    public static function anyUnattributed(array $mismatches): bool
    {
        return array_any($mismatches, static fn (self $mismatch): bool => ! $mismatch->attributed);
    }

    /**
     * @param  list<self>  $mismatches
     * @return list<string>
     */
    public static function services(array $mismatches): array
    {
        return array_map(static fn (self $mismatch): string => $mismatch->service, $mismatches);
    }
}
