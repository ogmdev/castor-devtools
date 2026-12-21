<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\BaseImageMismatch;
use Ogmdev\CastorDevtools\BaseImagePlatformGuard;
use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\DockerCompose;
use Ogmdev\CastorDevtools\FindingSeverity;
use Ogmdev\CastorDevtools\HostPlatformBaseImages;
use Ogmdev\CastorDevtools\Tasks;

/**
 * @param  array<string, mixed>  $overrides
 */
function hostPlatform(array $overrides = []): HostPlatformBaseImages
{
    return new HostPlatformBaseImages(new DockerCompose(sampleProject($overrides), Checkout::main('/home/dev/acme')));
}

function amd64OnlyBase(string $service): BaseImageMismatch
{
    return new BaseImageMismatch($service, 'registry.example/acme/php-base-dev:8.5', 'linux/amd64', 'linux/arm64');
}

test('the build check blames the service whose base image the registry serves for another platform only', function (): void {
    $output = (string) file_get_contents(dirname(__DIR__).'/Fixtures/compose-build-check-invalid-base-image-platform.txt');

    expect(BaseImageMismatch::parseComposeBuildCheck($output, ['php', 'database']))->toEqual([amd64OnlyBase('php')])
        ->and(BaseImageMismatch::parseComposeBuildCheck('Check complete, no warnings found.', ['php']))->toBe([])
        ->and(hostPlatform()->buildCheckCommand(['php'], pull: true))->toBe(['docker', 'compose', 'build', '--check', '--pull', 'php'])
        ->and(hostPlatform()->buildCheckCommand(['tools'], pull: false, profile: 'tools'))->toBe(['docker', 'compose', '--profile', 'tools', 'build', '--check', 'tools']);
});

test('the build check is read whatever the buildx version appends to the rule or the terminal adds around it', function (): void {
    $detail = 'Base image registry.example/acme/php-base-dev:8.5 was pulled with platform "linux/amd64", expected "linux/arm64" for current build';

    expect(BaseImageMismatch::parseComposeBuildCheck("php\nWARNING: InvalidBaseImagePlatform - https://docs.docker.com/go/dockerfile/rule/invalid-base-image-platform/\n".$detail, ['php']))->toEqual([amd64OnlyBase('php')])
        ->and(BaseImageMismatch::parseComposeBuildCheck("\e[1mphp\e[0m\r\n\e[33mWARNING: InvalidBaseImagePlatform\e[0m\r\n".$detail, ['php', 'database']))->toEqual([amd64OnlyBase('php')])
        ->and(BaseImageMismatch::parseComposeBuildCheck("php\n".$detail, ['php', 'database']))->toEqual([amd64OnlyBase('php')]);
});

test('a build check that fails without reporting the rule is inconclusive, not clean', function (): void {
    expect(BaseImageMismatch::readComposeBuildCheck('failed to resolve source metadata: unauthorized', 1, ['php']))->toBeNull()
        ->and(BaseImageMismatch::readComposeBuildCheck('Check complete, no warnings found.', 0, ['php']))->toBe([])
        ->and(BaseImageMismatch::readComposeBuildCheck('WARNING: InvalidBaseImagePlatform', 1, ['php']))->toEqual([new BaseImageMismatch('php')]);
});

test('a platform warning the check does not attribute to a service flags every checked service as unattributed, to be checked one by one', function (): void {
    $mismatches = BaseImageMismatch::parseComposeBuildCheck('WARNING: InvalidBaseImagePlatform', ['php', 'worker']);

    expect(BaseImageMismatch::services($mismatches))->toBe(['php', 'worker'])
        ->and(BaseImageMismatch::anyUnattributed($mismatches))->toBeTrue()
        ->and(BaseImageMismatch::anyUnattributed(BaseImageMismatch::parseComposeBuildCheck('WARNING: InvalidBaseImagePlatform', ['php'])))->toBeFalse();
});

test('a local base fits the engine only when it exists for the expected platform', function (): void {
    expect(hostPlatform()->fitsPlatform('linux/arm64', 'linux/arm64'))->toBeTrue()
        ->and(hostPlatform()->fitsPlatform('linux/arm64', 'linux/arm64/v8'))->toBeTrue()
        ->and(hostPlatform()->fitsPlatform('linux/amd64', 'linux/arm64'))->toBeFalse()
        ->and(hostPlatform()->fitsPlatform('', 'linux/arm64'))->toBeFalse();
});

test('the rebuild pulls the healthy services, keeps the local base where the registry lacks the platform, and pulls as before where no local base fits either', function (): void {
    expect(hostPlatform()->planRebuild(['php', 'database', 'worker'], [amd64OnlyBase('php'), amd64OnlyBase('worker')], [amd64OnlyBase('worker')], noCache: true))->toBe([
        ['docker', 'compose', 'build', '--pull', '--no-cache', 'database', 'worker'],
        ['docker', 'compose', 'build', '--no-cache', 'php'],
    ])
        ->and(hostPlatform()->planRebuild(['php'], [], [], noCache: false))->toBe([['docker', 'compose', 'build', '--pull']]);
});

test('with the guard off, the rebuild pulls every base image as before, without checking them', function (): void {
    expect(hostPlatform(['baseImagePlatformGuard' => BaseImagePlatformGuard::Off])->rebuildCommands('{"services":{"php":{"build":{}}}}', noCache: false))
        ->toBe([['docker', 'compose', 'build', '--pull']]);
});

test('a built service without an image name is looked up under the name compose gives it', function (): void {
    $config = json_encode(['name' => 'acme', 'services' => [
        'php' => ['image' => 'acme-php-dev', 'build' => ['context' => '.']],
        'database' => ['build' => ['context' => 'docker/database']],
        'cache' => ['image' => 'redis:8-alpine'],
    ]], JSON_THROW_ON_ERROR);

    expect(compose()->builtImagesByService($config))->toBe(['php' => 'acme-php-dev', 'database' => 'acme-database']);
});

test('the doctor flags a built image of another platform than the engine and ignores the images not built yet', function (): void {
    $findings = hostPlatform(['tasks' => new Tasks(executable: './castor')])->platformFindings('linux/arm64', ['acme-php-dev' => 'linux/amd64', 'acme-database' => 'linux/arm64', 'acme-worker' => '']);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->severity)->toBe(FindingSeverity::Warning)
        ->and($findings[0]->detail)->toBe('acme-php-dev is linux/amd64 on a linux/arm64 engine: its containers run under emulation.')
        ->and($findings[0]->remedy)->toContain('"./castor docker:rebuild-containers"')
        ->and(hostPlatform()->platformFindings('linux/amd64', ['acme-php-dev' => 'linux/amd64'])[0]->severity)->toBe(FindingSeverity::Ok);
});

test('without a rebuild command, the advice sends the developer to the documentation the project declares', function (): void {
    expect(hostPlatform(['hostPlatformBaseImagesCommand' => ['/opt/images/build.sh']])->rebuildAdvice())->toBe('Rebuild the base images for this engine with "/opt/images/build.sh".')
        ->and(hostPlatform(['troubleshootingDocumentationUrl' => 'https://example.test/faq'])->rebuildAdvice())->toBe('Rebuild the base images for this engine locally, under the same tags: https://example.test/faq')
        ->and(hostPlatform()->rebuildAdvice())->toBe('Rebuild the base images for this engine locally, under the same tags.');
});
