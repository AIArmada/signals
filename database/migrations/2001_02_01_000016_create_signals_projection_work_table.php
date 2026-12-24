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
        $tableName = (string) config('signals.database.tables.projection_work', 'signal_projection_work');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->timestampTz('occurred_at');
            $table->timestampTz('session_started_at')->nullable();
            $table->string('work_kind', 16)->default('event');
            $table->smallInteger('shard_id')->default(0);
            $table->smallInteger('session_delta')->default(0);
            $table->smallInteger('bounced_delta')->default(0);
            $table->boolean('daily_pending')->default(true);
            $table->boolean('hourly_pending')->default(true);
            $table->boolean('session_daily_pending')->default(false);
            $table->boolean('session_hourly_pending')->default(false);
            $table->timestampsTz();
            $table->index(['tracked_property_id', 'id']);
            $table->index(['tracked_property_id', 'shard_id', 'id'], 'signal_projection_shard_ready_idx');
            $table->index(['tracked_property_id', 'created_at']);
            $table->index(['tracked_property_id', 'occurred_at'], 'signal_projection_work_prop_occurred_idx');
            $table->index(['owner_type', 'owner_id', 'created_at']);
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_projection_owner_ready_idx') . ' ON ' . $table . ' (owner_type, owner_id, id) INCLUDE (tracked_property_id, work_kind, shard_id)');
        DB::statement('CREATE INDEX ' . $grammar->wrap('signal_projection_work_prop_session_idx') . ' ON ' . $table . ' (tracked_property_id, session_started_at) WHERE session_started_at IS NOT NULL');
    }
};
