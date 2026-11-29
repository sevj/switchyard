<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use Switchyard\Contracts\Outcome\OutcomeStatus;
use Tollbooth\Inbound\Outcome\OutcomeDraft;
use Tollbooth\Inbound\Outcome\OutcomeReaderInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

/**
 * Each line of the carrier's ack file is the outcome of one order of the file we dropped: accepted, or
 * refused with the carrier's reason. Signalbox attaches them to the drop.
 */
final readonly class CarrierAckReader implements OutcomeReaderInterface
{
    public function read(Reception $reception, ReceptionContent $content, OutcomeDraft $draft): iterable
    {
        $lines = array_values(array_filter(explode("\n", $content->contents())));
        if (!str_starts_with($lines[0] ?? '', 'order_id;status')) {
            throw new UnreadableReception('The acknowledgement file has no "order_id;status" header.');
        }

        foreach (\array_slice($lines, 1) as $line) {
            [$order, $status, $reason] = explode(';', $line, 3) + ['', '', ''];

            yield 'accepted' === $status
                ? $draft->outcome(OutcomeStatus::Succeeded, item: $order)
                : $draft->outcome(OutcomeStatus::Failed, item: $order, reason: $reason, code: $status, permanent: true);
        }
    }
}
