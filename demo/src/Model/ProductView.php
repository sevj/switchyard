<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

final readonly class ProductView
{
    public function __construct(
        public string $sku,
        public string $name,
        public string $category,
        public float $price,
        public int $stock,
    ) {
    }
}
