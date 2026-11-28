<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

/**
 * A stock synchronisation an API consumer asked for: the Fluxx run that does it.
 */
final readonly class StockSyncView
{
    public function __construct(
        public string $runId,
        public string $workflow,
        public string $status,
    ) {
    }
}
