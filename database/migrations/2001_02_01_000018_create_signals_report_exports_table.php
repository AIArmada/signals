<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.report_exports', 'signal_report_exports'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('owner_scope', 64)->default('global');
            $table->string('requester_type');
            $table->string('requester_id');
            $table->uuid('tracked_property_id');
            $table->jsonb('query_specification');
            $table->string('format', 8);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('expires_at');
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedInteger('content_bytes')->nullable();
            $table->text('output')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->string('notification_channel', 16)->nullable();
            $table->string('notification_destination', 64)->nullable();
            $table->string('notification_status', 16)->nullable();
            $table->unsignedSmallInteger('notification_attempts')->default(0);
            $table->timestampTz('notification_available_at')->nullable();
            $table->timestampTz('notification_lease_until')->nullable();
            $table->timestampsTz();
            $table->index(['owner_scope', 'requester_type', 'requester_id', 'status'], 'signal_export_requester_idx');
            $table->index(['owner_scope', 'status', 'available_at', 'id'], 'signal_export_ready_idx');
            $table->index(['owner_scope', 'expires_at', 'id'], 'signal_export_expiry_idx');
            $table->index(['owner_scope', 'notification_status', 'notification_available_at'], 'signal_export_notice_idx');
        });
    }
};
