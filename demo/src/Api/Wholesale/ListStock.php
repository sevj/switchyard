<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Wholesale;

use Switchyard\Demo\Model\StockView;
use Switchyard\Demo\Store;
use Tollbooth\Core\Attribute\Endpoint;

/**
 * What the cafés can order from the roastery right now, as the last wholesale sync published it.
 */
#[Endpoint('GET', '/stock')]
final readonly class ListStock
{
    public function __construct(private Store $store)
    {
    }

    /**
     * @return list<StockView>
     */
    public function __invoke(): array
    {
        return $this->store->listWholesaleStock();
    }
}
