<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use Psr\Log\LoggerInterface;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * The carrier's acknowledgement files: one line per order of the file we dropped, accepted or refused.
 */
final readonly class CarrierAckHandler implements InboundHandlerInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $lines = array_values(array_filter(explode("\n", $content->contents())));
        if (!str_starts_with($lines[0] ?? '', 'order_id;status')) {
            throw new UnreadableReception('The acknowledgement file has no "order_id;status" header.');
        }

        $refused = \count(array_filter($lines, static fn (string $line): bool => str_contains($line, ';refused')));
        $this->logger->info('Carrier acknowledged {name}: {orders} orders, {refused} refused', [
            'name' => $reception->metadata['name'] ?? '',
            'orders' => \count($lines) - 1,
            'refused' => $refused,
        ]);
    }
}
