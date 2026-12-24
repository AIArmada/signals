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
        $tableName = (string) config('signals.database.tables.sessions', 'signal_sessions');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->uuid('consent_id')->nullable()->index();
            $table->string('consent_basis', 16)->default('consent');
            $table->foreignUuid('signal_identity_id')->nullable();
            $table->string('session_identifier')->nullable();
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('started_at');
            $table->timestampTz('ended_at')->nullable();
            $table->unsignedBigInteger('duration_milliseconds')->default(0);
            $table->unsignedBigInteger('active_duration_milliseconds')->default(0);
            $table->string('entry_path')->nullable();
            $table->string('exit_path')->nullable();
            $table->string('country_code', 2)->nullable();
            $table->string('country_source', 50)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 11, 7)->nullable();
            $table->unsignedInteger('accuracy_meters')->nullable();
            $table->string('geolocation_source', 50)->nullable();
            $table->timestampTz('geolocation_captured_at')->nullable();
            $table->string('resolved_country_code', 10)->nullable();
            $table->string('resolved_country_name', 100)->nullable();
            $table->string('resolved_state', 100)->nullable();
            $table->string('resolved_city', 100)->nullable();
            $table->string('resolved_postcode', 20)->nullable();
            $table->text('resolved_formatted_address')->nullable();
            $table->string('reverse_geocode_provider', 50)->nullable();
            $table->timestampTz('reverse_geocoded_at')->nullable();
            $table->string('device_type')->nullable();
            $table->string('device_brand', 100)->nullable();
            $table->string('device_model', 100)->nullable();
            $table->string('browser')->nullable();
            $table->string('browser_version', 50)->nullable();
            $table->string('os')->nullable();
            $table->string('os_version', 50)->nullable();
            $table->text('referrer')->nullable();
            $table->string('utm_source')->nullable();
            $table->string('utm_medium')->nullable();
            $table->string('utm_campaign')->nullable();
            $table->string('utm_content')->nullable();
            $table->string('utm_term')->nullable();
            $table->timestampTz('bounced_at')->nullable();
            $table->timestampTz('identified_as_bot_at')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->timestampsTz();

            $table->index(['tracked_property_id', 'started_at', 'id']);
            $table->index(['signal_identity_id', 'started_at']);
            $table->index(['utm_source', 'utm_campaign']);
            $table->unique(['tracked_property_id', 'session_identifier']);
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        DB::statement('ALTER TABLE ' . $table . ' ADD CONSTRAINT ' . $grammar->wrap('signal_sessions_consent_basis_check') . " CHECK ((consent_basis = 'consent' AND consent_id IS NOT NULL) OR (consent_basis IN ('anonymous', 'exempt', 'anonymized') AND consent_id IS NULL))");
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_sessions_geo_idx') . ' ON ' . $table . ' (tracked_property_id, geolocation_captured_at, id) WHERE geolocation_captured_at IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_sessions_ip_prune_idx') . ' ON ' . $table . ' (tracked_property_id, started_at, id) WHERE ip_address IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_sessions_exempt_geo_idx') . ' ON ' . $table . " (tracked_property_id, geolocation_captured_at, id) WHERE consent_basis = 'exempt' AND geolocation_captured_at IS NOT NULL");
    }
};
