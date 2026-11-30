<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Poll\PollOutcome;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use Switchyard\Demo\Catalog;
use Switchyard\Demo\Store;

/**
 * Imports the green coffee lots the importer has on offer. It asks for an export and polls until it is
 * ready, then imports the lots in a loop whose batches discover more lots (each lot lists the other lots
 * of its cooperative): 3 batches in flight, an idle driver, the lot and its producer written in parallel
 * and joined, and an ordered link step.
 */
final readonly class GreenLotsImportWorkflow implements WorkflowInterface
{
    public function __construct(private Store $store)
    {
    }

    public function definition(): WorkflowDefinition
    {
        $db = $this->store->connection();
        $origin = static fn (int $lot): string => Catalog::origins()[$lot % \count(Catalog::origins())];

        return new WorkflowDefinition('green_lots_import', 'Green lots import', 'Verdant Imports', 'Roasting plan', [
            new S('request_export', 'Request the lots export', WorkflowStepType::Write, new Step('request_export', static function () use ($db): WorkflowStepResult {
                $db->executeStatement('UPDATE demo_state SET attempts = 0 WHERE id = 1');

                return new WorkflowStepResult(records: [['export' => 1]]);
            })),
            S::poll('export_ready', 'Export ready?', new Step('export_ready', static function () use ($db): WorkflowStepResult {
                $attempts = (int) $db->fetchOne('UPDATE demo_state SET attempts = attempts + 1 WHERE id = 1 RETURNING attempts');

                return $attempts >= 3
                    ? new WorkflowStepResult(records: [['ready' => true]], poll: PollOutcome::ready())
                    : new WorkflowStepResult(poll: PollOutcome::notYet(\sprintf('Export at %d%%', $attempts * 33)));
            }), everySeconds: 3, timeoutSeconds: 120, dependsOn: ['request_export']),
            new S('queue_lots', 'Queue the first lot', WorkflowStepType::Read, new Step('queue_lots', static function () use ($db): WorkflowStepResult {
                $db->executeStatement('DELETE FROM demo_lot_queue');
                $db->executeStatement('DELETE FROM demo_lot_imported');
                $db->executeStatement('INSERT INTO demo_lot_queue (lot) VALUES (1)');

                return new WorkflowStepResult(records: [['queued' => 1]]);
            }), ['export_ready']),
            S::loop('lots', 'Import lots', maxIterations: 100, dependsOn: ['queue_lots'], maxInFlight: 3, steps: [
                new S('claim', 'Claim a lot', WorkflowStepType::Read, new Step('claim', static function () use ($db): WorkflowStepResult {
                    $lot = $db->fetchOne('DELETE FROM demo_lot_queue WHERE id = (SELECT id FROM demo_lot_queue ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED) RETURNING lot');
                    if (false === $lot) {
                        return new WorkflowStepResult(loop: LoopControl::idle(2));
                    }
                    sleep(1);

                    return new WorkflowStepResult(records: [['lot' => (int) $lot]], loop: LoopControl::next([]));
                })),
                new S('write_lot', 'Write the lot', WorkflowStepType::Write, new Step('write_lot', static function (WorkflowStepInput $input) use ($origin): WorkflowStepResult {
                    sleep(2);
                    $lot = $input->mergedRecords()[0]['lot'];

                    $report = StepReport::objects('Lots')->created(1);
                    if (0 === $lot % 10) {
                        $report = $report->anomaly('No cupping score yet', [$origin($lot) => 1]);
                    }

                    return new WorkflowStepResult(records: [['lot' => $lot, 'branch' => 'lot']], report: $report);
                }), ['claim']),
                new S('write_producer', 'Write the producer', WorkflowStepType::Write, new Step('write_producer', static function (WorkflowStepInput $input): WorkflowStepResult {
                    sleep(1);

                    return new WorkflowStepResult(
                        records: [['lot' => $input->mergedRecords()[0]['lot'], 'branch' => 'producer']],
                        report: StepReport::objects('Producers')->created(1),
                    );
                }), ['claim']),
                S::join('lot_written', 'Lot and producer written', ['write_lot', 'write_producer'], forwardRecords: true),
                new S('link', 'Link to the cooperative', WorkflowStepType::Linker, new Step('link', static function (WorkflowStepInput $input) use ($db): WorkflowStepResult {
                    $lot = $input->mergedRecords()[0]['lot'];
                    // The cooperative's other lots: new work for the loop.
                    if ($lot < 8) {
                        $db->executeStatement('INSERT INTO demo_lot_queue (lot) VALUES (?), (?)', [$lot * 2, $lot * 2 + 1]);
                    }
                    $db->executeStatement('INSERT INTO demo_lot_imported (lot) VALUES (?)', [$lot]);
                    sleep(1);

                    return new WorkflowStepResult(processedCount: 1, report: StepReport::links('Lots to cooperatives')->created(1));
                }), ['lot_written'], reads: ['claim'], concurrency: 1),
            ]),
            new S('summary', 'Summary', WorkflowStepType::Transform, new Step('summary', static function () use ($db): WorkflowStepResult {
                return new WorkflowStepResult(records: [['lots' => (int) $db->fetchOne('SELECT COUNT(*) FROM demo_lot_imported')]]);
            }), ['lots']),
        ], description: 'Waits for the importer\'s lots export, then imports the lots and their producers in batches that discover more lots.', category: 'Sourcing');
    }
}
