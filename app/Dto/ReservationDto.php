<?php

declare(strict_types=1);

namespace App\Dto;

use App\Models\Reservation;
use Carbon\CarbonImmutable;
use JsonSerializable;

final readonly class ReservationDto implements JsonSerializable
{
    private function __construct(
        public int $id,
        public int $resourceId,
        public int $quantity,
        public string $status,
        public CarbonImmutable $expiresAt,
        public bool $created,
    ) {}

    public static function fromReservation(Reservation $reservation, CarbonImmutable $at): self
    {
        return new self(
            $reservation->id,
            $reservation->resource_id,
            $reservation->quantity,
            $reservation->statusAt($at),
            $reservation->expires_at,
            $reservation->wasRecentlyCreated,
        );
    }

    /** @return array<string, int|string> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'resource_id' => $this->resourceId,
            'quantity' => $this->quantity,
            'status' => $this->status,
            'expires_at' => $this->expiresAt->toIso8601ZuluString('microsecond'),
        ];
    }
}
