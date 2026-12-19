<?php

declare(strict_types=1);

namespace Acme\Castor;

use Castor\Attribute\AsTask;

#[AsTask(name: 'docker:start', namespace: '', description: 'Starts the stack and unlocks the secrets.')]
function start(): void {}
