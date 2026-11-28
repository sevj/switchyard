<?php

declare(strict_types=1);

namespace Switchyard\Demo\Command;

use Doctrine\DBAL\Connection;
use Fluxx\User\UserManager;
use Switchyard\Demo\Store;
use Switchyard\Kit\User\AccessLevel;
use Switchyard\Kit\User\UserManager as SuiteUsers;
use Switchyard\Kit\User\UserStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tollbooth\Monitoring\Doctrine\DoctrineCallStorage;

/**
 * Prepares the database, as a host would on install. Safe to run again: it only creates what is
 * missing, so the init service runs it on every start.
 */
#[AsCommand('demo:setup', 'Create the Fluxx, Tollbooth and demo tables, the catalog and the demo users when they are missing')]
final readonly class SetupCommand
{
    public const string ADMIN_EMAIL = 'admin@demo.test';
    public const string ADMIN_PASSWORD = 'switchyard';
    public const string VIEWER_EMAIL = 'viewer@demo.test';

    public function __construct(
        private Connection $db,
        private Store $store,
        private DoctrineCallStorage $monitoring,
        private UserManager $users,
        private UserStore $suiteStore,
        private SuiteUsers $suiteUsers,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->db->createSchemaManager()->tablesExist(['fluxx_workflow_run'])) {
            $this->db->executeStatement((string) file_get_contents(\dirname(__DIR__, 2).'/vendor/sevj/fluxx/migrations/schema-postgresql.sql'));
            $io->writeln('Fluxx tables created from its reference schema.');
        }

        $this->monitoring->setup();
        $this->store->createTables();
        $products = $this->store->seedCatalog();

        if ($products > 0) {
            $io->writeln(\sprintf('Catalog filled with %d products.', $products));
        }

        foreach ([[self::ADMIN_EMAIL, ['ROLE_ADMIN'], 'Demo admin'], [self::VIEWER_EMAIL, ['ROLE_FLUXX_USER'], 'Demo viewer']] as [$email, $roles, $name]) {
            if (0 === (int) $this->db->fetchOne('SELECT COUNT(*) FROM fluxx_user WHERE email = ?', [$email])) {
                $this->users->create($email, self::ADMIN_PASSWORD, ['ROLE_USER', ...$roles], $name);
                $io->writeln(\sprintf('User %s created.', $email));
            }
        }

        // The suite's users log in everywhere; Fluxx keeps its own until its compatibility minor.
        if ([] !== $this->suiteStore->setup()) {
            $io->writeln('Suite user table created.');
        }

        $viewer = ['fluxx' => AccessLevel::Viewer, 'tollbooth' => AccessLevel::Viewer, 'headway' => AccessLevel::Viewer];

        foreach ([[self::ADMIN_EMAIL, 'Demo admin', true, []], [self::VIEWER_EMAIL, 'Demo viewer', false, $viewer]] as [$email, $name, $admin, $access]) {
            $user = $this->suiteStore->findByEmail($email);

            if (null === $user) {
                $this->suiteUsers->create($email, self::ADMIN_PASSWORD, $name, $admin, $access);
                $io->writeln(\sprintf('Suite user %s created.', $email));
            } elseif ($user->suiteAdmin !== $admin || $user->access != $access) {
                // The demo's users keep the access this command gives them.
                $this->suiteUsers->update($user, $user->displayName, $admin, $access, true);
                $io->writeln(\sprintf('Suite user %s: access reset.', $email));
            }
        }

        $io->success('Demo ready: http://localhost:8090, log in as '.self::ADMIN_EMAIL.' / '.self::ADMIN_PASSWORD.'.');

        return Command::SUCCESS;
    }
}
