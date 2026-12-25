<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('signals.database.tables.page_snapshots', 'signal_page_snapshots');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->string('path', 255);
            $table->string('page_version', 64);
            $table->string('viewport_bucket', 16);
            $table->integer('viewport_width');
            $table->integer('viewport_height');
            $table->integer('document_width')->nullable();
            $table->integer('document_height')->nullable();
            $table->integer('image_width')->nullable();
            $table->integer('image_height')->nullable();
            $table->jsonb('element_bounds')->nullable();
            $table->string('status', 24)->default('pending');
            $table->string('disk', 64)->nullable();
            $table->text('storage_path')->nullable();
            $table->char('checksum', 64)->nullable();
            $table->bigInteger('size_bytes')->nullable();
            $table->integer('attempts')->default(0);
            $table->uuid('claim_token')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('captured_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->unique(
                ['tracked_property_id', 'path', 'page_version', 'viewport_bucket'],
                'signal_page_snapshot_identity_unique',
            );
            $table->index(['owner_type', 'owner_id', 'tracked_property_id', 'status'], 'signal_page_snapshots_owner_property_status_idx');
            $table->index(['status', 'expires_at', 'id'], 'signal_page_snapshots_expires_idx');
            $table->index(['status', 'started_at', 'id'], 'signal_page_snapshots_started_idx');
        });
    }
};
