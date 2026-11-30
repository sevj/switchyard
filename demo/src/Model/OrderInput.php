<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

use Symfony\Component\Validator\Constraints as Assert;

final class OrderInput
{
    #[Assert\NotBlank]
    #[Assert\Regex('/^ER-[A-Z]{4}-(250|1K|01)$/', message: 'Not an Ember Roastery SKU (ER-GUJI-250, for example).')]
    public string $sku = '';

    #[Assert\Positive]
    #[Assert\LessThanOrEqual(20)]
    public int $quantity = 0;
}
