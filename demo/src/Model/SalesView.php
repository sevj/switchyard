<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

final readonly class SalesView
{
    public function __construct(
        public int $orders,
        public float $revenue,
        public ?string $topProduct,
    ) {
    }
}
