<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

use function Castor\io;

final readonly class AssetMapper
{
    public const string SymfonyDefaultCompiledAssetsDirectory = 'public/assets';

    private const array SymfonyCompiledConfigFileNames = ['manifest.json', 'importmap.json'];

    private const string SymfonyCompiledEntrypointPattern = 'entrypoint.*.json';

    private Project $project;

    private Checkout $checkout;

    private DockerCompose $docker;

    private string $compiledAssetsDirectory;

    public function __construct(?Project $project = null, ?Checkout $checkout = null, string $compiledAssetsDirectory = self::SymfonyDefaultCompiledAssetsDirectory)
    {
        $this->project = $project ?? CurrentProject::get();
        $this->checkout = $checkout ?? CurrentCheckout::get();
        $this->docker = new DockerCompose($this->project, $this->checkout);
        $this->compiledAssetsDirectory = trim($compiledAssetsDirectory, '/');
    }

    public function verifyCompilation(string $environment = 'prod'): void
    {
        $filesBeforeCompilation = $this->filesInCompiledAssetsDirectory();

        try {
            $output = (new SymfonyApp($this->docker))->captureConsoleCommand(['asset-map:compile', '--env='.$environment, '--no-debug']);
        } catch (Throwable $compilationFailure) {
            $this->removeFilesCompiledSinceKeepingFailure($filesBeforeCompilation);

            throw $compilationFailure;
        }

        io()->writeln(OutputFormatter::escape($output));

        $compiledHere = $this->compiledConfigFilesIn($this->checkout) !== [];
        $this->removeFilesCompiledSince($filesBeforeCompilation);

        if (! $compiledHere) {
            throw new RuntimeException($this->compiledElsewhereMessage());
        }

        $leftBehind = $this->compiledConfigFilesIn($this->checkout);

        if ($leftBehind !== []) {
            throw new RuntimeException(sprintf('The compiled files %s are still there: delete them, or every page keeps loading the compiled copies.', implode(', ', $leftBehind)));
        }
    }

    /**
     * @param  list<string>  $filesBeforeCompilation
     * @return list<string>|null
     */
    public function buildCleanupCommand(array $filesBeforeCompilation): ?array
    {
        $filesToRemove = array_values(array_unique([
            ...array_diff($this->filesInCompiledAssetsDirectory(), $filesBeforeCompilation),
            ...$this->compiledConfigFilesIn($this->checkout),
        ]));

        if ($filesToRemove === []) {
            return null;
        }

        return [
            'sh',
            '-c',
            'rm -f -- "$@" && find "$0" -depth -type d -empty -delete',
            $this->containerPath($this->checkout, $this->compiledAssetsDirectory),
            ...array_map(fn (string $file): string => $this->containerPath($this->checkout, $file), $filesToRemove),
        ];
    }

    /**
     * @return list<string>
     */
    public function filesInCompiledAssetsDirectory(): array
    {
        $directory = $this->checkout->workingDirectory().'/'.$this->compiledAssetsDirectory;

        if (! is_dir($directory)) {
            return [];
        }

        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = $this->compiledAssetsDirectory.substr($file->getPathname(), strlen($directory));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return list<Finding>
     */
    public function compiledAssetsFindings(): array
    {
        $mainCheckout = Checkout::main($this->checkout->mainDirectory);

        if (! $this->checkout->isWorktree()) {
            return [$this->compiledAssetsFinding($mainCheckout, 'Compiled assets', 'the pages')];
        }

        return [
            $this->compiledAssetsFinding($mainCheckout, 'Compiled assets of the main checkout', 'the pages the stack serves'),
            $this->compiledAssetsFinding($this->checkout, 'Compiled assets of this worktree', 'the commands run from this worktree'),
        ];
    }

    private function compiledAssetsFinding(Checkout $checkout, string $subject, string $readers): Finding
    {
        $files = $this->compiledConfigFilesIn($checkout);

        if ($files === []) {
            return Finding::ok($subject, sprintf('no compiled manifest in %s: %s load assets/ as it changes.', $this->compiledAssetsDirectory, $readers));
        }

        $removeCommand = $this->docker->buildExecCommand(
            $this->docker->phpService(),
            ['rm', '-f', '--', ...array_map(fn (string $file): string => $this->containerPath($checkout, $file), $files)],
        );

        return new Finding(
            subject: $subject,
            severity: FindingSeverity::Warning,
            detail: sprintf('%s exist in %s, so %s load the compiled copies and ignore later changes under assets/.', implode(', ', $files), $checkout->workingDirectory(), $readers),
            remedy: sprintf('With the stack running ("%s"), delete them with "%s".', $this->project->task($this->project->tasks->start), self::shellLine($removeCommand)),
            effort: 'one command, a few seconds',
            documentationUrl: $this->project->troubleshootingDocumentationUrl,
        );
    }

    /**
     * @param  list<string>  $filesBeforeCompilation
     */
    private function removeFilesCompiledSince(array $filesBeforeCompilation): void
    {
        $command = $this->buildCleanupCommand($filesBeforeCompilation);

        if ($command !== null) {
            $this->docker->runCommandInService($this->docker->phpService(), $command);
        }
    }

    /**
     * @param  list<string>  $filesBeforeCompilation
     */
    private function removeFilesCompiledSinceKeepingFailure(array $filesBeforeCompilation): void
    {
        try {
            $this->removeFilesCompiledSince($filesBeforeCompilation);
        } catch (Throwable $cleanupFailure) {
            io()->warning(sprintf('The compiled files could not be deleted: %s', $cleanupFailure->getMessage()));
        }
    }

    /**
     * @return list<string>
     */
    private function compiledConfigFilesIn(Checkout $checkout): array
    {
        $directory = $checkout->workingDirectory().'/'.$this->compiledAssetsDirectory;
        $candidates = [
            ...array_map(static fn (string $name): string => $directory.'/'.$name, self::SymfonyCompiledConfigFileNames),
            ...(glob($directory.'/'.self::SymfonyCompiledEntrypointPattern) ?: []),
        ];

        return array_values(array_map(
            fn (string $path): string => $this->compiledAssetsDirectory.'/'.basename($path),
            array_filter($candidates, is_file(...)),
        ));
    }

    private function compiledElsewhereMessage(): string
    {
        return sprintf(
            'asset-map:compile succeeded but wrote no manifest to %s: AssetMapper compiles to another directory, which now holds the compiled copies. Delete them, then pass that directory (the public directory followed by framework.asset_mapper.public_prefix) as compiledAssetsDirectory.',
            $this->checkout->workingDirectory().'/'.$this->compiledAssetsDirectory,
        );
    }

    private function containerPath(Checkout $checkout, string $relativePath): string
    {
        return $checkout->containerWorkingDirectory($this->project->containerRoot).'/'.$relativePath;
    }

    /**
     * @param  list<string>  $command
     */
    private static function shellLine(array $command): string
    {
        return implode(' ', array_map(
            static fn (string $argument): string => preg_match('#^[\w@%+=:,./-]+$#', $argument) === 1 ? $argument : escapeshellarg($argument),
            $command,
        ));
    }
}
