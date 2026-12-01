<?php

namespace Pantono\Subscriptions\Tests;

use Pantono\Core\Events\EventHelper;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Payments;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Pantono\Subscriptions\Model\SubscriptionType;
use Pantono\Subscriptions\Repository\SubscriptionsRepository;
use Pantono\Subscriptions\Subscriptions;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

class SubscriptionCancellationTest extends TestCase
{
    public function testCancellationEventsFollowCommittedStatusChanges(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(\Pantono\Subscriptions\Event\SubscriptionStatusChangedEvent::class, function ($event) use (&$events, &$db): void {
            self::assertFalse($db->getDoctrineConnection()->isTransactionActive());
            self::assertSame($event->getToStatus()->getId(), (int)$db->getDoctrineConnection()->fetchOne('SELECT status_id FROM subscription'));
            $events[] = [$event->getFromStatus()?->getId(), $event->getToStatus()->getId()];
        });
        [$service, , $db, $subscription] = $this->setupService($dispatcher);
        $service->cancelAtPeriodEnd($subscription);
        self::assertSame([], $events);
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2099-02-01'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2099-02-01'));
        self::assertSame([[1, 3]], $events);

        $events = [];
        [$service, , $db, $subscription] = $this->setupService($dispatcher);
        $service->cancelNow($subscription, 'request');
        self::assertSame([[1, 3]], $events);
    }
    public function testCancellationQueriesDoNotCompareBooleansWithNumbers(): void
    {
        $source = file_get_contents((new \ReflectionClass(SubscriptionsRepository::class))->getFileName());
        self::assertIsString($source);
        self::assertDoesNotMatchRegularExpression('/\bcancel_at_period_end\s*=\s*[01]\b/i', $source);
    }

    public function testScheduledCancellationPreventsClaimAndFinishesAtBoundary(): void
    {
        [$service, $repository, $db, $subscription] = $this->setupService();
        $service->cancelAtPeriodEnd($subscription);
        $connection = $db->getDoctrineConnection();
        $connection->insert('subscription_period', ['subscription_id' => 1, 'start_date' => '2099-02-01 00:00:00', 'end_date' => '2099-03-01 00:00:00', 'price_in_pence' => 100]);
        self::assertFalse($repository->claimPeriodPayment((int)$connection->lastInsertId(), 1, new \DateTimeImmutable('2099-02-01')));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2099-02-01'));
        self::assertSame(3, (int)$connection->fetchOne('SELECT status_id FROM subscription'));
        self::assertSame('2099-02-01 00:00:00', $connection->fetchOne('SELECT end_date FROM subscription'));
        self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM subscription_period'));
    }

    public function testResumeAllowsFreeRenewalAndImmediateCancellationStoresReason(): void
    {
        [$service, , $db, $subscription] = $this->setupService();
        $service->cancelAtPeriodEnd($subscription);
        $service->resume($subscription);
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2099-02-01'));
        $connection = $db->getDoctrineConnection();
        self::assertSame('2099-03-01 00:00:00', $connection->fetchOne('SELECT next_billing_date FROM subscription'));
        $service->cancelNow($subscription, 'Staff request');
        self::assertSame(3, (int)$connection->fetchOne('SELECT status_id FROM subscription'));
        self::assertSame('Staff request', $connection->fetchOne('SELECT cancellation_reason FROM subscription'));
        self::assertFalse($subscription->isCancelAtPeriodEnd());
    }

    public function testStaleRenewalAndLateResumeCannotUndoCancellation(): void
    {
        [$service, $repository, $db, $subscription] = $this->setupService();
        $service->cancelAtPeriodEnd($subscription);
        $status = new SubscriptionStatus();
        $status->setId(1);
        $subscription->setStatus($status);
        $subscription->setDateUpdated(new \DateTimeImmutable('2099-02-01'));
        $subscription->setNextBillingDate(new \DateTimeImmutable('2099-03-01'));
        self::assertFalse($repository->saveRenewalSubscription($subscription, new \DateTimeImmutable('2099-02-01')));
        self::assertFalse($repository->setCancellation(1, false, null, new \DateTimeImmutable('2099-02-01')));
        self::assertTrue($repository->finishScheduledCancellation(1, new \DateTimeImmutable('2099-02-01'), new \DateTimeImmutable('2099-02-01')));
        self::assertFalse($repository->finishScheduledCancellation(1, new \DateTimeImmutable('2099-02-01'), new \DateTimeImmutable('2099-02-01')));
        self::assertSame(3, (int)$db->getDoctrineConnection()->fetchOne('SELECT status_id FROM subscription'));
    }

    private function setupService(?EventDispatcher $dispatcher = null): array
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void
            {
                $this->getDoctrineConnection()->executeStatement('PRAGMA foreign_keys = ' . ($enabled ? 'ON' : 'OFF'));
            }
        };
        $connection = $db->getDoctrineConnection();
        foreach (['customer', 'company', 'payment_mandate', 'payment'] as $table) {
            $connection->executeStatement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
        }
        require_once __DIR__ . '/../../migrations/20170300100001_subscriptions_migration.php';
        require_once __DIR__ . '/../../migrations/20261201130000_subscription_cancellation.php';
        require_once __DIR__ . '/../../migrations/20261201150000_subscription_scheduled_change.php';
        require_once __DIR__ . '/../../migrations/20261201160000_subscription_payment_retry.php';
        $adapter = new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $connection->getNativeConnection()], null, new NullOutput());
        $initial = new \SubscriptionsMigration('test', 20170300100001);
        $initial->setAdapter($adapter);
        $initial->change();
        $migration = new \SubscriptionCancellation('test', 20261201130000);
        $migration->setAdapter($adapter);
        $migration->change();
        $migration = new \SubscriptionScheduledChange('test', 20261201150000);
        $migration->setAdapter($adapter);
        $migration->change();
        $migration = new \SubscriptionPaymentRetry('test', 20261201160000);
        $migration->setAdapter($adapter);
        $migration->up();
        $connection->insert('subscription_type', ['id' => 1, 'name' => 'Plan', 'description' => '', 'allow_customer' => 1, 'allow_company' => 1, 'price_in_pence' => 0, 'active' => 1, 'billing_interval_unit' => 'month', 'billing_interval_count' => 1, 'metadata' => '{}']);
        $connection->insert('subscription', ['id' => 1, 'date_created' => '2099-01-01 00:00:00', 'date_updated' => '2099-01-01 00:00:00', 'status_id' => 1, 'type_id' => 1, 'start_date' => '2099-01-01 00:00:00', 'price_in_pence' => 0, 'next_billing_date' => '2099-02-01 00:00:00']);
        $type = new SubscriptionType();
        $type->setId(1);
        $type->setBillingIntervalUnit('month');
        $type->setBillingIntervalCount(1);
        $subscription = new Subscription();
        $subscription->setId(1);
        $subscription->setType($type);
        $subscription->setStartDate(new \DateTimeImmutable('2099-01-01'));
        $subscription->setNextBillingDate(new \DateTimeImmutable('2099-02-01'));
        $subscription->setPriceInPence(0);
        $repository = new SubscriptionsRepository($db);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrate = static function (string $class, array $row) use ($subscription): object {
            $model = clone $subscription;
            $status = new SubscriptionStatus();
            $status->setId((int)$row['status_id']);
            $model->setStatus($status);
            $model->setCancelAtPeriodEnd((bool)$row['cancel_at_period_end']);
            $model->setNextBillingDate(new \DateTimeImmutable($row['next_billing_date']));
            return $model;
        };
        $hydrator->method('hydrate')->willReturnCallback($hydrate);
        $hydrator->method('lookupRecord')->willReturnCallback(static function (string $class, int $id) use ($repository, $hydrate): ?object {
            if ($class === SubscriptionStatus::class) {
                $status = new SubscriptionStatus();
                $status->setId($id);
                return $status;
            }
            return $hydrate($class, $repository->lookupRecord($class, $id));
        });
        return [new Subscriptions($repository, $hydrator, new EventHelper($dispatcher ?? new EventDispatcher()), $this->createStub(Payments::class)), $repository, $db, $subscription];
    }
}