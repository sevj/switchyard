<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use Psr\Log\LoggerInterface;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * The supplier's price list, the CSV attached to its monthly mail.
 */
final readonly class PriceListHandler implements InboundHandlerInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $lines = array_values(array_filter(explode("\n", $content->contents())));
        if ('sku;price' !== ($lines[0] ?? null)) {
            throw new UnreadableReception('The price list has no "sku;price" header.');
        }

        $this->logger->info('Price list from {from}: {prices} prices', ['from' => $reception->metadata['from'] ?? '', 'prices' => \count($lines) - 1]);
    }
}
