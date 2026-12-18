<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $resource_id
 * @property int $quantity
 * @property string $idempotency_key
 * @property string $status
 * @property CarbonImmutable $expires_at
 */
#[Fillable(['resource_id', 'quantity', 'idempotency_key', 'status', 'expires_at'])]
#[WithoutTimestamps]
final class Reservation extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime'];
    }

    public static function pending(int $resourceId, string $key, int $quantity, CarbonImmutable $at): self
    {
        return new self([
            'resource_id' => $resourceId,
            'idempotency_key' => $key,
            'quantity' => $quantity,
            'status' => 'pending',
            'expires_at' => $at->addMinutes(15),
        ]);
    }

    public function statusAt(CarbonImmutable $at): string
    {
        return $this->status === 'pending' && $this->expires_at <= $at
            ? 'expired'
            : $this->status;
    }
}
