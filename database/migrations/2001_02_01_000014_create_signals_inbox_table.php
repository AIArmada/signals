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
        $tableName = (string) config('signals.database.tables.inbox', 'signal_inbox');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->uuid('consent_id')->nullable()->index();
            $table->string('consent_basis', 16)->default('consent');
            $table->string('consent_revision', 64)->nullable();
            $table->string('ingestion_source', 16);
            $table->string('idempotency_key');
            $table->jsonb('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('processed_at')->nullable();
            $table->uuid('event_id')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
            $table->unique(['tracked_property_id', 'ingestion_source', 'idempotency_key'], 'signal_inbox_idem_unique');
        });

        $grammar = DB::connection()->getQueryGrammar();
        $quotedTable = $grammar->wrapTable($tableName);
        DB::statement('ALTER TABLE ' . $quotedTable . ' ADD CONSTRAINT ' . $grammar->wrap('signal_inbox_consent_basis_check') . " CHECK ((consent_basis = 'consent' AND consent_id IS NOT NULL) OR (consent_basis IN ('anonymous', 'exempt') AND consent_id IS NULL))");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_ready_idx') . ' ON ' . $quotedTable . " (tracked_property_id, available_at, id) WHERE status = 'pending'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_global_ready_idx') . ' ON ' . $quotedTable . " (available_at, id) WHERE status = 'pending'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_owner_ready_idx') . ' ON ' . $quotedTable . " (owner_type, owner_id, available_at, id) WHERE status = 'pending'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_processed_discarded_idx') . ' ON ' . $quotedTable . " (tracked_property_id, processed_at, id) WHERE status IN ('processed', 'discarded')");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_quarantined_idx') . ' ON ' . $quotedTable . " (tracked_property_id, processed_at, id) WHERE status = 'quarantined'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_owner_processed_idx') . ' ON ' . $quotedTable . " (owner_type, owner_id, processed_at) WHERE status IN ('processed', 'discarded')");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_owner_quarantined_idx') . ' ON ' . $quotedTable . " (owner_type, owner_id, processed_at) WHERE status = 'quarantined'");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_inbox_pending_occurred_idx') . ' ON ' . $quotedTable . " (tracked_property_id, occurred_at) WHERE status = 'pending'");
    }
};
