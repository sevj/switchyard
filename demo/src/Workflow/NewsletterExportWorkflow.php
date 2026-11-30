<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use Switchyard\Demo\Store;

/**
 * Sends the newsletter subscribers to the mailing platform, 6 pages of 500. While the demo's failure flag
 * is on, the platform refuses page 3 for an invalid address; the launcher turns the flag on every other
 * run, so the back office always has a failed batch to relaunch.
 */
final readonly class NewsletterExportWorkflow implements WorkflowInterface
{
    public function __construct(private Store $store)
    {
    }

    public function definition(): WorkflowDefinition
    {
        $store = $this->store;

        return new WorkflowDefinition('newsletter_export', 'Newsletter audience export', 'Shop customers', 'Mailing platform', [
            S::loop('pages', 'Subscriber pages', maxIterations: 20, maxInFlight: 2, steps: [
                new S('read_page', 'Read a page of subscribers', WorkflowStepType::Read, new Step('read_page', static function (WorkflowStepInput $input): WorkflowStepResult {
                    $page = $input->loopCursor()['page'] ?? 1;
                    sleep(1);

                    return new WorkflowStepResult(records: [['page' => $page, 'subscribers' => 500]], loop: $page < 6 ? LoopControl::next(['page' => $page + 1], total: 6) : LoopControl::done());
                })),
                new S('send_page', 'Send to the mailing platform', WorkflowStepType::Write, new Step('send_page', static function (WorkflowStepInput $input) use ($store): WorkflowStepResult {
                    if (3 === $input->iteration() && $store->newsletterFails()) {
                        throw new BusinessWorkflowException('The mailing platform refused page 3 (HTTP 422: "anna.k@@example.com" in row 57 is not an email address).', 'refused');
                    }

                    return new WorkflowStepResult(processedCount: 500);
                }), ['read_page'], concurrency: 1),
            ]),
        ], description: 'Sends the newsletter subscribers to the mailing platform, page by page; one run in two is refused on page 3, to relaunch from the back office.', category: 'Marketing');
    }
}
