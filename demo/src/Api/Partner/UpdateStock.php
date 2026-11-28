<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Partner;

use Switchyard\Demo\Model\StockInput;
use Switchyard\Demo\Model\StockView;
use Switchyard\Demo\Store;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tollbooth\Core\Attribute\Body;
use Tollbooth\Core\Attribute\Endpoint;

/**
 * The partner's side of the stock sync. Fluxx's catalog_sync workflow calls it; one call in 25 is
 * refused as if the partner were overloaded, so the sync shows retries and deviations.
 */
#[Endpoint('PUT', '/stock/{productId}')]
final readonly class UpdateStock
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(string $productId, #[Body] StockInput $input): StockView
    {
        if (0 === random_int(0, 24)) {
            throw new ServiceUnavailableHttpException(5, 'The partner warehouse is overloaded, retry later.');
        }

        return $this->store->savePartnerStock($productId, $input->stock);
    }
}
