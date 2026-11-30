<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Switchyard\Link\PartnerCallStep;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends the newsletter subscribers to Mailcrest, the mailing platform, through Signalbox's "mailcrest" client,
 * 6 pages of 500. While the demo's failure flag is on, Mailcrest refuses page 3 for an invalid address; the
 * launcher turns the flag on one run in eight, so the back office often has a failed batch to relaunch, and
 * Signalbox shows the refused call.
 */
final readonly class NewsletterExportWorkflow implements WorkflowInterface
{
    public function __construct(private HttpClientInterface $mailcrestClient)
    {
    }

    public function definition(): WorkflowDefinition
    {
        $mailcrest = $this->mailcrestClient;

        return new WorkflowDefinition('newsletter_export', 'Newsletter audience export', 'Shop customers', 'Mailcrest', [
            S::loop('pages', 'Subscriber pages', maxIterations: 20, maxInFlight: 2, steps: [
                new S('read_page', 'Read a page of subscribers', WorkflowStepType::Read, new Step('read_page', static function (WorkflowStepInput $input): WorkflowStepResult {
                    $page = $input->loopCursor()['page'] ?? 1;
                    sleep(1);

                    return new WorkflowStepResult(records: [['page' => $page, 'subscribers' => 500]], loop: $page < 6 ? LoopControl::next(['page' => $page + 1], total: 6) : LoopControl::done());
                })),
                new S('send_page', 'Send to Mailcrest', WorkflowStepType::Write, new PartnerCallStep('send_page', 'mailcrest', $mailcrest, static fn (HttpClientInterface $mailcrest, WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult => SendSubscribersStep::send($mailcrest, $input)), ['read_page'], concurrency: 1),
            ]),
        ], description: 'Sends the newsletter subscribers to Mailcrest, page by page; one run in eight is refused on page 3, to relaunch from the back office.', category: 'Marketing');
    }
}
