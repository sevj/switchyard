<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends a page of subscribers to Mailcrest, the mailing platform, through Signalbox's "mailcrest" client: the call
 * shows in Signalbox (its failure rate, its log) and the workflow's step names the client it calls.
 */
final class SendSubscribersStep
{
    public static function send(HttpClientInterface $mailcrest, WorkflowStepInput $input): WorkflowStepResult
    {
        $page = $input->mergedRecords()[0]['page'] ?? $input->iteration();
        $subscribers = array_map(static fn (int $i): array => ['email' => 'subscriber'.$page.'-'.$i.'@example.com'], range(1, 500));

        $response = $mailcrest->request('POST', 'lists/newsletter/subscribers', ['json' => ['page' => $page, 'subscribers' => $subscribers]]);
        if ($response->getStatusCode() >= 300) {
            $error = $response->toArray(false);

            throw new BusinessWorkflowException(\sprintf('Mailcrest refused page %d (HTTP %d: %s).', $page, $response->getStatusCode(), $error['message'] ?? 'no reason given'), 'refused');
        }

        return new WorkflowStepResult(processedCount: \count($subscribers));
    }
}
