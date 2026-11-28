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
use Switchyard\Demo\Store;

/**
 * Polling, then a loop over a queue its own batches refill: 3 batches in flight, an idle driver, two
 * parallel writes joined with forwarded records, and an ordered link step that adds work.
 */
final readonly class SnowballWorkflow implements WorkflowInterface
{
    public function __construct(private Store $store)
    {
    }

    public function definition(): WorkflowDefinition
    {
        $db = $this->store->connection();

        return new WorkflowDefinition('snowball', 'Media import', 'TMDB', 'Catalog', [
            new S('request_export', 'Request an export', WorkflowStepType::Write, new Step('request_export', static function () use ($db): WorkflowStepResult {
                $db->executeStatement('UPDATE demo_state SET attempts = 0 WHERE id = 1');

                return new WorkflowStepResult(records: [['export' => 1]]);
            })),
            S::poll('export_ready', 'Export ready?', new Step('export_ready', static function () use ($db): WorkflowStepResult {
                $attempts = (int) $db->fetchOne('UPDATE demo_state SET attempts = attempts + 1 WHERE id = 1 RETURNING attempts');

                return $attempts >= 3
                    ? new WorkflowStepResult(records: [['ready' => true]], poll: PollOutcome::ready())
                    : new WorkflowStepResult(poll: PollOutcome::notYet(\sprintf('Export at %d%%', $attempts * 33)));
            }), everySeconds: 3, timeoutSeconds: 120, dependsOn: ['request_export']),
            new S('seed', 'Seed the queue', WorkflowStepType::Read, new Step('seed', static function () use ($db): WorkflowStepResult {
                $db->executeStatement('DELETE FROM demo_queue');
                $db->executeStatement('DELETE FROM demo_written');
                $db->executeStatement('INSERT INTO demo_queue (item) VALUES (1)');

                return new WorkflowStepResult(records: [['seeded' => 1]]);
            }), ['export_ready']),
            S::loop('snowball', 'Import batches', maxIterations: 100, dependsOn: ['seed'], maxInFlight: 3, steps: [
                new S('claim', 'Claim an item', WorkflowStepType::Read, new Step('claim', static function () use ($db): WorkflowStepResult {
                    $item = $db->fetchOne('DELETE FROM demo_queue WHERE id = (SELECT id FROM demo_queue ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED) RETURNING item');

                    if (false === $item) {
                        return new WorkflowStepResult(loop: LoopControl::idle(2));
                    }

                    sleep(1);

                    return new WorkflowStepResult(records: [['item' => (int) $item]], loop: LoopControl::next([]));
                })),
                new S('write_works', 'Write works', WorkflowStepType::Write, new Step('write_works', static function (WorkflowStepInput $input): WorkflowStepResult {
                    sleep(2);
                    $item = $input->mergedRecords()[0]['item'];

                    return new WorkflowStepResult(
                        records: [['item' => $item, 'branch' => 'works']],
                        report: StepReport::objects('Works')->created(1)->anomaly('Missing poster', ['item group '.($item % 3) => 1]),
                    );
                }), ['claim']),
                new S('write_people', 'Write people', WorkflowStepType::Write, new Step('write_people', static function (WorkflowStepInput $input): WorkflowStepResult {
                    sleep(1);

                    return new WorkflowStepResult(
                        records: [['item' => $input->mergedRecords()[0]['item'], 'branch' => 'people']],
                        report: StepReport::objects('People')->created(2),
                    );
                }), ['claim']),
                S::join('writes_done', 'Writes done', ['write_works', 'write_people'], forwardRecords: true),
                new S('link', 'Link and discover', WorkflowStepType::Linker, new Step('link', static function (WorkflowStepInput $input) use ($db): WorkflowStepResult {
                    $item = $input->mergedRecords()[0]['item'];

                    if ($item < 8) {
                        $db->executeStatement('INSERT INTO demo_queue (item) VALUES (?), (?)', [$item * 2, $item * 2 + 1]);
                    }

                    $db->executeStatement('INSERT INTO demo_written (item) VALUES (?)', [$item]);
                    sleep(1);

                    return new WorkflowStepResult(processedCount: 1, report: StepReport::links('Works to people')->created(2));
                }), ['writes_done'], reads: ['claim'], concurrency: 1),
            ]),
            new S('summary', 'Summary', WorkflowStepType::Transform, new Step('summary', static function () use ($db): WorkflowStepResult {
                return new WorkflowStepResult(records: [['written' => (int) $db->fetchOne('SELECT COUNT(*) FROM demo_written')]]);
            }), ['snowball']),
        ], description: 'Waits for an export, then imports it in batches that discover more work.', category: 'Catalog');
    }
}
