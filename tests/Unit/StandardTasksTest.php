<?php

declare(strict_types=1);

use Castor\Attribute\AsTask;
use Castor\Descriptor\TaskDescriptor;
use Ogmdev\CastorDevtools\CurrentProject;
use Ogmdev\CastorDevtools\ServiceOption;
use Ogmdev\CastorDevtools\StandardTasks;
use Ogmdev\CastorDevtools\Tasks;

const StandardTaskFile = __DIR__.'/../../tasks/standard.php';
const SymfonyQualityTaskFile = __DIR__.'/../../tasks/symfony-quality.php';
const SymfonyTaskFile = __DIR__.'/../../tasks/symfony.php';
const ComposerTaskFile = __DIR__.'/../../tasks/composer.php';
const WorktreeTaskFile = __DIR__.'/../../tasks/worktree.php';
const ProjectTaskFile = __DIR__.'/../Fixtures/project-tasks.php';

require_once StandardTaskFile;
require_once SymfonyQualityTaskFile;
require_once SymfonyTaskFile;
require_once ComposerTaskFile;
require_once WorktreeTaskFile;
require_once ProjectTaskFile;

/**
 * @return list<TaskDescriptor>
 */
function taskDescriptorsOf(string ...$files): array
{
    $files = array_map(realpath(...), $files);
    $descriptors = [];

    foreach (get_defined_functions()['user'] as $function) {
        $reflection = new ReflectionFunction($function);
        $attribute = $reflection->getAttributes(AsTask::class)[0] ?? null;

        if ($attribute !== null && in_array($reflection->getFileName(), $files, true)) {
            $task = $attribute->newInstance();
            $task->namespace ??= strtolower(str_replace('\\', ':', $reflection->getNamespaceName()));
            $descriptors[] = new TaskDescriptor($task, $reflection);
        }
    }

    return $descriptors;
}

/**
 * @param  list<TaskDescriptor>  $descriptors
 * @return list<array{string, string}>
 */
function configureStandardTasks(array $descriptors, Tasks $tasks, ?Closure $isTaskDeclared = null): array
{
    foreach ([StandardTaskFile, SymfonyQualityTaskFile, SymfonyTaskFile, ComposerTaskFile, WorktreeTaskFile] as $file) {
        $descriptors = (new StandardTasks((string) realpath($file), sampleProject(['tasks' => $tasks]), $isTaskDeclared ?? static fn (string $name): bool => false))->configure($descriptors);
    }

    return array_map(static fn (TaskDescriptor $descriptor): array => [
        ltrim($descriptor->taskAttribute->namespace.':'.$descriptor->taskAttribute->name, ':'),
        $descriptor->taskAttribute->description,
    ], $descriptors);
}

/**
 * @param  list<array{string, string}>  $tasks
 * @return list<string>
 */
function taskNames(array $tasks): array
{
    return array_column($tasks, 0);
}

/**
 * @param  list<array{string, string}>  $tasks
 */
function descriptionOf(string $name, array $tasks): string
{
    return array_column($tasks, 1, 0)[$name];
}

test('every shipped task takes the name Tasks gives it, so the messages name a task that exists', function (): void {
    $names = taskNames(configureStandardTasks(taskDescriptorsOf(StandardTaskFile, SymfonyQualityTaskFile, SymfonyTaskFile, ComposerTaskFile, WorktreeTaskFile), new Tasks(urls: 'env:links')));

    sort($names);

    expect($names)->toBe([
        'composer:run',
        'dev:doctor',
        'dev:help',
        'docker:logs',
        'docker:rebuild-containers',
        'docker:restart',
        'docker:start',
        'docker:status',
        'docker:stop',
        'env:hosts',
        'env:links',
        'env:tls',
        'quality:check',
        'quality:fix',
        'quality:phpstan',
        'quality:rector',
        'symfony:cache-clear',
        'symfony:console',
        'symfony:shell',
        'test:run',
        'worktree:init',
    ]);
});

test('a task the project declares under the same name replaces the shipped one, and stays as the project wrote it', function (): void {
    $tasks = configureStandardTasks(
        taskDescriptorsOf(StandardTaskFile, ProjectTaskFile),
        new Tasks,
        static fn (string $name): bool => $name === 'docker:start',
    );

    expect(array_values(array_filter($tasks, static fn (array $task): bool => $task[0] === 'docker:start')))->toBe([['docker:start', 'Starts the stack and unlocks the secrets.']])
        ->and(taskNames($tasks))->toContain('docker:stop');
});

test('descriptions come from Tasks, fall back to English, and name the project domain', function (): void {
    $tasks = configureStandardTasks(taskDescriptorsOf(StandardTaskFile), new Tasks(descriptions: [
        'start' => 'Démarre tout.',
        'hosts' => Tasks::FrenchDescriptions['hosts'],
    ]));

    expect(descriptionOf('docker:start', $tasks))->toBe('Démarre tout.')
        ->and(descriptionOf('docker:stop', $tasks))->toBe('Stops the containers, or one service with --service=.')
        ->and(descriptionOf('env:hosts', $tasks))->toBe('Déclare les sous-domaines *.acme.localhost dans /etc/hosts.');
});

test('the --service option is described in the language of the task descriptions', function (): void {
    CurrentProject::use(sampleProject());
    $english = (new ServiceOption)->description;
    CurrentProject::use(sampleProject(['tasks' => new Tasks(descriptions: Tasks::FrenchDescriptions)]));

    expect($english)->toBe('The service to act on, all of them when omitted.')
        ->and((new ServiceOption)->description)->toBe(Tasks::FrenchDescriptions[Tasks::ServiceOption])
        ->and(fn (): Tasks => new Tasks(descriptions: ['--servcie' => 'Le service.']))->toThrow(InvalidArgumentException::class);
});

test('a disabled task is left out, and a misspelt one is refused instead of staying on', function (): void {
    $names = taskNames(configureStandardTasks(taskDescriptorsOf(StandardTaskFile), new Tasks(disabled: ['hosts'])));

    expect($names)->not->toContain('env:hosts')
        ->and($names)->toContain('env:urls')
        ->and(fn (): Tasks => new Tasks(disabled: ['host']))->toThrow(InvalidArgumentException::class, 'Unknown task "host" in the "disabled" argument');
});

test('the task Tasks names as default is the one castor runs without a task name, and a default no standard task runs is refused', function (): void {
    $defaults = array_map(
        static fn (TaskDescriptor $descriptor): string => $descriptor->taskAttribute->name,
        array_filter(
            (new StandardTasks((string) realpath(StandardTaskFile), sampleProject(['tasks' => new Tasks(default: 'help')]), static fn (string $name): bool => false))->configure(taskDescriptorsOf(StandardTaskFile)),
            static fn (TaskDescriptor $descriptor): bool => $descriptor->taskAttribute->default,
        ),
    );

    expect(array_values($defaults))->toBe(['dev:help'])
        ->and(fn (): Tasks => new Tasks(default: 'halp'))->toThrow(InvalidArgumentException::class, 'Unknown task "halp" in the "default" argument')
        ->and(fn (): Tasks => new Tasks(default: 'assetsDev'))->toThrow(InvalidArgumentException::class, 'names "assetsDev", which no standard task runs')
        ->and(fn (): Tasks => new Tasks(disabled: ['help'], default: 'help'))->toThrow(InvalidArgumentException::class, 'names "help", which no standard task runs')
        ->and(fn (): array => configureStandardTasks(taskDescriptorsOf(StandardTaskFile), new Tasks(default: 'help'), static fn (string $name): bool => $name === 'dev:help'))->toThrow(LogicException::class, 'The project declares "dev:help"');
});
