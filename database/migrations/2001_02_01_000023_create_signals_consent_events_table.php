<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = (string) config('signals.database.tables.consent_events', 'signal_consent_events');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->foreignUuid('consent_id');
            $table->nullableUuidMorphs('owner');
            $table->string('subject_hash', 64);
            $table->string('event_type', 20);
            $table->string('previous_status', 20)->nullable();
            $table->string('status', 20);
            $table->jsonb('previous_purposes')->nullable();
            $table->jsonb('purposes');
            $table->string('policy_version', 64)->nullable();
            $table->string('decision_method', 32)->nullable();
            $table->string('locale', 16)->nullable();
            $table->string('jurisdiction', 32)->nullable();
            $table->string('legal_basis', 32)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at');

            $table->index(['tracked_property_id', 'consent_id', 'occurred_at']);
            $table->index(['tracked_property_id', 'subject_hash', 'occurred_at']);
            $table->index(['occurred_at']);
        });
    }
};
