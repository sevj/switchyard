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
 * A loop of 6 pages whose write refuses page 3 while the demo's failure flag is on. The launcher turns
 * the flag on every other run, so the back office always has a failed batch to relaunch.
 */
final readonly class FailingPagesWorkflow implements WorkflowInterface
{
    public function __construct(private Store $store)
    {
    }

    public function definition(): WorkflowDefinition
    {
        $store = $this->store;

        return new WorkflowDefinition('failing_pages', 'Contacts export', 'CRM', 'Mailing', [
            S::loop('pages', 'Pages', maxIterations: 20, maxInFlight: 2, steps: [
                new S('read_page', 'Read a page', WorkflowStepType::Read, new Step('read_page', static function (WorkflowStepInput $input): WorkflowStepResult {
                    $page = $input->loopCursor()['page'] ?? 1;
                    sleep(1);

                    return new WorkflowStepResult(records: [['page' => $page]], loop: $page < 6 ? LoopControl::next(['page' => $page + 1], total: 6) : LoopControl::done());
                })),
                new S('write_page', 'Write a page', WorkflowStepType::Write, new Step('write_page', static function (WorkflowStepInput $input) use ($store): WorkflowStepResult {
                    if (3 === $input->iteration() && $store->failingPages()) {
                        throw new BusinessWorkflowException('The mailing platform refused page 3 (HTTP 422: invalid email in row 57).', 'refused');
                    }

                    return new WorkflowStepResult(processedCount: 1);
                }), ['read_page'], concurrency: 1),
            ]),
        ], description: 'Exports contacts page by page; page 3 is refused every other run, to relaunch from the back office.', category: 'Marketing');
    }
}
