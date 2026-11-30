<?php

declare(strict_types=1);

namespace Switchyard\Demo\Command;

use Switchyard\Demo\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The demo's one chore, until stopped. Headway starts the workflows (jobs created by install.sh) and the
 * warehouse's counts keep the stock up; this only makes the mailing platform refuse the newsletter export
 * one run in two, so there is always a failed batch to relaunch.
 */
#[AsCommand('demo:launch', 'Keep the demo data moving: the newsletter export fails one run in two, until stopped')]
final readonly class LaunchCommand
{
    /** Seconds between two flips of the failure flag: about one Headway run of newsletter_export. */
    private const int FLIP_EVERY = 240;

    public function __construct(
        private Store $store,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Stop after one round')] bool $once = false): int
    {
        $failing = false;

        while (true) {
            $this->store->setNewsletterFails($failing = !$failing);
            $io->writeln(\sprintf('%s  newsletter export will %s', date('H:i:s'), $failing ? 'be refused on page 3' : 'go through'));

            if ($once) {
                return Command::SUCCESS;
            }

            sleep(self::FLIP_EVERY);
        }
    }
}
