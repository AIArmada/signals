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
        $tableName = (string) config('signals.database.tables.report_exports', 'signal_report_exports');
        Schema::create($tableName, function (Blueprint $table): void {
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
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->string('storage_path')->nullable();
            $table->timestampTz('invalidated_at')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->string('notification_channel', 16)->nullable();
            $table->string('notification_destination', 64)->nullable();
            $table->string('notification_status', 16)->nullable();
            $table->unsignedSmallInteger('notification_attempts')->default(0);
            $table->timestampTz('notification_available_at')->nullable();
            $table->timestampTz('notification_lease_until')->nullable();
            $table->timestampsTz();
            $table->index(['owner_type', 'owner_id', 'requester_type', 'requester_id', 'status'], 'signal_export_requester_idx');
            $table->index(['owner_type', 'owner_id', 'expires_at', 'id'], 'signal_export_expiry_idx');
            $table->index('tracked_property_id');
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_export_pending_idx') . ' ON ' . $table . " (owner_type, owner_id, available_at, id) WHERE status = 'pending'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_export_processing_idx') . ' ON ' . $table . " (owner_type, owner_id, lease_until, id) WHERE status = 'processing'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_export_notice_pending_idx') . ' ON ' . $table . " (owner_type, owner_id, notification_available_at, id) WHERE status = 'ready' AND notification_status = 'pending'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_export_notice_processing_idx') . ' ON ' . $table . " (owner_type, owner_id, notification_lease_until, id) WHERE status = 'ready' AND notification_status = 'processing'");
    }
};
