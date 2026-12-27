<?php

declare(strict_types=1);

defined('CASTOR_USE_CHDIR') || define('CASTOR_USE_CHDIR', true);

use Castor\Attribute\AsTask;
use Ogmdev\CastorDevtools\BaseImagePlatformGuard;
use Ogmdev\CastorDevtools\Checkout;
use Ogmdev\CastorDevtools\CurrentCheckout;
use Ogmdev\CastorDevtools\CurrentProject;
use Ogmdev\CastorDevtools\Project;
use Ogmdev\CastorDevtools\Tasks;

use function Castor\import;
use function Castor\io;

CurrentCheckout::use(Checkout::main(__DIR__));
CurrentProject::use(Project::symfony(
    name: 'acme',
    domain: 'acme.localhost',
    subdomains: ['app'],
    tasks: new Tasks(shell: 'docker:shell', disabled: ['hosts']),
    baseImagePlatformGuard: BaseImagePlatformGuard::Off,
    frankenPhpWorkerMode: true,
    consumerServices: ['worker'],
));

import('composer://ogmdev/castor-devtools', file: 'tasks/standard.php');
import('composer://ogmdev/castor-devtools', file: 'tasks/symfony-quality.php');
import('composer://ogmdev/castor-devtools', file: 'tasks/symfony.php');
import('composer://ogmdev/castor-devtools', file: 'tasks/composer.php');
import('composer://ogmdev/castor-devtools', file: 'tasks/worktree.php');

#[AsTask(name: 'docker:status', description: 'Shows the status the project computes itself.')]
function project_docker_status(): void
{
    io()->writeln('status computed by the project');
}
