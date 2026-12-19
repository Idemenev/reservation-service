<?php

declare(strict_types=1);

namespace App\Services;

use App\Dto\ReservationDto;
use App\Dto\StoreReservationDto;
use App\Exceptions\ReservationConflict;
use App\Models\Reservation;
use App\Models\Resource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final readonly class ReservationService
{
    public function __construct(private ResourceService $resources) {}

    public function create(StoreReservationDto $input): ReservationDto
    {
        return DB::transaction(function () use ($input): ReservationDto {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $at = $this->lockResourceAndGetDecisionTime($input->resourceId);

            $existing = Reservation::query()
                ->where('resource_id', $input->resourceId)
                ->where('idempotency_key', $input->idempotencyKey)
                ->first();

            if ($existing !== null) {
                if ($existing->quantity !== $input->quantity) {
                    throw new ReservationConflict('This key was used with a different quantity.');
                }

                return ReservationDto::fromReservation($existing, $at);
            }

            // Validated strings represent integers larger than any resource capacity.
            if (! is_int($input->quantity) || $input->quantity > $this->resources->withAvailability($input->resourceId, $at)->available) {
                throw new ReservationConflict('Insufficient capacity.');
            }

            $reservation = Reservation::pending($input->resourceId, $input->idempotencyKey, $input->quantity, $at);
            $reservation->save();

            return ReservationDto::fromReservation($reservation, $at);
        });
    }

    public function confirm(int $id): ReservationDto
    {
        return $this->transition($id, 'confirmed');
    }

    public function cancel(int $id): void
    {
        $this->transition($id, 'cancelled');
    }

    /** @param  'confirmed'|'cancelled'  $target */
    private function transition(int $id, string $target): ReservationDto
    {
        return DB::transaction(function () use ($id, $target): ReservationDto {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $resourceId = Reservation::query()->findOrFail($id, ['resource_id'])->resource_id;
            $at = $this->lockResourceAndGetDecisionTime($resourceId);
            $reservation = Reservation::query()->findOrFail($id);

            if ($reservation->status !== $target) {
                if ($reservation->statusAt($at) !== 'pending') {
                    throw new ReservationConflict('Reservation is no longer active.');
                }

                $reservation->status = $target;
                $reservation->save();
            }

            return ReservationDto::fromReservation($reservation, $at);
        });
    }

    private function lockResourceAndGetDecisionTime(int $id): CarbonImmutable
    {
        Resource::query()->lockForUpdate()->findOrFail($id);

        // A transaction may have waited past the deadline. now() would be stale.
        $time = DB::scalar('SELECT clock_timestamp()');
        assert(is_string($time));

        return CarbonImmutable::parse($time);
    }
}
