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
        $tableName = (string) config('signals.database.tables.daily_actors', 'signal_daily_actors');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tracked_property_id');
            $table->nullableUuidMorphs('owner');
            $table->date('date');
            $table->string('actor_kind', 16);
            $table->uuid('actor_id');
            $table->boolean('converted')->default(false);
            $table->timestampsTz();

            $table->unique(['tracked_property_id', 'date', 'actor_kind', 'actor_id'], 'signal_daily_actors_unique');
        });

        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($tableName);
        $suffix = mb_substr(hash('sha256', $tableName), 0, 12);

        DB::statement('CREATE INDEX ' . $grammar->wrap('sig_daily_actors_prop_date_' . $suffix) . ' ON ' . $table . ' (tracked_property_id, date) INCLUDE (actor_kind, actor_id, converted, owner_type, owner_id)');
        DB::statement('CREATE INDEX ' . $grammar->wrap('sig_daily_actors_owner_date_' . $suffix) . ' ON ' . $table . ' (owner_type, owner_id, date) INCLUDE (tracked_property_id, actor_kind, actor_id, converted)');
    }
};
