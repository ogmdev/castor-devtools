<?php

declare(strict_types=1);

namespace Ogmdev\CastorDevtools;

use Attribute;
use Castor\Attribute\AsOption;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class ServiceOption extends AsOption
{
    public function __construct()
    {
        parent::__construct(
            description: CurrentProject::get()->tasks->serviceOptionDescription(),
            autocomplete: DockerCompose::completeServiceNames(...),
        );
    }
}
