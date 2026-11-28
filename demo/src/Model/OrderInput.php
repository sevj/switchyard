<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

use Symfony\Component\Validator\Constraints as Assert;

final class OrderInput
{
    #[Assert\NotBlank]
    #[Assert\Regex('/^p_\d{3}$/')]
    public string $productId = '';

    #[Assert\Positive]
    #[Assert\LessThanOrEqual(20)]
    public int $quantity = 0;
}
