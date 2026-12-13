<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.segments', 'signal_segments'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('owner_scope', 64)->default('global');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('match_type')->default('all');
            $table->jsonb('conditions')->nullable();
            $table->string('membership_type')->default('event');
            $table->unsignedSmallInteger('lookback_days')->default(30);
            $table->unsignedInteger('minimum_events')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['owner_scope', 'slug']);
            $table->index(['match_type', 'is_active']);
        });
    }
};
