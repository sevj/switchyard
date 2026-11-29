<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use Psr\Log\LoggerInterface;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * The supplier's stock feed, a JSON file in its bucket. Now and then the supplier exports a truncated file.
 */
final readonly class StockFeedHandler implements InboundHandlerInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        try {
            $feed = json_decode($content->contents(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new UnreadableReception('The stock feed is not valid JSON: '.$exception->getMessage(), previous: $exception);
        }

        $this->logger->info('Stock feed {name}: {items} items', ['name' => $reception->metadata['name'] ?? '', 'items' => \is_array($feed) ? \count($feed['items'] ?? []) : 0]);
    }
}
