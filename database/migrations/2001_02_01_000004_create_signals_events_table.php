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
            $table->string('consent_basis', 16)->default('consent');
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
            $table->index(['event_category', 'occurred_at']);
            $table->index(['event_name', 'occurred_at']);
            $table->index(['owner_type', 'owner_id', 'occurred_at', 'id']);
            $table->index(['tracked_property_id', 'event_name', 'occurred_at']);
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        $suffix = mb_substr(hash('sha256', $tableName), 0, 12);
        DB::statement('ALTER TABLE ' . $table . ' ADD CONSTRAINT ' . $grammar->wrap('signal_events_consent_basis_check') . " CHECK ((consent_basis = 'consent' AND consent_id IS NOT NULL) OR (consent_basis IN ('anonymous', 'exempt', 'anonymized') AND consent_id IS NULL))");
        DB::statement('CREATE UNIQUE INDEX ' . $grammar->wrap('signal_events_idem_unique') . ' ON ' . $table . ' (idempotency_key, tracked_property_id, ingestion_source) INCLUDE (id, consent_id, owner_type, owner_id)');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_events_non_anonymized_idx') . ' ON ' . $table . " (tracked_property_id, occurred_at, id) WHERE consent_basis != 'anonymized'");
        DB::statement('CREATE INDEX ' . $grammar->wrap($tableName . '_signal_session_id_id_index') . ' ON ' . $table . ' (signal_session_id, id) WHERE signal_session_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_events_session_touch_idx') . ' ON ' . $table . ' (tracked_property_id, signal_session_id, occurred_at, id) WHERE signal_session_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_events_visual_map_idx') . ' ON ' . $table . " (tracked_property_id, path, (properties->>'page_version'), (properties->>'viewport_bucket'), event_name, occurred_at, id) WHERE event_name IN ('custom.engagement.heatmap.point', 'custom.engagement.heatmap.reach') AND properties IS NOT NULL");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_events_first_path_visit_idx') . ' ON ' . $table . ' (tracked_property_id, event_name, path, occurred_at, id) WHERE path IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap($tableName . '_signal_identity_id_occurred_at_id_index') . ' ON ' . $table . ' (signal_identity_id, occurred_at, id) WHERE signal_identity_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signals_event_properties_gin_' . $suffix) . ' ON ' . $table . ' USING GIN (properties jsonb_path_ops) WHERE properties IS NOT NULL');
    }
};
