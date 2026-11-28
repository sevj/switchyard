<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Partner;

use Switchyard\Demo\Model\StockView;
use Switchyard\Demo\Store;
use Tollbooth\Core\Attribute\Endpoint;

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
        return $this->store->listPartnerStock();
    }
}
