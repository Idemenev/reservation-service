<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Dto\ResourceDto;
use App\Services\ResourceService;

final readonly class ResourceController
{
    public function __construct(private ResourceService $resources) {}

    public function __invoke(int $id): ResourceDto
    {
        return $this->resources->withAvailability($id);
    }
}
