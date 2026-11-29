<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Headway\Attribute\AsSchedulableCommand;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Drops an order file at the fake carrier, as a host would: written under a temporary name, then renamed,
 * so the carrier never picks up a half-written file. The storage is wrapped by Signalbox, which logs both.
 */
#[AsCommand('demo:carrier-drop', 'Drop an order file at the fake carrier through Signalbox')]
#[AsSchedulableCommand('Drop orders at the carrier', [], 'Writes an order file to the carrier\'s outbox, then renames it.')]
final readonly class CarrierDropCommand
{
    public function __construct(private FilesystemOperator $carrierFiles)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $lines = ['order_id;sku;quantity'];
        for ($i = 0, $n = random_int(8, 40); $i < $n; ++$i) {
            $lines[] = \sprintf('%d;AB-%04d;%d', random_int(10000, 99999), random_int(1, 9999), random_int(1, 5));
        }

        $name = 'outbox/orders-'.date('Ymd-Hi').'.csv';
        $this->carrierFiles->write($name.'.part', implode("\n", $lines)."\n");
        $this->carrierFiles->move($name.'.part', $name);
        $io->success(\sprintf('%s dropped, %d orders.', $name, \count($lines) - 1));

        return Command::SUCCESS;
    }
}
