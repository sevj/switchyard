<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Catalog;

use Switchyard\Demo\Model\ProductView;
use Switchyard\Demo\Store;
use Tollbooth\Core\Attribute\Endpoint;
use Tollbooth\Core\Attribute\Query;

#[Endpoint('GET', '/products')]
final readonly class ListProducts
{
    public function __construct(private Store $store)
    {
    }

    /**
     * @return list<ProductView>
     */
    public function __invoke(#[Query] ?string $category = null, #[Query] int $page = 1): array
    {
        return $this->store->products($category, 20, (max(1, $page) - 1) * 20);
    }
}
