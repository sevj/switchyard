<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Switchyard\Inbound\InboundReceptions;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;

/**
 * Reads in batches the green coffee offers the importer mails to green@ember.test (Tollbooth's
 * "green_offers" source, "pull: true"): Headway runs it every 10 minutes, and each run takes what arrived
 * meanwhile. An offer without its "lot;origin;price_per_kg" header is rejected on its own; the others
 * are handled when the run completes.
 */
final readonly class GreenOffersImportWorkflow implements WorkflowInterface, ExecutableWorkflowStepInterface
{
    private const string HEADER = 'lot;origin;price_per_kg';

    public function __construct(private InboundReceptions $inbound)
    {
    }

    public function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('green_offers_import', 'Green coffee offers import', 'Importer mailbox', 'Green coffee prices', [
            new S('read_mails', 'Read the offers received', WorkflowStepType::Read, $this->inbound->read('green_offers', limit: 50)),
            new S('parse_offers', 'Parse the offers', WorkflowStepType::Transform, $this, ['read_mails']),
            new S('update_prices', 'Update the green coffee prices', WorkflowStepType::Write, new Step('update_prices', static function (WorkflowStepInput $input): WorkflowStepResult {
                $lots = $input->mergedRecords();

                return new WorkflowStepResult(processedCount: \count($lots), report: StepReport::objects('Lot prices')->updated(\count($lots)));
            }), ['parse_offers']),
        ], description: 'Reads in batches the offers the green coffee importer mails, then updates the price of each lot.', category: 'Sourcing');
    }

    public static function staticCode(): string
    {
        return 'parse_green_offers';
    }

    public function code(): string
    {
        return 'parse_offers';
    }

    public function name(): string
    {
        return 'Parse the offers';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        $lots = [];
        $rejected = 0;
        foreach ($input->mergedRecords() as $record) {
            $stream = $this->inbound->open($context, $record);
            $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($stream))));
            fclose($stream);

            if (self::HEADER !== trim($lines[0] ?? '')) {
                $this->inbound->reject($context, $record, \sprintf('The offer has no "%s" header.', self::HEADER));
                ++$rejected;
                continue;
            }

            foreach (\array_slice($lines, 1) as $line) {
                [$lot, $origin, $price] = array_pad(explode(';', trim($line)), 3, '');
                $lots[] = ['lot' => $lot, 'origin' => $origin, 'price_per_kg' => $price, 'reception' => $record['reception']];
            }
        }

        return new WorkflowStepResult(records: $lots, processedCount: \count($input->mergedRecords()), successCount: \count($input->mergedRecords()) - $rejected, errorCount: $rejected);
    }
}
