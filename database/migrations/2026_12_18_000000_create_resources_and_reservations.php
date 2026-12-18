<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resources', function (Blueprint $table): void {
            $table->id();
            $table->integer('capacity');
        });

        DB::statement('ALTER TABLE resources ADD CONSTRAINT resources_capacity_check CHECK (capacity >= 0)');

        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('resource_id')->constrained();
            $table->integer('quantity');
            $table->string('idempotency_key');
            $table->string('status');
            $table->timestampTz('expires_at', 6);

            $table->unique(['resource_id', 'idempotency_key']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE reservations
                ADD CONSTRAINT reservations_quantity_check CHECK (quantity > 0),
                ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending', 'confirmed', 'cancelled'))
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
        Schema::dropIfExists('resources');
    }
};
