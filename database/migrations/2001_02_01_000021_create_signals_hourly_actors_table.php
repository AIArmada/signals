<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.hourly_actors', 'signal_hourly_actors'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('hour_start');
            $table->string('actor_kind', 16);
            $table->uuid('actor_id');
            $table->boolean('converted')->default(false);
            $table->timestampsTz();

            $table->unique(['tracked_property_id', 'hour_start', 'actor_kind', 'actor_id'], 'signal_hourly_actors_unique');
        });
    }
};
