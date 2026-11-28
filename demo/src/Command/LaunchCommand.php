<?php

declare(strict_types=1);

namespace Switchyard\Demo\Command;

use Switchyard\Demo\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The demo's own chores, until stopped. Headway starts the workflows (jobs created by install.sh); this
 * only keeps their data moving: Contacts export fails one run in two, and the stock is restocked.
 */
#[AsCommand('demo:launch', 'Keep the demo data moving: flip the failing export and restock, until stopped')]
final readonly class LaunchCommand
{
    /** Seconds between two flips of the failing export: about one Headway run of failing_pages. */
    private const int FLIP_EVERY = 240;
    private const int RESTOCK_EVERY = 300;

    public function __construct(
        private Store $store,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Stop after one round')] bool $once = false): int
    {
        $nextFlip = time();
        $nextRestock = time() + self::RESTOCK_EVERY;
        $failing = false;

        while (true) {
            if ($nextFlip <= time()) {
                $this->store->setFailingPages($failing = !$failing);
                $io->writeln(\sprintf('%s  contacts export will %s', date('H:i:s'), $failing ? 'fail' : 'succeed'));
                $nextFlip = time() + self::FLIP_EVERY;
            }

            if ($nextRestock <= time()) {
                $io->writeln(\sprintf('%s  restocked %d products', date('H:i:s'), $this->store->restock()));
                $nextRestock = time() + self::RESTOCK_EVERY;
            }

            if ($once) {
                return Command::SUCCESS;
            }

            sleep(5);
        }
    }
}
