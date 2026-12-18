<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Dto\StoreReservationDto;
use Illuminate\Foundation\Http\FormRequest;

final class StoreReservationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return [
            'quantity' => $this->jsonQuantity(),
            'idempotency_key' => trim($this->headers->get('Idempotency-Key') ?? '', " \t"),
        ];
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'regex:/\A[1-9][0-9]*\z/'],
            'idempotency_key' => ['required', 'regex:/\A[\x20-\x7e]{1,255}\z/'],
        ];
    }

    public function toDto(int $resourceId): StoreReservationDto
    {
        $input = $this->safe();
        $quantity = $input['quantity'];
        assert(is_int($quantity) || is_string($quantity));

        return new StoreReservationDto($resourceId, (string) $input->string('idempotency_key'), $quantity);
    }

    private function jsonQuantity(): int|string|null
    {
        $quantity = $this->isJson() ? $this->json('quantity') : null;
        if (! is_float($quantity)) {
            return is_int($quantity) ? $quantity : null;
        }

        // Only overflowing integer tokens change from float to string on a second decode.
        $body = json_decode($this->getContent(), true, flags: JSON_BIGINT_AS_STRING);
        $digits = is_array($body) ? ($body['quantity'] ?? null) : null;

        return is_string($digits) ? $digits : null;
    }
}
