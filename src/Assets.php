<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use InvalidArgumentException;

use function Castor\run;

final readonly class Assets
{
    private Environment $environment;

    private Node $node;

    public function __construct(string $projectDirectory, ?Environment $environment = null, ?Project $project = null)
    {
        $project ??= CurrentProject::get();
        $this->environment = $environment ?? new Environment($project);
        $this->node = new Node($projectDirectory, $project);
    }

    public function buildAssets(string $action, bool $clean = false, bool $pull = false): void
    {
        $this->assertSupportedAction($action);

        if ($action === 'dev') {
            $this->environment->ensureIngressIsRunning();
        }

        if ($pull) {
            $this->node->pullImage();
        }

        $this->node->stopRunningContainer();

        run($this->buildDockerRunCommand($action, $clean, $this->node->hostUser()), InteractiveContext::whenSupported());
    }

    /**
     * @return list<string>
     */
    public function buildDockerRunCommand(string $action, bool $clean = false, string $user = '1000:1000'): array
    {
        return $this->node->buildDockerRunCommand(
            $this->npmCommands($action),
            $clean,
            $user,
            $action === 'dev' ? $this->environment->viteContainerOptions() : [],
        );
    }

    public function buildAssetShellCommand(string $action, bool $clean = false): string
    {
        return $this->node->buildShellCommand($this->npmCommands($action), $clean);
    }

    /**
     * @return list<string>
     */
    private function npmCommands(string $action): array
    {
        $this->assertSupportedAction($action);

        return [
            $this->node->buildNpmShellCommand(['ci']),
            $this->node->buildNpmShellCommand(['run', $action]),
        ];
    }

    private function assertSupportedAction(string $action): void
    {
        if (! in_array($action, ['build', 'dev'], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported asset action "%s".', $action));
        }
    }
}
