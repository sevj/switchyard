<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Switchyard\Contracts\Link\Attribute\Link;
use Switchyard\Demo\Store;

/**
 * Sends a page of subscribers to Mailcrest, the mailing platform. It calls Mailcrest itself rather than through
 * a building block, so it declares the exchange: every workflow that uses the step calls the partner.
 */
#[Link(to: 'partner:mailcrest', label: 'subscribers')]
final readonly class SendSubscribersStep implements ExecutableWorkflowStepInterface
{
    public function __construct(private Store $store)
    {
    }

    public static function staticCode(): string
    {
        return 'send_subscribers';
    }

    public function code(): string
    {
        return 'send_page';
    }

    public function name(): string
    {
        return 'Send to Mailcrest';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        if (3 === $input->iteration() && $this->store->newsletterFails()) {
            throw new BusinessWorkflowException('Mailcrest refused page 3 (HTTP 422: "anna.k@@example.com" in row 57 is not an email address).', 'refused');
        }

        return new WorkflowStepResult(processedCount: 500);
    }
}
