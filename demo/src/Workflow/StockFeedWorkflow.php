<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use Tollbooth\Inbound\Receptions;

/**
 * Started by Tollbooth for each stock feed the supplier drops in its bucket: the run's cause is the
 * reception, its "reception" parameter the id to read.
 */
final readonly class StockFeedWorkflow implements WorkflowInterface, ExecutableWorkflowStepInterface
{
    public function __construct(private Receptions $receptions)
    {
    }

    public function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('stock_feed_import', 'Stock feed import', 'Supplier bucket', 'Catalog', [
            new S('read_feed', 'Read the feed', WorkflowStepType::Read, $this),
            new S('update_stock', 'Update the stock', WorkflowStepType::Write, new Step('update_stock', static fn (WorkflowStepInput $input): WorkflowStepResult => new WorkflowStepResult(processedCount: \count($input->mergedRecords()))), ['read_feed']),
        ], description: 'Reads each stock feed Tollbooth received from the supplier, then updates the stock.', category: 'Catalog');
    }

    public static function staticCode(): string
    {
        return 'read_stock_feed';
    }

    public function code(): string
    {
        return 'read_feed';
    }

    public function name(): string
    {
        return 'Read the feed';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        $id = $context->metadata()['parameters']['reception'] ?? null;
        $reception = \is_string($id) ? $this->receptions->get($id) : null;
        if (null === $reception) {
            throw new BusinessWorkflowException('This run was not started by a Tollbooth reception.', 'no_reception');
        }

        try {
            $feed = json_decode($this->receptions->content($reception)->contents(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new BusinessWorkflowException(\sprintf('%s is not valid JSON: %s', $reception->metadata['name'] ?? $reception->id, $exception->getMessage()), 'unreadable');
        }

        return new WorkflowStepResult(records: \is_array($feed) && \is_array($feed['items'] ?? null) ? array_values($feed['items']) : []);
    }
}
