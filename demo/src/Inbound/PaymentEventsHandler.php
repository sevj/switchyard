<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use Psr\Log\LoggerInterface;
use Switchyard\Demo\Store;
use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * Paynest's events: the payment of a shop order succeeded or failed. An event about an order the shop
 * does not know yet fails, and can be replayed once the order exists.
 *
 * The webhook is declared here rather than in the Tollbooth configuration, signed like Stripe's.
 */
#[Webhook(
    '/hooks/paynest',
    name: 'payments',
    partner: 'paynest',
    verify: ['type' => 'hmac', 'header' => 'Paynest-Signature', 'secret' => '%env(PAYMENTS_WEBHOOK_SECRET)%', 'scheme' => 'timestamped'],
    eventId: 'id',
    expect: '10 minutes',
)]
final readonly class PaymentEventsHandler implements InboundHandlerInterface
{
    public function __construct(
        private Store $store,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $event = json_decode($content->contents(), true);
        if (!\is_array($event) || !isset($event['type'], $event['data']['order'])) {
            throw new UnreadableReception('Not a Paynest payment event.');
        }

        $order = (string) $event['data']['order'];
        if (null === $this->store->findOrder($order)) {
            throw new \RuntimeException(\sprintf('Order %s is not in the shop (yet).', $order));
        }

        $this->logger->info('Payment {type} for order {order}', ['type' => $event['type'], 'order' => $order]);
    }
}
