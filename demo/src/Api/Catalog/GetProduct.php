<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Catalog;

use Switchyard\Demo\Model\ProductView;
use Switchyard\Demo\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tollbooth\Core\Attribute\Endpoint;

#[Endpoint('GET', '/products/{id}')]
final readonly class GetProduct
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(string $id): ProductView
    {
        return $this->store->product($id) ?? throw new NotFoundHttpException(\sprintf('Product "%s" does not exist.', $id));
    }
}
