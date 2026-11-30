<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Shop;

use Switchyard\Demo\Model\ProductView;
use Switchyard\Demo\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tollbooth\Core\Attribute\Endpoint;

#[Endpoint('GET', '/products/{sku}')]
final readonly class GetProduct
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(string $sku): ProductView
    {
        return $this->store->product($sku) ?? throw new NotFoundHttpException(\sprintf('No product with the SKU "%s".', $sku));
    }
}
