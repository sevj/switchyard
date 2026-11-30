<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Switchyard\Link\PartnerCallStep;
use Fluxx\Workflow\Check\CheckOutcome;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Check\CheckReport;
use Fluxx\Workflow\Check\CheckResult;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use Switchyard\Demo\Store;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The suite's cross-product flow in the demo: Fluxx publishes the shop's stock to the wholesale portal the
 * cafés order from, through the wholesale API that Tollbooth serves. Every call shows in Tollbooth as the
 * consumer "wholesale-sync" and in Signalbox under the "wholesale_portal" client; refused calls show in
 * the run report, and the check step compares both sides.
 */
final readonly class WholesaleStockSyncWorkflow implements WorkflowInterface
{
    public function __construct(
        private Store $store,
        private HttpClientInterface $wholesalePortalClient,
    ) {
    }

    public function definition(): WorkflowDefinition
    {
        $store = $this->store;
        $api = $this->wholesalePortalClient;

        return new WorkflowDefinition('wholesale_stock_sync', 'Wholesale stock sync', 'Shop', 'Wholesale portal', [
            new S('read_stock', 'Read the shop stock', WorkflowStepType::Read, new Step('read_stock', static function () use ($store): WorkflowStepResult {
                $records = [];
                foreach ($store->shopStock() as $sku => $count) {
                    $records[] = ['sku' => $sku, 'stock' => $count];
                }

                return new WorkflowStepResult(records: $records, processedCount: \count($records), report: StepReport::objects('Products')->read(\count($records)));
            })),
            // A "call a partner" step: it declares that this workflow calls the Signalbox client wholesale_portal.
            new S('publish_stock', 'Publish to the wholesale portal', WorkflowStepType::Write, new PartnerCallStep('publish_stock', 'wholesale_portal', $api, static function (HttpClientInterface $api, WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult {
                $records = $input->mergedRecords();
                $responses = [];
                foreach ($records as $record) {
                    $responses[$record['sku']] = $api->request('PUT', 'stock/'.$record['sku'], ['json' => ['stock' => $record['stock']]]);
                }

                $refused = [];
                foreach ($responses as $sku => $response) {
                    $status = $response->getStatusCode();
                    if ($status >= 300) {
                        $refused[$sku] = 'HTTP '.$status;
                    }
                }

                $report = StepReport::objects('Portal stock')->updated(\count($records) - \count($refused));
                if ([] !== $refused) {
                    $report = $report->anomaly('Refused by the portal', $refused);
                }

                return new WorkflowStepResult(
                    processedCount: \count($records),
                    successCount: \count($records) - \count($refused),
                    errorCount: \count($refused),
                    report: $report,
                );
            }), ['read_stock']),
            new S('check_stock', 'Portal stock matches the shop', WorkflowStepType::Check, new CheckStep('check_stock', static function () use ($store): WorkflowStepResult {
                $shop = $store->shopStock();
                $portal = $store->wholesaleStock();
                $different = array_keys(array_filter($shop, static fn (int $count, string $sku): bool => ($portal[$sku] ?? null) !== $count, \ARRAY_FILTER_USE_BOTH));

                return new WorkflowStepResult(checkReport: new CheckReport([
                    new CheckResult(
                        name: 'Products with the same stock in the shop and on the portal',
                        outcome: [] === $different ? CheckOutcome::Ok : CheckOutcome::Deviation,
                        expected: (string) \count($shop),
                        actual: (string) (\count($shop) - \count($different)),
                        samples: \array_slice($different, 0, 20),
                        subject: 'Stock',
                        hint: 'A product differs when the portal refused its update, or when an order changed the stock during the sync.',
                    ),
                ]));
            }), ['publish_stock']),
        ], description: 'Publishes the stock of every coffee to the wholesale portal the cafés order from.', category: 'Wholesale');
    }
}
