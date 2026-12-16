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
        $tableName = (string) config('signals.database.tables.report_export_artifacts', 'signal_report_export_artifacts');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->uuid('export_id');
            $table->uuid('claim_token');
            $table->string('storage_path');
            $table->string('status', 24)->default('allocated');
            $table->unsignedBigInteger('content_bytes')->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->uuid('cleanup_token')->nullable();
            $table->unsignedInteger('cleanup_attempts')->default(0);
            $table->timestampTz('cleanup_available_at')->nullable();
            $table->string('last_failure_code', 64)->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->timestampTz('write_started_at')->nullable();
            $table->timestampTz('writer_terminated_at')->nullable();
            $table->timestampsTz();
            $table->unique(['export_id', 'claim_token'], 'sig_export_art_export_claim_uniq');
            $table->unique('storage_path', 'sig_export_art_path_uniq');
            $table->index(['owner_type', 'owner_id', 'status'], 'sig_export_art_owner_status_idx');
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        DB::statement('CREATE INDEX ' . $grammar->wrap('sig_export_art_cleanup_due_idx') . ' ON ' . $table . " (cleanup_available_at, id) WHERE status = 'cleanup_pending'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('sig_export_art_cleanup_lease_idx') . ' ON ' . $table . " (lease_until, id) WHERE status = 'cleanup_processing'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('sig_export_art_gen_lease_idx') . ' ON ' . $table . " (lease_until, id) WHERE status = 'allocated'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('sig_export_art_purged_idx') . ' ON ' . $table . " (purged_at, id) WHERE status = 'deleted'");
    }
};
