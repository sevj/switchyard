<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use Switchyard\Demo\Store;
use Tollbooth\Inbound\Receptions;

/**
 * Started by Tollbooth for each stock count the warehouse drops in its bucket: the run's cause is the
 * reception, its "reception" parameter the id to read. The count becomes the shop's stock, which the
 * wholesale sync then publishes to the cafés.
 */
final readonly class WarehouseStockImportWorkflow implements WorkflowInterface, ExecutableWorkflowStepInterface
{
    public function __construct(
        private Receptions $receptions,
        private Store $store,
    ) {
    }

    public function definition(): WorkflowDefinition
    {
        $store = $this->store;

        return new WorkflowDefinition('warehouse_stock_import', 'Warehouse stock import', 'Northdock bucket', 'Shop', [
            new S('read_count', 'Read the stock count', WorkflowStepType::Read, $this),
            new S('update_stock', 'Update the shop stock', WorkflowStepType::Write, new Step('update_stock', static function (WorkflowStepInput $input) use ($store): WorkflowStepResult {
                $counts = [];
                foreach ($input->mergedRecords() as $item) {
                    $counts[(string) ($item['sku'] ?? '')] = (int) ($item['quantity'] ?? 0);
                }
                $applied = $store->applyWarehouseCounts($counts);

                $report = StepReport::objects('Products')
                    ->updated($applied['updated'])
                    ->excluded('Same count as the shop', \count($counts) - $applied['updated'] - \count($applied['unknown']));
                if ([] !== $applied['unknown']) {
                    $report = $report->rejected(array_map(static fn (string $sku): array => ['key' => $sku, 'message' => 'Not sold by the shop (discontinued SKU?)'], $applied['unknown']));
                }

                return new WorkflowStepResult(processedCount: \count($counts), successCount: \count($counts) - \count($applied['unknown']), errorCount: \count($applied['unknown']), report: $report);
            }), ['read_count']),
        ], description: 'Sets the shop\'s stock to each count the warehouse sends.', category: 'Stock');
    }

    public static function staticCode(): string
    {
        return 'read_stock_count';
    }

    public function code(): string
    {
        return 'read_count';
    }

    public function name(): string
    {
        return 'Read the stock count';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        $id = $context->metadata()['parameters']['reception'] ?? null;
        $reception = \is_string($id) ? $this->receptions->get($id) : null;
        if (null === $reception) {
            throw new BusinessWorkflowException('This run was not started by a Tollbooth reception.', 'no_reception');
        }

        try {
            $count = json_decode($this->receptions->content($reception)->contents(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new BusinessWorkflowException(\sprintf('%s is not valid JSON: %s', $reception->metadata['name'] ?? $reception->id, $exception->getMessage()), 'unreadable');
        }

        $items = \is_array($count) && \is_array($count['items'] ?? null) ? array_values($count['items']) : [];

        return new WorkflowStepResult(records: $items, processedCount: \count($items), report: StepReport::objects('Products')->read(\count($items)));
    }
}
