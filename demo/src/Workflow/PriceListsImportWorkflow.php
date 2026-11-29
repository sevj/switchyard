<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Switchyard\Inbound\InboundReceptions;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;

/**
 * Reads in batches the price lists the supplier mails (Tollbooth's "price_lists" source, "pull: true"):
 * Headway runs it every 10 minutes, and each run takes what arrived meanwhile. A list without its
 * "sku;price" header is rejected on its own; the others are handled when the run completes.
 */
final readonly class PriceListsImportWorkflow implements WorkflowInterface, ExecutableWorkflowStepInterface
{
    public function __construct(private InboundReceptions $inbound)
    {
    }

    public function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('price_lists_import', 'Price lists import', 'Supplier mailbox', 'Catalog', [
            new S('read_mails', 'Read the price lists received', WorkflowStepType::Read, $this->inbound->read('price_lists', limit: 50)),
            new S('parse_lists', 'Parse the lists', WorkflowStepType::Transform, $this, ['read_mails']),
            new S('update_prices', 'Update the prices', WorkflowStepType::Write, new Step('update_prices', static fn (WorkflowStepInput $input): WorkflowStepResult => new WorkflowStepResult(processedCount: \count($input->mergedRecords()))), ['parse_lists']),
        ], description: 'Reads in batches the price lists the supplier mails, then updates the prices.', category: 'Catalog');
    }

    public static function staticCode(): string
    {
        return 'parse_price_lists';
    }

    public function code(): string
    {
        return 'parse_lists';
    }

    public function name(): string
    {
        return 'Parse the lists';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        $prices = [];
        $rejected = 0;
        foreach ($input->mergedRecords() as $record) {
            $stream = $this->inbound->open($context, $record);
            $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($stream))));
            fclose($stream);

            if ('sku;price' !== trim($lines[0] ?? '')) {
                $this->inbound->reject($context, $record, 'The price list has no "sku;price" header.');
                ++$rejected;
                continue;
            }
            foreach (\array_slice($lines, 1) as $line) {
                [$sku, $price] = array_pad(explode(';', trim($line)), 2, '');
                $prices[] = ['sku' => $sku, 'price' => $price, 'reception' => $record['reception']];
            }
        }

        return new WorkflowStepResult(records: $prices, processedCount: \count($input->mergedRecords()), successCount: \count($input->mergedRecords()) - $rejected, errorCount: $rejected);
    }
}
