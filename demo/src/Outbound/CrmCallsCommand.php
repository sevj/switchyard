<?php

declare(strict_types=1);

namespace Switchyard\Demo\Outbound;

use Headway\Attribute\AsSchedulableCommand;
use Signalbox\Error\PartnerCallFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls the fake CRM through its Signalbox client, as a host's own client would, and prints what the
 * caller sees: the answer, or the failure in the partner's words.
 */
#[AsCommand('demo:crm-calls', 'Call the fake CRM through its Signalbox client')]
#[AsSchedulableCommand('Call the fake CRM', ['calls' => ['label' => 'Calls', 'type' => 'integer', 'default' => 12]], 'Sends a few calls to the fake CRM, some refused, through Signalbox.')]
final readonly class CrmCallsCommand
{
    public function __construct(private HttpClientInterface $crmClient)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Number of calls')] int $calls = 12,
        #[Option('Pause between calls, in milliseconds')] int $pause = 200,
    ): int {
        $emails = ['jean.dupont@exemple.fr', 'marie.martin@exemple.fr', 'jean.dupont@exemple', 'contact@@mail.example', 'paul@exemple.fr'];

        for ($i = 1; $i <= $calls; ++$i) {
            try {
                if (0 === $i % 3) {
                    $data = $this->crmClient->request('GET', 'contacts/'.random_int(1000, 9999))->toArray();
                    $io->writeln(\sprintf('%2d  GET   ok  %s', $i, $data['Email'] ?? '?'));
                } else {
                    $email = $emails[array_rand($emails)];
                    $response = $this->crmClient->request('POST', 'contacts', ['json' => ['Email' => $email]]);
                    $data = $response->toArray();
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
