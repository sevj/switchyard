<?php

declare(strict_types=1);

namespace Switchyard\Demo\Api\Shop;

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
        return $this->store->order($input->sku, $input->quantity)
            ?? throw new ConflictHttpException(\sprintf('"%s" is not sold, or fewer than %d are left in stock.', $input->sku, $input->quantity));
    }
}
