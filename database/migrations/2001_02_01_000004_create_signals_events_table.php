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
        $tableName = (string) config('signals.database.tables.events', 'signal_events');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->uuid('consent_id')->nullable()->index();
            $table->foreignUuid('signal_session_id')->nullable();
            $table->foreignUuid('signal_identity_id')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('occurred_at');
            $table->string('event_name');
            $table->string('event_category')->default('custom');
            $table->string('ingestion_source', 16)->default('browser');
            $table->string('idempotency_key')->nullable();
            $table->string('source_event_id')->nullable();
            $table->string('path')->nullable();
            $table->text('url')->nullable();
            $table->text('referrer')->nullable();
            $table->string('source')->nullable();
            $table->string('medium')->nullable();
            $table->string('campaign')->nullable();
            $table->string('content')->nullable();
            $table->string('term')->nullable();
            $table->unsignedBigInteger('revenue_minor')->default(0);
            $table->unsignedBigInteger('refunded_minor')->default(0);
            $table->unsignedInteger('active_duration_milliseconds')->default(0);
            $table->string('currency', 3)->default(config('signals.defaults.currency', 'MYR'));
            $table->jsonb('properties')->nullable();
            $table->jsonb('property_types')->nullable();
            $table->jsonb('marketing_property_keys')->nullable();
            $table->timestampsTz();

            $table->index(['tracked_property_id', 'occurred_at', 'id']);
            $table->index(['tracked_property_id', 'created_at', 'id']);
            $table->index(['event_category', 'occurred_at']);
            $table->index(['event_name', 'occurred_at']);
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        $suffix = mb_substr(hash('sha256', $tableName), 0, 12);
        DB::statement('CREATE UNIQUE INDEX ' . $grammar->wrap('signal_events_idem_unique') . ' ON ' . $table . ' (idempotency_key, tracked_property_id, ingestion_source) INCLUDE (id, consent_id)');
        DB::statement('CREATE INDEX ' . $grammar->wrap($tableName . '_signal_session_id_id_index') . ' ON ' . $table . ' (signal_session_id, id) WHERE signal_session_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_events_session_touch_idx') . ' ON ' . $table . ' (tracked_property_id, signal_session_id, occurred_at, id) WHERE signal_session_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap($tableName . '_signal_identity_id_occurred_at_id_index') . ' ON ' . $table . ' (signal_identity_id, occurred_at, id) WHERE signal_identity_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap($tableName . '_tracked_property_id_source_event_id_index') . ' ON ' . $table . ' (tracked_property_id, source_event_id) WHERE source_event_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap($tableName . '_source_campaign_index') . ' ON ' . $table . ' (source, campaign) WHERE source IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signals_event_received_brin_' . $suffix) . ' ON ' . $table . ' USING BRIN (created_at)');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signals_event_properties_gin_' . $suffix) . ' ON ' . $table . ' USING GIN (properties jsonb_path_ops) WHERE properties IS NOT NULL');
    }
};
