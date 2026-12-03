<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Headway\Attribute\AsSchedulableCommand;
use Signalbox\Error\PartnerCallFailed;
use Switchyard\Contracts\Link\Attribute\Link;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sends the shop's new customers to Loopline, the CRM, through its Signalbox client, and looks up the
 * loyalty tier of returning ones, as a host's own client would. Prints what the caller sees: the answer,
 * or the failure in the partner's words. Some sign-up forms let a mistyped address through, which
 * Loopline refuses.
 */
#[Link(to: 'signalbox:client:loopline')]
#[AsCommand('demo:crm-sync', 'Send the new customers to Loopline, the CRM, through its Signalbox client')]
#[AsSchedulableCommand('Sync customers to the CRM', ['calls' => ['label' => 'Calls', 'type' => 'integer', 'default' => 12]], 'Sends the new customers to Loopline and reads loyalty tiers, through Signalbox; some addresses are refused.')]
final readonly class CrmSyncCommand
{
    private const array CUSTOMERS = [
        'lena.fischer@example.com',
        'tom.okafor@example.net',
        'ines.moreau@example.org',
        'sam.rivera@example.com',
        'yuki.tan@example.net',
    ];

    /** Now and then (one sign-up in 40), a mistyped address that Loopline refuses. */
    private const array MISTYPED = [
        'priya.nair@example',
        'marco..bianchi@example.com',
    ];

    public function __construct(private HttpClientInterface $looplineClient)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Number of calls')] int $calls = 12,
        #[Option('Pause between calls, in milliseconds')] int $pause = 200,
    ): int {
        $contacts = [];
        for ($i = 1; $i <= $calls; ++$i) {
            try {
                if (0 === $i % 3 && [] !== $contacts) {
                    $data = $this->looplineClient->request('GET', 'contacts/'.$contacts[array_rand($contacts)])->toArray();
                    $io->writeln(\sprintf('%2d  GET   ok  %s (%s)', $i, $data['Email'] ?? '?', $data['LoyaltyTier'] ?? '?'));
                } else {
                    $email = 1 === random_int(1, 40) ? self::MISTYPED[array_rand(self::MISTYPED)] : self::CUSTOMERS[array_rand(self::CUSTOMERS)];
                    $data = $this->looplineClient->request('POST', 'contacts', ['json' => ['Email' => $email, 'Source' => 'ember-shop', 'Orders' => random_int(1, 40)]])->toArray();
                    $contacts[] = $data['id'];
                    $io->writeln(\sprintf('%2d  POST  ok  %s → %s', $i, $email, $data['id'] ?? '?'));
                }
            } catch (PartnerCallFailed $e) {
                $io->writeln(\sprintf('%2d  <comment>%s</comment>  %s  [attempts %d, %s]', $i, $e->category->value, $e->getMessage(), $e->attempts, $e::class));
            }
            usleep($pause * 1000);
        }

        return Command::SUCCESS;
    }
}
