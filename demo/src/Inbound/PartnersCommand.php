<?php

declare(strict_types=1);

namespace Switchyard\Demo\Inbound;

use AsyncAws\S3\S3Client;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Plays the partners that send things to the demo: what Tollbooth inbound receives.
 */
#[AsCommand('demo:partners', 'Play the partners: payment webhooks, carrier acknowledgements, stock feeds, price lists by mail')]
final class PartnersCommand
{
    public const string BUCKET = 'supplier-feed';

    private ?string $lastEvent = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly FilesystemOperator $carrier,
        private readonly FilesystemOperator $supplier,
        private readonly S3Client $s3,
        private readonly string $webhookUrl,
        private readonly string $webhookSecret,
        private readonly string $smtpDsn,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Create the supplier\'s bucket, then stop')] bool $setup = false,
        #[Option('One round, then stop')] bool $once = false,
        #[Option('Seconds between two rounds')] int $every = 20,
    ): int {
        if ($setup) {
            if (!$this->s3->bucketExists(['Bucket' => self::BUCKET])->isSuccess()) {
                $this->s3->createBucket(['Bucket' => self::BUCKET]);
            }
            $io->success('The supplier\'s bucket is ready.');

            return Command::SUCCESS;
        }

        for ($round = 0; ; ++$round) {
            foreach ([
                'payment' => fn (): string => $this->payment(),
                'carrier' => fn (): string => $this->carrierAcks(),
                'stock' => fn (): string => 0 === $round % 6 ? $this->stockFeed() : '',
                'prices' => fn (): string => 0 === $round % 15 ? $this->priceList() : '',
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

    private function payment(): string
    {
        $roll = random_int(1, 100);
        if ($roll <= 10 && null !== $this->lastEvent) {
            $body = $this->lastEvent;
            $kind = 'delivered again';
        } else {
            $order = $roll <= 20 ? 'X'.random_int(100, 999) : (string) random_int(10000, 99999);
            $body = json_encode([
                'id' => 'evt_'.bin2hex(random_bytes(6)),
                'type' => random_int(1, 6) > 1 ? 'payment.succeeded' : 'payment.failed',
                'data' => ['order' => $order, 'amount' => random_int(500, 25000)],
            ], \JSON_THROW_ON_ERROR);
            $this->lastEvent = $body;
            $kind = 'sent';
        }

        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, $roll >= 100 ? 'rotated-secret' : $this->webhookSecret);
        $response = $this->http->request('POST', $this->webhookUrl, [
            'headers' => ['Content-Type' => 'application/json', 'Pay-Signature' => \sprintf('t=%d,v1=%s', $timestamp, $signature)],
            'body' => $body,
        ]);

        return \sprintf('event %s, answered %d', $kind, $response->getStatusCode());
    }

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
                $reasons = ['unknown sku', 'address incomplete', 'over the weight limit'];
                $lines[] = explode(';', $order)[0].';'.(random_int(1, 20) > 1 ? 'accepted;' : 'refused;'.$reasons[array_rand($reasons)]);
            }
            $content = random_int(1, 20) > 1 ? implode("\n", $lines)."\n" : "garbled\x00export\n";
            $this->carrier->write($ack.'.part', $content);
            $this->carrier->move($ack.'.part', $ack);
            $acked[] = $name;
        }

        return [] === $acked ? '' : 'acknowledged '.implode(', ', $acked);
    }

    private function stockFeed(): string
    {
        $items = [];
        for ($i = 0, $n = random_int(5, 30); $i < $n; ++$i) {
            $items[] = ['sku' => \sprintf('AB-%04d', random_int(1, 9999)), 'quantity' => random_int(0, 500)];
        }
        $json = json_encode(['exported_at' => date('c'), 'items' => $items], \JSON_THROW_ON_ERROR);
        if (1 === random_int(1, 8)) {
            $json = substr($json, 0, (int) (\strlen($json) / 2));
        }
        $name = 'feed/stock-'.date('Ymd-His').'.json';
        $this->supplier->write($name, $json);

        return $name.' uploaded';
    }

    private function priceList(): string
    {
        $csv = "sku;price\n";
        for ($i = 0, $n = random_int(3, 12); $i < $n; ++$i) {
            $csv .= \sprintf("AB-%04d;%.2f\n", random_int(1, 9999), random_int(100, 9999) / 100);
        }
        $from = 1 === random_int(1, 5) ? 'promo@spam.example' : 'sales@supplier.example';
        $email = new Email()
            ->from($from)
            ->to('prices@us.test')
            ->subject('Price list '.date('Y-m-d H:i'))
            ->text("Hello,\n\nPlease find our new prices attached.\n")
            ->attach($csv, 'prices-'.date('Ymd-Hi').'.csv', 'text/csv');
        Transport::fromDsn($this->smtpDsn)->send($email);

        return 'mail sent from '.$from;
    }
}
