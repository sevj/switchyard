<?php

declare(strict_types=1);

namespace Switchyard\Demo\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Check\CheckOutcome;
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
 * The suite's first cross-product flow in the demo: Fluxx pushes the catalog's stock to the partner
 * through the partner API that Tollbooth serves. Every call shows in Tollbooth as the consumer
 * "fluxx-sync"; refused calls show in the run report, and the check step compares both sides.
 */
final readonly class CatalogSyncWorkflow implements WorkflowInterface
{
    public function __construct(
        private Store $store,
        private HttpClientInterface $partnerApiClient,
    ) {
    }

    public function definition(): WorkflowDefinition
    {
        $store = $this->store;
        $api = $this->partnerApiClient;

        return new WorkflowDefinition('catalog_sync', 'Catalog stock sync', 'Catalog', 'Partner API', [
            new S('read_catalog', 'Read the catalog stock', WorkflowStepType::Read, new Step('read_catalog', static function () use ($store): WorkflowStepResult {
                $stock = $store->catalogStock();
                $records = [];

                foreach ($stock as $id => $count) {
                    $records[] = ['product_id' => $id, 'stock' => $count];
                }

                return new WorkflowStepResult(records: $records, processedCount: \count($records), report: StepReport::objects('Products')->read(\count($records)));
            })),
            new S('push_stock', 'Push the stock to the partner', WorkflowStepType::Write, new Step('push_stock', static function (WorkflowStepInput $input) use ($api): WorkflowStepResult {
                $records = $input->mergedRecords();
                $responses = [];

                foreach ($records as $record) {
                    $responses[$record['product_id']] = $api->request('PUT', 'stock/'.$record['product_id'], ['json' => ['stock' => $record['stock']]]);
                }

                $refused = [];

                foreach ($responses as $id => $response) {
                    $status = $response->getStatusCode();

                    if ($status >= 300) {
                        $refused[$id] = 'HTTP '.$status;
                    }
                }

                $report = StepReport::objects('Partner stock')->updated(\count($records) - \count($refused));

                if ([] !== $refused) {
                    $report = $report->anomaly('Refused by the partner', $refused);
                }

                return new WorkflowStepResult(
                    processedCount: \count($records),
                    successCount: \count($records) - \count($refused),
                    errorCount: \count($refused),
                    report: $report,
                );
            }), ['read_catalog']),
            new S('check_stock', 'Partner stock matches the catalog', WorkflowStepType::Check, new CheckStep('check_stock', static function () use ($store): WorkflowStepResult {
                $catalog = $store->catalogStock();
                $partner = $store->partnerStock();
                $different = array_keys(array_filter($catalog, static fn (int $count, string $id): bool => ($partner[$id] ?? null) !== $count, \ARRAY_FILTER_USE_BOTH));

                return new WorkflowStepResult(checkReport: new CheckReport([
                    new CheckResult(
                        name: 'Products with the same stock on both sides',
                        outcome: [] === $different ? CheckOutcome::Ok : CheckOutcome::Deviation,
                        expected: (string) \count($catalog),
                        actual: (string) (\count($catalog) - \count($different)),
                        samples: \array_slice($different, 0, 20),
                        subject: 'Stock',
                        hint: 'A product differs when the partner refused its update, or when an order changed the stock during the sync.',
                    ),
                ]));
            }), ['push_stock']),
        ], description: 'Pushes the stock of every product to the partner API served by Tollbooth.', category: 'Catalog');
    }
}
