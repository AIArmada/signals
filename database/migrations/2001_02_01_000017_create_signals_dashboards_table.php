<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('signals.database.tables.dashboards', 'signal_dashboards'), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableUuidMorphs('owner');
            $table->string('owner_scope', 64)->default('global');
            $table->string('name', 100);
            $table->jsonb('widgets');
            $table->timestampsTz();
            $table->index(['owner_type', 'owner_id', 'name']);
        });
    }
};
