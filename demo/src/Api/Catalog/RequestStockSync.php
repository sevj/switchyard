<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Catalog;

use Fluxx\Workflow\FluxxEngineInterface;
use Switchyard\Demo\Model\StockSyncView;
use Tollbooth\Core\Attribute\Endpoint;

/**
 * Starts the catalog_sync workflow on demand. The cross-product flow Tollbooth → Fluxx: Fluxx records
 * this API call as the run's cause, so each links to the other in the back offices.
 */
#[Endpoint('POST', '/stock-syncs', status: 202)]
final readonly class RequestStockSync
{
    public function __construct(private FluxxEngineInterface $fluxx)
    {
    }

    public function __invoke(): StockSyncView
    {
        return new StockSyncView($this->fluxx->run('catalog_sync', 'api'), 'catalog_sync', 'queued');
    }
}
