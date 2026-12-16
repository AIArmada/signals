<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.report_schedules', 'signal_report_schedules'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('owner_scope', 64)->default('global');
            $table->string('requester_type');
            $table->string('requester_id');
            $table->uuid('saved_report_id');
            $table->uuid('tracked_property_id');
            $table->string('cadence', 8);
            $table->string('format', 8);
            $table->string('notification_channel', 16)->nullable();
            $table->string('notification_destination', 64)->nullable();
            $table->timestampTz('next_at');
            $table->timestampTz('available_at');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->uuid('last_export_id')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestampsTz();
            $table->index(['owner_type', 'owner_id', 'is_active', 'available_at', 'id'], 'signal_schedule_ready_idx');
            $table->index(['owner_type', 'owner_id', 'requester_type', 'requester_id'], 'signal_schedule_requester_idx');
            $table->index('tracked_property_id');
        });
    }
};
