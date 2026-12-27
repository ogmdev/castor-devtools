<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Castor\Descriptor\TaskDescriptor;
use Closure;
use LogicException;

use function Castor\app;

final readonly class StandardTasks
{
    public const string DomainPlaceholder = '{domain}';

    /**
     * @param  Closure(string): bool  $isTaskDeclared
     */
    public function __construct(
        private string $taskFile,
        private Project $project,
        private Closure $isTaskDeclared,
    ) {}

    public static function declaredIn(string $taskFile): self
    {
        return new self($taskFile, CurrentProject::get(), static fn (string $name): bool => app()->has($name));
    }

    /**
     * @param  list<TaskDescriptor>  $descriptors
     * @return list<TaskDescriptor>
     */
    public function configure(array $descriptors): array
    {
        return array_values(array_filter($descriptors, $this->keeps(...)));
    }

    private function keeps(TaskDescriptor $descriptor): bool
    {
        if ($descriptor->function->getFileName() !== $this->taskFile) {
            return true;
        }

        $key = TaskKey::tryFrom($descriptor->function->getShortName()) ?? throw new LogicException(sprintf('The standard task %s() has no name in Tasks.', $descriptor->function->getName()));
        $name = $this->project->tasks->name($key);

        if ($this->project->tasks->isDisabled($key)) {
            return false;
        }

        if (($this->isTaskDeclared)($name)) {
            if ($this->project->tasks->isDefault($key)) {
                throw new LogicException(sprintf('The project declares "%s", so the "default" argument of Tasks cannot mark it: mark the project task with #[AsTask(default: true)] instead.', $name));
            }

            return false;
        }

        $descriptor->taskAttribute->namespace = '';
        $descriptor->taskAttribute->name = $name;
        $descriptor->taskAttribute->default = $this->project->tasks->isDefault($key);
        $descriptor->taskAttribute->description = str_replace(
            self::DomainPlaceholder,
            $this->project->domain,
            $this->project->tasks->descriptions[$key->value] ?? $descriptor->taskAttribute->description,
        );

        return true;
    }
}
