<?php

declare(strict_types=1);

namespace App\Dto;

use JsonSerializable;

final readonly class StoreReservationDto implements JsonSerializable
{
    /** @param  int|string  $quantity  Decimal digits are preserved for integers exceeding PHP_INT_MAX. */
    public function __construct(
        public int $resourceId,
        public string $idempotencyKey,
        public int|string $quantity,
    ) {}

    /** @return array<string, int|string> */
    public function jsonSerialize(): array
    {
        return [
            'resource_id' => $this->resourceId,
            'idempotency_key' => $this->idempotencyKey,
            'quantity' => $this->quantity,
        ];
    }
}
