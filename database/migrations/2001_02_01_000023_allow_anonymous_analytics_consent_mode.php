<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        $inboxTable = $grammar->wrapTable((string) config('signals.database.tables.inbox', 'signal_inbox'));
        $identitiesTable = $grammar->wrapTable((string) config('signals.database.tables.identities', 'signal_identities'));
        $consentId = $grammar->wrap('consent_id');
        $consentRevision = $grammar->wrap('consent_revision');
        $trackedPropertyId = $grammar->wrap('tracked_property_id');
        $anonymousId = $grammar->wrap('anonymous_id');
        $index = $grammar->wrap('signal_identity_unbound_anon_unique');

        DB::statement("ALTER TABLE {$inboxTable} ALTER COLUMN {$consentId} DROP NOT NULL");
        DB::statement("ALTER TABLE {$inboxTable} ALTER COLUMN {$consentRevision} DROP NOT NULL");
        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS {$index} ON {$identitiesTable} ({$trackedPropertyId}, {$anonymousId}) WHERE {$consentId} IS NULL AND {$anonymousId} IS NOT NULL");
    }
};
