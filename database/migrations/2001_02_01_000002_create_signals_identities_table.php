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
        $tableName = (string) config('signals.database.tables.identities', 'signal_identities');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->uuid('consent_id')->nullable()->index();
            $table->string('consent_basis', 16)->default('consent');
            $table->nullableUuidMorphs('owner');
            $table->string('external_id')->nullable();
            $table->string('anonymous_id')->nullable();
            $table->jsonb('anonymous_aliases')->nullable();
            $table->string('email')->nullable();
            $table->jsonb('traits')->nullable();
            $table->timestampTz('first_seen_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->string('auth_user_type')->nullable();
            $table->string('auth_user_id')->nullable();
            $table->timestampsTz();

            $table->index(['tracked_property_id', 'last_seen_at', 'id']);
            $table->index(['tracked_property_id', 'first_seen_at']);
            $table->unique(['tracked_property_id', 'consent_id', 'anonymous_id'], 'signal_identity_consent_anon_unique');
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        DB::statement('ALTER TABLE ' . $table . ' ADD CONSTRAINT ' . $grammar->wrap('signal_identities_consent_basis_check') . " CHECK ((consent_basis = 'consent' AND consent_id IS NOT NULL) OR (consent_basis IN ('anonymous', 'exempt', 'anonymized') AND consent_id IS NULL))");
        DB::statement('CREATE UNIQUE INDEX ' . $grammar->wrap('signal_identity_consent_external_unique') . ' ON ' . $table . ' (tracked_property_id, consent_id, external_id) WHERE external_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX ' . $grammar->wrap('signal_identity_unbound_external_unique') . ' ON ' . $table . ' (tracked_property_id, external_id) WHERE consent_id IS NULL AND external_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX ' . $grammar->wrap('signal_identity_unbound_anon_unique') . ' ON ' . $table . ' (tracked_property_id, anonymous_id) WHERE consent_id IS NULL AND anonymous_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_identity_aliases_gin') . ' ON ' . $table . ' USING GIN (anonymous_aliases jsonb_ops) WHERE anonymous_aliases IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_identity_prop_external_idx') . ' ON ' . $table . ' (tracked_property_id, external_id) WHERE external_id IS NOT NULL');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_identity_auth_user_idx') . ' ON ' . $table . ' (auth_user_type, auth_user_id) WHERE auth_user_id IS NOT NULL');
    }
};
