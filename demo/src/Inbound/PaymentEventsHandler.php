<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use Psr\Log\LoggerInterface;
use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * The payment provider's events: a payment succeeded or failed. One in ten refers to an unknown order,
 * which fails and can be replayed once the order exists.
 *
 * The webhook is declared here rather than in the Tollbooth configuration, signed like Stripe's.
 */
#[Webhook(
    '/hooks/payments',
    name: 'payments',
    partner: 'paybox',
    verify: ['type' => 'hmac', 'header' => 'Pay-Signature', 'secret' => '%env(PAYMENTS_WEBHOOK_SECRET)%', 'scheme' => 'timestamped'],
    eventId: 'id',
    expect: '10 minutes',
)]
final readonly class PaymentEventsHandler implements InboundHandlerInterface
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $event = json_decode($content->contents(), true);
        if (!\is_array($event) || !isset($event['type'], $event['data']['order'])) {
            throw new UnreadableReception('Not a payment event.');
        }
        if (str_starts_with((string) $event['data']['order'], 'X')) {
            throw new \RuntimeException(\sprintf('Order %s does not exist (yet).', $event['data']['order']));
        }

        $this->logger->info('Payment {type} for order {order}', ['type' => $event['type'], 'order' => $event['data']['order']]);
    }
}
