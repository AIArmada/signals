<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\EntryPoints\Console;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use AIArmada\Signals\Support\SignalCondition;
use Illuminate\Console\Command;

final class DiscoverSignalCatalogCommand extends Command
{
    protected $signature = 'signals:catalog {--typescript : Emit client event types}';

    protected $description = 'Discover declared event schemas and supported analytics operations as JSON';

    public function handle(EventCatalog $catalog): int
    {
        if ($this->option('typescript')) {
            $this->output->write($catalog->clientTypes());

            return self::SUCCESS;
        }

        $this->line(json_encode([
            'unknown_event_policy' => config('signals.ingestion.unknown_event_policy', 'allow'),
            'events' => $catalog->definitions(),
            'analytics' => [
                'metrics' => AnalyticsQuery::METRICS,
                'dimensions' => AnalyticsQuery::supportedDimensions(),
                'numeric_fields' => AnalyticsQuery::NUMERIC_FIELDS,
                'filter_fields' => SignalCondition::SUPPORTED_DIRECT_FIELDS,
                'filter_operators' => SignalCondition::SUPPORTED_OPERATORS,
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
