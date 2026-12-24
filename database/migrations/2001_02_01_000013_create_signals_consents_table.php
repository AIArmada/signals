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
        $tableName = (string) config('signals.database.tables.consents', 'signal_consents');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->string('subject_hash', 64);
            $table->string('token_hash', 64)->nullable()->unique();
            $table->string('status', 20);
            $table->jsonb('purposes');
            $table->string('policy_version', 64)->nullable();
            $table->string('decision_method', 32)->nullable();
            $table->string('locale', 16)->nullable();
            $table->string('jurisdiction', 32)->nullable();
            $table->string('legal_basis', 32)->default('consent');
            $table->timestampTz('decided_at');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->timestampTz('erased_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tracked_property_id', 'subject_hash']);
            $table->index(['status', 'expires_at']);
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_consents_prop_expiry_idx') . ' ON ' . $table . ' (tracked_property_id, expires_at, id) WHERE expires_at IS NOT NULL');
    }
};
