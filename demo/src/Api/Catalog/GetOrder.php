<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Catalog;

use Switchyard\Demo\Model\OrderView;
use Switchyard\Demo\Store;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tollbooth\Core\Attribute\Endpoint;

#[Endpoint('GET', '/orders/{id}')]
final readonly class GetOrder
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(string $id): OrderView
    {
        return $this->store->findOrder($id) ?? throw new NotFoundHttpException(\sprintf('Order "%s" does not exist.', $id));
    }
}
