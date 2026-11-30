<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Headway\Attribute\AsSchedulableCommand;
use League\Flysystem\FilesystemOperator;
use Switchyard\Contracts\Link\Attribute\Link;
use Switchyard\Demo\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Hands the shop's last orders to Parcelway as a shipment file, as a host would: written under a
 * temporary name, then renamed, so the carrier never picks up a half-written file. The storage is
 * wrapped by Signalbox, which logs both.
 */
#[Link(to: 'signalbox:channel:parcelway')]
#[AsCommand('demo:shipments', 'Drop the last orders at Parcelway as a shipment file, through Signalbox')]
#[AsSchedulableCommand('Ship the orders', [], 'Writes the orders of the last 5 minutes to Parcelway\'s outbox, then renames the file.')]
final readonly class ShipmentsCommand
{
    public function __construct(
        private FilesystemOperator $parcelwayFiles,
        private Store $store,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $orders = $this->store->recentOrders(5, 200);
        if ([] === $orders) {
            $io->success('No order to ship.');

            return Command::SUCCESS;
        }

        $lines = ['order_id;sku;quantity'];
        foreach ($orders as $order) {
            $lines[] = \sprintf('%s;%s;%d', $order['id'], $order['sku'], $order['quantity']);
        }

        $name = 'outbox/shipments-'.date('Ymd-Hi').'.csv';
        $this->parcelwayFiles->write($name.'.part', implode("\n", $lines)."\n");
        $this->parcelwayFiles->move($name.'.part', $name);
        $io->success(\sprintf('%s dropped, %d orders.', $name, \count($orders)));

        return Command::SUCCESS;
    }
}
