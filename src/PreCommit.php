<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

use function Castor\capture;
use function Castor\fs;
use function Castor\run;

final readonly class PreCommit
{
    public function installHooks(bool $installHookEnvironments = true): void
    {
        $this->runPreCommitCommand($this->buildInstallArguments($installHookEnvironments));
    }

    public function uninstallHooks(): void
    {
        $preCommitExecutable = $this->findPreCommitExecutable();

        if ($preCommitExecutable !== null) {
            run($this->buildPreCommitCommand($preCommitExecutable, $this->buildUninstallArguments()), InteractiveContext::whenSupported());

            return;
        }

        $this->removeGitHookIfItExists();
    }

    /**
     * @param  list<string>  $arguments
     */
    public function runPreCommitCommand(array $arguments): void
    {
        run($this->buildPreCommitCommand($this->ensurePreCommitExecutable(), $arguments), InteractiveContext::whenSupported());
    }

    /**
     * @return list<string>
     */
    public function buildInstallArguments(bool $installHookEnvironments = true): array
    {
        return ['install', ...($installHookEnvironments ? ['--install-hooks'] : [])];
    }

    /**
     * @return list<string>
     */
    public function buildUninstallArguments(): array
    {
        return ['uninstall'];
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public function buildPreCommitCommand(string $preCommitExecutable, array $arguments): array
    {
        return [$preCommitExecutable, ...$arguments];
    }

    /**
     * @return list<string>
     */
    public function buildInstallToolCommand(string $installStrategy): array
    {
        return match ($installStrategy) {
            'brew' => ['brew', 'install', 'pre-commit'],
            'pipx' => ['pipx', 'install', 'pre-commit'],
            'python3' => ['python3', '-m', 'pip', 'install', '--user', 'pre-commit'],
            'python' => ['python', '-m', 'pip', 'install', '--user', 'pre-commit'],
            default => throw new RuntimeException(sprintf('Unsupported pre-commit install strategy "%s".', $installStrategy)),
        };
    }

    /**
     * @param  list<string>  $installCommand
     */
    public function missingPreCommitMessage(array $installCommand): string
    {
        return sprintf('pre-commit is required to manage the git hooks: install it (for instance with "%s"), then run the command again.', implode(' ', $installCommand));
    }

    /**
     * @param  array<string, bool>  $availableCommands
     */
    public function chooseInstallStrategy(array $availableCommands): ?string
    {
        foreach (['brew', 'pipx', 'python3', 'python'] as $command) {
            if (($availableCommands[$command] ?? false) === true) {
                return $command;
            }
        }

        return null;
    }

    private function ensurePreCommitExecutable(): string
    {
        $preCommitExecutable = $this->findPreCommitExecutable();

        if ($preCommitExecutable !== null) {
            return $preCommitExecutable;
        }

        $installStrategy = $this->detectInstallStrategy();

        if ($installStrategy === null) {
            throw new RuntimeException('Unable to install pre-commit: install brew, pipx, python3 or python first.');
        }

        $installCommand = $this->buildInstallToolCommand($installStrategy);

        if (! InteractiveContext::confirm(sprintf('pre-commit is missing. Install it now (%s)?', implode(' ', $installCommand)))) {
            throw new RuntimeException($this->missingPreCommitMessage($installCommand));
        }

        run($installCommand, InteractiveContext::whenSupported());

        $preCommitExecutable = $this->findPreCommitExecutable();

        if ($preCommitExecutable === null) {
            throw new RuntimeException('pre-commit was installed but cannot be found in PATH. Restart your shell or add ~/.local/bin to PATH.');
        }

        return $preCommitExecutable;
    }

    private function detectInstallStrategy(): ?string
    {
        return $this->chooseInstallStrategy([
            'brew' => Shell::hasBinary('brew'),
            'pipx' => Shell::hasBinary('pipx'),
            'python3' => Shell::hasBinary('python3'),
            'python' => Shell::hasBinary('python'),
        ]);
    }

    private function findPreCommitExecutable(): ?string
    {
        $homeDirectory = rtrim((string) getenv('HOME'), '/');

        return new ExecutableFinder()->find('pre-commit', extraDirs: [
            $homeDirectory.'/.local/bin',
            ...glob($homeDirectory.'/Library/Python/*/bin', GLOB_ONLYDIR) ?: [],
        ]);
    }

    private function removeGitHookIfItExists(): void
    {
        $hookPath = trim(capture('git rev-parse --path-format=absolute --git-path hooks/pre-commit'));

        if ($hookPath === '' || ! is_file($hookPath)) {
            return;
        }

        $hookContent = file_get_contents($hookPath);

        if ($hookContent === false || ! str_contains($hookContent, 'pre-commit')) {
            return;
        }

        fs()->remove($hookPath);
    }
}
