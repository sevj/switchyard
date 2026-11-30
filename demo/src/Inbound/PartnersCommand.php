<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use AsyncAws\S3\S3Client;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use Switchyard\Demo\Catalog;
use Switchyard\Demo\Store;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Plays Ember Roastery's partners, what Tollbooth inbound receives: Paynest's payment webhooks for the
 * shop's orders, Parcelway's acknowledgements of the shipment files, Northdock's stock counts in its
 * bucket, and Verdant Imports' green coffee offers by mail.
 */
#[AsCommand('demo:partners', 'Play the partners: payment webhooks, carrier acknowledgements, warehouse stock counts, green coffee offers by mail')]
final class PartnersCommand
{
    public const string BUCKET = 'northdock-exports';

    private ?string $lastEvent = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly FilesystemOperator $carrier,
        private readonly FilesystemOperator $warehouse,
        private readonly S3Client $s3,
        private readonly string $webhookUrl,
        private readonly string $webhookSecret,
        private readonly string $smtpDsn,
        private readonly Store $store,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Create the warehouse\'s bucket, then stop')] bool $setup = false,
        #[Option('One round, then stop')] bool $once = false,
        #[Option('Seconds between two rounds')] int $every = 20,
    ): int {
        if ($setup) {
            if (!$this->s3->bucketExists(['Bucket' => self::BUCKET])->isSuccess()) {
                $this->s3->createBucket(['Bucket' => self::BUCKET]);
            }
            $io->success('The warehouse\'s bucket is ready.');

            return Command::SUCCESS;
        }

        for ($round = 0; ; ++$round) {
            foreach ([
                'paynest' => fn (): string => $this->payment(),
                'parcelway' => fn (): string => $this->carrierAcks(),
                'northdock' => fn (): string => 0 === $round % 6 ? $this->stockCount() : '',
                'verdant' => fn (): string => 0 === $round % 15 ? $this->greenOffer() : '',
            ] as $partner => $play) {
                try {
                    $done = $play();
                    if ('' !== $done) {
                        $io->writeln(\sprintf('[%s] %s: %s', date('H:i:s'), $partner, $done));
                    }
                } catch (\Throwable $exception) {
                    $io->writeln(\sprintf('[%s] %s failed: %s', date('H:i:s'), $partner, $exception->getMessage()));
                }
            }

            if ($once) {
                return Command::SUCCESS;
            }
            sleep(max(1, $every));
        }
    }

    /**
     * Paynest tells the shop how the payment of a recent order went. Now and then the same event comes
     * twice, or about an order the shop does not know yet, or signed with a secret rotated on their side.
     */
    private function payment(): string
    {
        $roll = random_int(1, 100);
        if ($roll <= 3 && null !== $this->lastEvent) {
            $body = $this->lastEvent;
            $kind = 'delivered again';
        } else {
            $orders = $this->store->recentOrders(10);
            if ([] === $orders) {
                return '';
            }
            $order = $orders[array_rand($orders)];
            if ($roll <= 5) {
                // The payment page ran ahead of the shop: the order is not saved yet.
                $order = ['id' => 'ord_'.bin2hex(random_bytes(5)), 'total_cents' => $order['total_cents']];
            }
            $body = json_encode([
                'id' => 'evt_'.bin2hex(random_bytes(6)),
                'type' => random_int(1, 20) > 1 ? 'payment.succeeded' : 'payment.failed',
                'data' => ['order' => $order['id'], 'amount' => $order['total_cents'], 'currency' => 'EUR'],
            ], \JSON_THROW_ON_ERROR);
            $this->lastEvent = $body;
            $kind = 'sent';
        }

        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $roll >= 100 ? 'rotated-secret' : $this->webhookSecret);
        $response = $this->http->request('POST', $this->webhookUrl, [
            'headers' => ['Content-Type' => 'application/json', 'Paynest-Signature' => \sprintf('t=%d,v1=%s', $timestamp, $signature)],
            'body' => $body,
        ]);

        return \sprintf('event %s, answered %d', $kind, $response->getStatusCode());
    }

    /**
     * Parcelway answers each shipment file the shop dropped with an ack file: one line per order,
     * accepted or, rarely, refused. One file in a hundred comes back garbled.
     */
    private function carrierAcks(): string
    {
        $acked = [];
        foreach ($this->carrier->listContents('outbox') as $item) {
            if (!$item instanceof FileAttributes || !str_ends_with($item->path(), '.csv')) {
                continue;
            }
            $name = basename($item->path());
            $ack = 'inbox/ack-'.$name;
            if ($this->carrier->fileExists($ack) || $this->carrier->fileExists('inbox/done/ack-'.$name)) {
                continue;
            }

            $lines = ['order_id;status;reason'];
            foreach (\array_slice(explode("\n", trim($this->carrier->read($item->path()))), 1) as $order) {
                $reasons = ['address incomplete', 'postcode not served', 'parcel over 30 kg'];
                $lines[] = explode(';', $order)[0].';'.(random_int(1, 60) > 1 ? 'accepted;' : 'refused;'.$reasons[array_rand($reasons)]);
            }
            $content = random_int(1, 100) > 1 ? implode("\n", $lines)."\n" : "garbled\x00export\n";
            $this->carrier->write($ack.'.part', $content);
            $this->carrier->move($ack.'.part', $ack);
            $acked[] = $name;
        }

        return [] === $acked ? '' : 'acknowledged '.implode(', ', $acked);
    }

    /**
     * Northdock counts the shelves and drops the count in its bucket. A product running low gets a fresh
     * roast; now and then a discontinued bag is still on a shelf, and one file in forty is cut short.
     */
    private function stockCount(): string
    {
        $items = [];
        foreach ($this->store->shopStock() as $sku => $stock) {
            $items[] = ['sku' => $sku, 'quantity' => $stock < 12 ? $stock + random_int(30, 60) : $stock];
        }
        if (1 === random_int(1, 12)) {
            $items[] = ['sku' => 'ER-KONA-250', 'quantity' => random_int(1, 6)];
        }

        $json = json_encode(['warehouse' => 'Northdock Lyon', 'counted_at' => date('c'), 'items' => $items], \JSON_THROW_ON_ERROR);
        if (1 === random_int(1, 40)) {
            $json = substr($json, 0, (int) (\strlen($json) / 2));
        }
        $name = 'stock/stock-'.date('Ymd-His').'.json';
        $this->warehouse->write($name, $json);

        return $name.' uploaded';
    }

    /**
     * Verdant Imports mails its green coffee offers as a CSV. One in thirty comes with commas instead of
     * semicolons (rejected by the import), and the mailbox also gets spam, which the source filters out.
     */
    private function greenOffer(): string
    {
        $separator = 1 === random_int(1, 30) ? ',' : ';';
        $csv = implode($separator, ['lot', 'origin', 'price_per_kg'])."\n";
        $origins = Catalog::origins();
        for ($i = 0, $n = random_int(3, 10); $i < $n; ++$i) {
            $csv .= implode($separator, [\sprintf('VI-26-%04d', random_int(100, 999)), $origins[array_rand($origins)], \sprintf('%.2f', random_int(520, 1480) / 100)])."\n";
        }

        $from = 1 === random_int(1, 5) ? 'promo@spam.example' : 'offers@verdant.example';
        $email = new Email()
            ->from($from)
            ->to('green@ember.test')
            ->subject('Green coffee offer '.date('Y-m-d H:i'))
            ->text("Hello Ember team,\n\nHere are the lots we can ship this month. Samples on request.\n\nVerdant Imports\n")
            ->attach($csv, 'offer-'.date('Ymd-Hi').'.csv', 'text/csv');
        Transport::fromDsn($this->smtpDsn)->send($email);

        return 'offer mailed from '.$from;
    }
}
