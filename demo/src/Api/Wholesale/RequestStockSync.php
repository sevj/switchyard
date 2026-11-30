<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Wholesale;

use Fluxx\Workflow\FluxxEngineInterface;
use Switchyard\Demo\Model\StockSyncView;
use Tollbooth\Core\Attribute\Endpoint;

/**
 * The roastery's ERP asks for a wholesale stock sync after a roast, without waiting for the next one.
 * The cross-product flow Tollbooth → Fluxx: Fluxx records this API call as the run's cause, so each
 * links to the other in the back offices.
 */
#[Endpoint('POST', '/stock-syncs', status: 202)]
final readonly class RequestStockSync
{
    public function __construct(private FluxxEngineInterface $fluxx)
    {
    }

    public function __invoke(): StockSyncView
    {
        return new StockSyncView($this->fluxx->run('wholesale_stock_sync', 'api'), 'wholesale_stock_sync', 'queued');
    }
}
