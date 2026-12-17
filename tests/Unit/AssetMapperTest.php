<?php

declare(strict_types=1);

use Ogmdev\CastorDevtools\AssetMapper;
use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\FindingSeverity;

test('the doctor run from a worktree flags the compiled files of the served main checkout and of the worktree, each with a command deleting only them', function (): void {
    $main = temporaryDirectory('castor devtools-assets');
    $worktree = $main.'/.claude/worktrees/feature';
    mkdir($main.'/public/assets', 0777, true);
    mkdir($worktree.'/public/assets', 0777, true);
    file_put_contents($main.'/public/assets/entrypoint.app.json', '{}');
    file_put_contents($worktree.'/public/assets/manifest.json', '{}');

    [$servedPages, $worktreeCommands] = (new AssetMapper(sampleProject(), Checkout::fromGitPaths($main.'/.git', $main.'/.git/worktrees/feature', $worktree)))->compiledAssetsFindings();

    expect($servedPages->severity)->toBe(FindingSeverity::Warning)
        ->and($servedPages->remedy)->toEndWith('php-app rm -f -- /var/www/html/public/assets/entrypoint.app.json".')
        ->and($worktreeCommands->severity)->toBe(FindingSeverity::Warning)
        ->and($worktreeCommands->remedy)->toContain("--project-directory '".$main."'")
        ->and($worktreeCommands->remedy)->toEndWith('php-app rm -f -- /var/www/html/.claude/worktrees/feature/public/assets/manifest.json".');
});

test('the cleanup after a compilation deletes what it compiled and the compiled manifests, and keeps the files that were there before', function (): void {
    $main = temporaryDirectory('castor-devtools-assets');
    mkdir($main.'/public/assets/img', 0777, true);
    file_put_contents($main.'/public/assets/img/logo.png', 'committed');
    file_put_contents($main.'/public/assets/manifest.json', '{}');
    $assetMapper = new AssetMapper(sampleProject(), Checkout::main($main));
    $filesBeforeCompilation = $assetMapper->filesInCompiledAssetsDirectory();

    mkdir($main.'/public/assets/vendor');
    file_put_contents($main.'/public/assets/vendor/stimulus-abc123.js', '');
    file_put_contents($main.'/public/assets/importmap.json', '{}');

    expect($assetMapper->buildCleanupCommand($filesBeforeCompilation))->toBe([
        'sh',
        '-c',
        'rm -f -- "$@" && find "$0" -depth -type d -empty -delete',
        '/var/www/html/public/assets',
        '/var/www/html/public/assets/importmap.json',
        '/var/www/html/public/assets/vendor/stimulus-abc123.js',
        '/var/www/html/public/assets/manifest.json',
    ]);
});
