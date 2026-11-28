<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;

/**
 * A step whose work is a closure: enough for demo workflows. A real host writes one class per step.
 */
class Step implements ExecutableWorkflowStepInterface
{
    /**
     * @param \Closure(WorkflowStepInput): WorkflowStepResult $work
     */
    public function __construct(private readonly string $code, private readonly \Closure $work)
    {
    }

    public static function staticCode(): string
    {
        return 'demo_step';
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->code;
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return ($this->work)($input);
    }
}
