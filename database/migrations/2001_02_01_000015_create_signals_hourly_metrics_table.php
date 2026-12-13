<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.hourly_metrics', 'signal_hourly_metrics'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('hour_start');
            $table->unsignedInteger('unique_identities')->default(0);
            $table->unsignedInteger('unique_visitors')->default(0);
            $table->unsignedInteger('unlinked_visitors')->default(0);
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('bounced_sessions')->default(0);
            $table->unsignedInteger('page_views')->default(0);
            $table->unsignedInteger('screen_views')->default(0);
            $table->unsignedInteger('events')->default(0);
            $table->unsignedInteger('conversions')->default(0);
            $table->unsignedInteger('converted_visitors')->default(0);
            $table->unsignedInteger('unlinked_converted_visitors')->default(0);
            $table->unsignedBigInteger('active_duration_milliseconds')->default(0);
            $table->unsignedBigInteger('revenue_minor')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->string('currency', 3)->default(config('signals.defaults.currency', 'MYR'));
            $table->timestampsTz();

            $table->unique(['tracked_property_id', 'hour_start']);
            $table->index(['hour_start', 'owner_type', 'owner_id']);
        });
    }
};
