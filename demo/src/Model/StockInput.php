<?php

declare(strict_types=1);

namespace Switchyard\Demo\Model;

use Symfony\Component\Validator\Constraints as Assert;

final class StockInput
{
    #[Assert\PositiveOrZero]
    public int $stock = 0;
}
