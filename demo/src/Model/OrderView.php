<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

final readonly class OrderView
{
    public function __construct(
        public string $id,
        public string $productId,
        public int $quantity,
        public float $total,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
