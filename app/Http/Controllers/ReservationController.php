<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreReservationRequest;
use App\Services\ReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final readonly class ReservationController
{
    public function __construct(private ReservationService $reservations) {}

    public function store(StoreReservationRequest $request, int $id): JsonResponse
    {
        $reservation = $this->reservations->create($request->toDto($id));

        return response()->json($reservation, $reservation->created ? 201 : 200);
    }

    public function confirm(int $id): JsonResponse
    {
        return response()->json($this->reservations->confirm($id));
    }

    public function destroy(int $id): Response
    {
        $this->reservations->cancel($id);

        return response()->noContent();
    }
}
