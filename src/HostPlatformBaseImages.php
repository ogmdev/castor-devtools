<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Symfony\Component\Process\Process;

use function Castor\context;
use function Castor\io;
use function Castor\run;

final readonly class HostPlatformBaseImages
{
    public function __construct(private DockerCompose $docker) {}

    public function isGuarding(): bool
    {
        return $this->docker->project()->baseImagePlatformGuard !== BaseImagePlatformGuard::Off;
    }

    /**
     * @param  list<string>  $services
     * @return list<string>
     */
    public function buildCheckCommand(array $services, bool $pull, ?string $profile = null): array
    {
        return $this->composeCommand($profile, ['build', '--check', ...($pull ? ['--pull'] : []), ...$services]);
    }

    /**
     * @return list<string>
     */
    public function buildEnginePlatformCommand(): array
    {
        return ['docker', 'version', '--format', '{{.Server.Os}}/{{.Server.Arch}}'];
    }

    /**
     * @return list<string>
     */
    public function buildImagePlatformCommand(string $image): array
    {
        return ['docker', 'image', 'inspect', '--format', '{{.Os}}/{{.Architecture}}', $image];
    }

    /**
     * @param  list<string>  $images
     * @return list<string>
     */
    public function buildImagesExistCommand(array $images): array
    {
        return ['docker', 'image', 'inspect', '--format', '{{.Id}}', ...$images];
    }

    /**
     * @return list<string>
     */
    public function buildImageCreatedCommand(string $image): array
    {
        return ['docker', 'image', 'inspect', '--format', '{{.Created}}', $image];
    }

    /**
     * @param  list<string>  $services
     * @return list<BaseImageMismatch>|null
     */
    public function mismatches(array $services, bool $pull, ?string $profile = null): ?array
    {
        if ($services === []) {
            return [];
        }

        $mismatches = $this->check($services, $pull, $profile);

        if ($mismatches === null || ! BaseImageMismatch::anyUnattributed($mismatches)) {
            return $mismatches;
        }

        $attributed = [];

        foreach ($services as $service) {
            $serviceMismatches = $this->check([$service], $pull, $profile);

            if ($serviceMismatches === null) {
                return null;
            }

            $attributed = [...$attributed, ...$serviceMismatches];
        }

        return $attributed;
    }

    /**
     * @return list<list<string>>
     */
    public function rebuildCommands(string $composeConfigJson, bool $noCache): array
    {
        if (! $this->isGuarding()) {
            return [$this->docker->buildRebuildImagesCommand($noCache)];
        }

        $builtServices = array_keys($this->docker->builtImagesByService($composeConfigJson));
        $mismatchedWithPull = $this->mismatches($builtServices, pull: true);

        if ($mismatchedWithPull === null) {
            io()->warning($this->uncheckedRegistryMessage());

            return [$this->docker->buildRebuildImagesCommand($noCache)];
        }

        if ($mismatchedWithPull === []) {
            return [$this->docker->buildRebuildImagesCommand($noCache)];
        }

        io()->warning($this->registryMismatchMessage($mismatchedWithPull));
        $this->offerToRebuildBaseImages();

        $keptLocally = [];
        $unverified = [];
        $withoutLocalBase = [];

        foreach ($mismatchedWithPull as $mismatch) {
            match ($this->localBaseFits($mismatch)) {
                true => $keptLocally[] = $mismatch,
                null => $unverified[] = $mismatch,
                false => $withoutLocalBase[] = $mismatch,
            };
        }

        if ($keptLocally !== []) {
            io()->note($this->keptLocallyMessage($keptLocally));
        }

        if ($unverified !== []) {
            io()->warning($this->unverifiedLocalBaseMessage($unverified));
        }

        if ($withoutLocalBase !== []) {
            io()->warning($this->noLocalBaseMessage($withoutLocalBase));
        }

        return $this->planRebuild($builtServices, $mismatchedWithPull, $withoutLocalBase, $noCache);
    }

    /**
     * @param  list<string>  $builtServices
     * @param  list<BaseImageMismatch>  $mismatchedWithPull
     * @param  list<BaseImageMismatch>  $withoutLocalBase
     * @return list<list<string>>
     */
    public function planRebuild(array $builtServices, array $mismatchedWithPull, array $withoutLocalBase, bool $noCache): array
    {
        $mismatchedServices = BaseImageMismatch::services($mismatchedWithPull);

        if ($mismatchedServices === []) {
            return [$this->docker->buildRebuildImagesCommand($noCache)];
        }

        $withoutLocalBase = BaseImageMismatch::services($withoutLocalBase);
        $pulled = [...array_diff($builtServices, $mismatchedServices), ...$withoutLocalBase];
        $keptLocally = array_diff($mismatchedServices, $withoutLocalBase);

        return array_values(array_filter([
            $pulled === [] ? null : $this->docker->buildRebuildImagesCommand($noCache, services: $pulled),
            $keptLocally === [] ? null : $this->docker->buildRebuildImagesCommand($noCache, pull: false, services: array_values($keptLocally)),
        ]));
    }

    public function fitsPlatform(string $imagePlatform, string $expectedPlatform): bool
    {
        return $imagePlatform !== '' && array_slice(explode('/', $imagePlatform), 0, 2) === array_slice(explode('/', $expectedPlatform), 0, 2);
    }

    public function warnBeforeImplicitBuild(?string $profile = null): void
    {
        if (! $this->isGuarding()) {
            return;
        }

        $builtImages = $this->docker->builtImagesByService($this->output($this->composeCommand($profile, ['config', '--format', 'json'])));

        if ($builtImages === [] || $this->succeeds($this->buildImagesExistCommand(array_values(array_unique($builtImages))))) {
            return;
        }

        $imageExists = [];
        $missingServices = [];

        foreach ($builtImages as $service => $image) {
            $imageExists[$image] ??= $this->succeeds($this->buildImagePlatformCommand($image));

            if (! $imageExists[$image]) {
                $missingServices[] = $service;
            }
        }

        $mismatches = $this->mismatches($missingServices, pull: false, profile: $profile);

        if ($mismatches === null || $mismatches === []) {
            return;
        }

        io()->warning($this->implicitBuildMessage($mismatches));
        $this->offerToRebuildBaseImages();
    }

    /**
     * @return list<Finding>
     */
    public function findings(): array
    {
        if (! $this->isGuarding()) {
            return [];
        }

        $enginePlatform = $this->output($this->buildEnginePlatformCommand());

        if ($enginePlatform === '') {
            return [];
        }

        $composeConfig = $this->output($this->docker->buildConfigCommand());

        if ($composeConfig === '') {
            return [new Finding(
                subject: 'Image platform',
                severity: FindingSeverity::Unknown,
                detail: 'not checked: docker compose does not print its configuration. This is not an extra problem.',
                remedy: sprintf('Come back to this point after the fix under "Project containers", with "%s".', $this->docker->project()->task(TaskKey::Doctor)),
                documentationUrl: $this->docker->project()->troubleshootingDocumentationUrl,
            )];
        }

        $imagePlatforms = [];

        foreach ($this->docker->builtImagesByService($composeConfig) as $image) {
            $imagePlatforms[$image] ??= $this->output($this->buildImagePlatformCommand($image));
        }

        return $this->platformFindings($enginePlatform, $imagePlatforms);
    }

    /**
     * @param  array<string, string>  $imagePlatforms
     * @return list<Finding>
     */
    public function platformFindings(string $enginePlatform, array $imagePlatforms): array
    {
        $foreign = array_filter($imagePlatforms, static fn (string $platform): bool => $platform !== '' && $platform !== $enginePlatform);

        if ($foreign === []) {
            return [Finding::ok('Image platform', sprintf('the built images match the %s engine.', $enginePlatform))];
        }

        $project = $this->docker->project();

        return array_map(fn (string $platform, string $image): Finding => new Finding(
            subject: 'Image platform',
            severity: FindingSeverity::Warning,
            detail: sprintf('%s is %s on a %s engine: its containers run under emulation.', $image, $platform, $enginePlatform),
            remedy: sprintf('Run "%s", which keeps the local base images when the registry does not publish them for %s. %s', $project->task(TaskKey::RebuildContainers), $enginePlatform, $this->rebuildAdvice()),
            documentationUrl: $project->troubleshootingDocumentationUrl,
        ), $foreign, array_keys($foreign));
    }

    /**
     * @param  list<BaseImageMismatch>  $mismatches
     */
    public function registryMismatchMessage(array $mismatches): string
    {
        return implode(PHP_EOL, array_map(
            static fn (BaseImageMismatch $mismatch): string => sprintf(
                'The registry serves %s for %s only, not %s: "--pull" would build %s on it, under emulation.',
                $mismatch->baseImage ?? 'a base image',
                $mismatch->pulledPlatform ?? 'another platform',
                $mismatch->expectedPlatform ?? 'this engine',
                $mismatch->service,
            ),
            $mismatches,
        ));
    }

    /**
     * @param  list<BaseImageMismatch>  $mismatches
     */
    public function keptLocallyMessage(array $mismatches): string
    {
        return implode(PHP_EOL, array_map(
            fn (BaseImageMismatch $mismatch): string => sprintf(
                '%s is built without "--pull", on the local %s%s.',
                $mismatch->service,
                $mismatch->baseImage ?? 'base image',
                $mismatch->baseImage === null ? '' : $this->builtOn($mismatch->baseImage),
            ),
            $mismatches,
        ));
    }

    public function uncheckedRegistryMessage(): string
    {
        return 'The base images could not be checked against the platform of the engine: the images are built with "--pull", as before.';
    }

    /**
     * @param  list<BaseImageMismatch>  $mismatches
     */
    public function unverifiedLocalBaseMessage(array $mismatches): string
    {
        return implode(PHP_EOL, array_map(
            static fn (BaseImageMismatch $mismatch): string => sprintf(
                'The local %s could not be checked: %s is built without "--pull", on the local image of that tag if there is one, else on the registry image.',
                $mismatch->baseImage ?? 'base image',
                $mismatch->service,
            ),
            $mismatches,
        ));
    }

    /**
     * @param  list<BaseImageMismatch>  $mismatches
     */
    public function noLocalBaseMessage(array $mismatches): string
    {
        return implode(PHP_EOL, [
            ...array_map(
                static fn (BaseImageMismatch $mismatch): string => sprintf(
                    'No local %s for %s either: %s is built on the registry image, under emulation.',
                    $mismatch->baseImage ?? 'base image',
                    $mismatch->expectedPlatform ?? 'this engine',
                    $mismatch->service,
                ),
                $mismatches,
            ),
            $this->rebuildAdvice(),
        ]);
    }

    /**
     * @param  list<BaseImageMismatch>  $mismatches
     */
    public function implicitBuildMessage(array $mismatches): string
    {
        return implode(PHP_EOL, [
            ...array_map(
                static fn (BaseImageMismatch $mismatch): string => sprintf(
                    'The image of %s is missing and would be built on %s for %s, not %s: its containers would run under emulation.',
                    $mismatch->service,
                    $mismatch->baseImage ?? 'a base image',
                    $mismatch->pulledPlatform ?? 'another platform',
                    $mismatch->expectedPlatform ?? 'this engine',
                ),
                $mismatches,
            ),
            $this->rebuildAdvice(),
        ]);
    }

    public function rebuildAdvice(): string
    {
        $project = $this->docker->project();

        if ($project->hostPlatformBaseImagesCommand !== null) {
            return sprintf('Rebuild the base images for this engine with "%s".', implode(' ', $project->hostPlatformBaseImagesCommand));
        }

        if ($project->troubleshootingDocumentationUrl !== null) {
            return sprintf('Rebuild the base images for this engine locally, under the same tags: %s', $project->troubleshootingDocumentationUrl);
        }

        return 'Rebuild the base images for this engine locally, under the same tags.';
    }

    private function offerToRebuildBaseImages(): void
    {
        $command = $this->docker->project()->hostPlatformBaseImagesCommand;

        if ($command === null || ! InteractiveContext::confirm(sprintf('Rebuild the base images now with "%s"?', implode(' ', $command)), true)) {
            return;
        }

        run($command, InteractiveContext::whenSupported());
    }

    private function builtOn(string $image): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/', $this->output($this->buildImageCreatedCommand($image)), $created) !== 1) {
            return '';
        }

        return sprintf(', built %s %s', $created[1], $created[2]);
    }

    private function localBaseFits(BaseImageMismatch $mismatch): ?bool
    {
        if ($mismatch->baseImage !== null && $mismatch->expectedPlatform !== null) {
            return $this->fitsPlatform($this->output($this->buildImagePlatformCommand($mismatch->baseImage)), $mismatch->expectedPlatform);
        }

        $localMismatches = $this->mismatches([$mismatch->service], pull: false);

        return $localMismatches === null ? null : $localMismatches === [];
    }

    /**
     * @param  list<string>  $services
     * @return list<BaseImageMismatch>|null
     */
    private function check(array $services, bool $pull, ?string $profile): ?array
    {
        $process = $this->capture($this->buildCheckCommand($services, $pull, $profile));

        return BaseImageMismatch::readComposeBuildCheck((string) $process->getOutput(), $process->getExitCode() ?? 1, $services);
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private function composeCommand(?string $profile, array $arguments): array
    {
        return $profile === null ? $this->docker->buildComposeCommand($arguments) : $this->docker->buildProfiledComposeCommand($profile, $arguments);
    }

    /**
     * @param  list<string>  $command
     */
    private function output(array $command): string
    {
        return trim((string) $this->capture($command)->getOutput());
    }

    /**
     * @param  list<string>  $command
     */
    private function succeeds(array $command): bool
    {
        return $this->capture($command)->getExitCode() === 0;
    }

    /**
     * @param  list<string>  $command
     */
    private function capture(array $command): Process
    {
        return run($command, context()->withAllowFailure()->withQuiet()->withPty(false));
    }
}
