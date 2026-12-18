<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::bind('id', static function (string $value): int {
            $id = (int) $value;
            if ($id < 1 || (string) $id !== $value) {
                throw ValidationException::withMessages([
                    'id' => 'The ID must be a positive decimal integer without signs, spaces or leading zeros.',
                ]);
            }

            return $id;
        });
    }
}
