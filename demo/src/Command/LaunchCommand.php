<?php

declare(strict_types=1);

namespace Switchyard\Demo\Command;

use Fluxx\Workflow\FluxxEngineInterface;
use Fluxx\Workflow\Lock\WorkflowExecutionLockConflict;
use Switchyard\Demo\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Starts the demo workflows on a timetable, the job Headway will do once it exists.
 */
#[AsCommand('demo:launch', 'Start the demo workflows on a timetable, until stopped')]
final readonly class LaunchCommand
{
    /** Seconds between two runs of each workflow. */
    private const array EVERY = [
        'catalog_sync' => 120,
        'failing_pages' => 240,
        'snowball' => 420,
    ];

    private const int RESTOCK_EVERY = 300;

    public function __construct(
        private FluxxEngineInterface $engine,
        private Store $store,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Stop after one round')] bool $once = false): int
    {
        // Everything starts at once on the first round, so the back office has data within a minute.
        $next = array_fill_keys(array_keys(self::EVERY), time());
        $nextRestock = time() + self::RESTOCK_EVERY;
        $failing = false;

        while (true) {
            foreach ($next as $workflow => $at) {
                if ($at > time()) {
                    continue;
                }

                if ('failing_pages' === $workflow) {
                    $this->store->setFailingPages($failing = !$failing);
                }

                try {
                    $runId = $this->engine->run($workflow, trigger: 'demo-launcher');
                    $io->writeln(\sprintf('%s  %s started: %s', date('H:i:s'), $workflow, $runId));
                } catch (WorkflowExecutionLockConflict $exception) {
                    $io->writeln(\sprintf('%s  %s still running (%s), skipped', date('H:i:s'), $workflow, $exception->activeRunId()));
                }

                $next[$workflow] = time() + self::EVERY[$workflow];
            }

            if ($once) {
                return Command::SUCCESS;
            }

            if ($nextRestock <= time()) {
                $io->writeln(\sprintf('%s  restocked %d products', date('H:i:s'), $this->store->restock()));
                $nextRestock = time() + self::RESTOCK_EVERY;
            }

            sleep(5);
        }
    }
}
