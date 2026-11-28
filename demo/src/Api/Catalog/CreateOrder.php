<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Catalog;

use Switchyard\Demo\Model\OrderInput;
use Switchyard\Demo\Model\OrderView;
use Switchyard\Demo\Store;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tollbooth\Core\Attribute\Body;
use Tollbooth\Core\Attribute\Endpoint;

#[Endpoint('POST', '/orders', status: 201)]
final readonly class CreateOrder
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(#[Body] OrderInput $input): OrderView
    {
        return $this->store->order($input->productId, $input->quantity)
            ?? throw new ConflictHttpException(\sprintf('Product "%s" does not exist or has fewer than %d in stock.', $input->productId, $input->quantity));
    }
}
