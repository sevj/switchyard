<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Catalog;

use Switchyard\Demo\Model\SalesView;
use Switchyard\Demo\Store;
use Tollbooth\Core\Attribute\Endpoint;
use Tollbooth\Core\Attribute\RateLimit;

/**
 * A slow report with its own limit, to give the dashboard a p95 worth looking at.
 */
#[Endpoint('GET', '/reports/sales')]
#[RateLimit('20/minute')]
final readonly class SalesReport
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(): SalesView
    {
        usleep(random_int(200, 700) * 1000);
        $sales = $this->store->sales();

        return new SalesView($sales['orders'], $sales['revenue'], $sales['top_product']);
    }
}
