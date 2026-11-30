<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Wholesale;

use Switchyard\Demo\Model\StockInput;
use Switchyard\Demo\Model\StockView;
use Switchyard\Demo\Store;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tollbooth\Core\Attribute\Body;
use Tollbooth\Core\Attribute\Endpoint;

/**
 * The portal's side of the wholesale stock sync. Fluxx's wholesale_stock_sync workflow calls it; one call
 * in 25 is refused as if the portal were busy, so the sync shows refusals and deviations.
 */
#[Endpoint('PUT', '/stock/{sku}')]
final readonly class UpdateStock
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(string $sku, #[Body] StockInput $input): StockView
    {
        if (0 === random_int(0, 24)) {
            throw new ServiceUnavailableHttpException(5, 'The wholesale portal is busy, retry later.');
        }

        return $this->store->saveWholesaleStock($sku, $input->stock);
    }
}
