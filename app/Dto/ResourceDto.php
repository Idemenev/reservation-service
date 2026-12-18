<?php

declare(strict_types=1);

namespace App\Dto;

use JsonSerializable;

final readonly class ResourceDto implements JsonSerializable
{
    public function __construct(
        public int $id,
        public int $capacity,
        public int $available,
    ) {}

    /** @return array<string, int> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'capacity' => $this->capacity,
            'available' => $this->available,
        ];
    }
}
