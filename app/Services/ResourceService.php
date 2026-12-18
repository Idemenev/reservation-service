<?php

declare(strict_types=1);

namespace App\Services;

use App\Dto\ResourceDto;
use App\Models\Resource;
use Carbon\CarbonImmutable;

final class ResourceService
{
    public function withAvailability(int $id, ?CarbonImmutable $at = null): ResourceDto
    {
        // A read uses its statement time. A write passes the instant sampled after locking.
        $resource = Resource::query()->selectRaw(<<<'SQL'
            id, capacity, capacity - (
                SELECT COALESCE(SUM(quantity), 0)
                FROM reservations
                WHERE resource_id = resources.id
                  AND (status = 'confirmed'
                       OR (status = 'pending' AND expires_at > COALESCE(?::timestamptz, statement_timestamp())))
            ) AS available
            SQL, [$at?->toISOString()])->findOrFail($id);

        return new ResourceDto($resource->id, $resource->capacity, $resource->available);
    }
}
