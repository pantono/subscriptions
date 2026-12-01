<?php

namespace Pantono\Subscriptions\Tests;

use Pantono\Database\Adapter\Db;
use Pantono\Core\Events\EventHelper;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Payments;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Pantono\Subscriptions\Model\SubscriptionType;
use Pantono\Subscriptions\Repository\SubscriptionsRepository;
use Pantono\Subscriptions\Subscriptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once __DIR__ . '/TestDatabase.php';

class SubscriptionPlanChangeTest extends TestCase
{
    public function testScheduledDowngradeAppliesBeforeFreeRenewal(): void
    {
        [$service, $connection, $subscription, $target] = $this->service();
        $service->changeType($subscription, $target, null, new \DateTimeImmutable('2026-01-01'));
        self::assertSame(1, (int)$connection->fetchOne('SELECT type_id FROM subscription'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-01-31 12:00:00'));
        $row = $connection->fetchAssociative('SELECT * FROM subscription');
        self::assertSame(2, (int)$row['type_id']);
        self::assertSame(0, (int)$row['price_in_pence']);
        self::assertNull($row['scheduled_type_id']);
        self::assertSame('2026-02-28 12:00:00', $row['next_billing_date']);
        self::assertSame(0, (int)$connection->fetchOne('SELECT price_in_pence FROM subscription_period'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-01-31 12:00:00'));
        self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM subscription_period'));
    }

    public function testCancelledChangeKeepsOriginalPlanAtRenewal(): void
    {
        [$service, $connection, $subscription, $target] = $this->service();
        $connection->update('subscription', ['next_billing_date' => '2099-01-31 12:00:00'], ['id' => 1]);
        $subscription->setNextBillingDate(new \DateTimeImmutable('2099-01-31 12:00:00'));
        $service->changeType($subscription, $target, null, new \DateTimeImmutable('2098-01-01'));
        $service->cancelScheduledChange($subscription);
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2099-01-31 12:00:00'));
        $row = $connection->fetchAssociative('SELECT * FROM subscription');
        self::assertSame(1, (int)$row['type_id']);
        self::assertSame(100, (int)$row['price_in_pence']);
        self::assertNull($row['scheduled_type_id']);
        self::assertSame(100, (int)$connection->fetchOne('SELECT price_in_pence FROM subscription_period'));
        self::assertSame(2, (int)$row['status_id']);
    }

    private function service(): array
    {
        $db = TestDatabase::create();
        $connection = $db->getDoctrineConnection();
        $connection->insert('subscription_type', ['id' => 2, 'name' => 'Free', 'description' => '', 'allow_customer' => 1, 'allow_company' => 1, 'price_in_pence' => 0, 'active' => 1, 'billing_interval_unit' => 'month', 'billing_interval_count' => 1, 'metadata' => '{}']);
        $types = [];
        foreach ([1 => 100, 2 => 0] as $id => $price) {
            $type = new SubscriptionType();
            $type->setId($id); $type->setName('Plan'); $type->setActive(true); $type->setPriceInPence($price);
            $type->setBillingIntervalUnit('month'); $type->setBillingIntervalCount(1);
            $types[$id] = $type;
        }
        $repository = new SubscriptionsRepository($db);
        $hydrate = static function (string $class, array $row) use ($types): Subscription {
            $subscription = new Subscription();
            $subscription->setId((int)$row['id']);
            $subscription->setType($types[(int)$row['type_id']]);
            $subscription->setStartDate(new \DateTimeImmutable($row['start_date']));
            $subscription->setNextBillingDate(new \DateTimeImmutable($row['next_billing_date']));
            $subscription->setPriceInPence((int)$row['price_in_pence']);
            return $subscription;
        };
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('hydrate')->willReturnCallback($hydrate);
        $hydrator->method('lookupRecord')->willReturnCallback(static function (string $class, int $id) use ($types, $repository, $hydrate): ?object {
            if ($class === SubscriptionType::class) { return $types[$id] ?? null; }
            if ($class === SubscriptionStatus::class) { $status = new SubscriptionStatus(); $status->setId($id); return $status; }
            return $hydrate($class, $repository->lookupRecord($class, $id));
        });
        return [new Subscriptions($repository, $hydrator, new EventHelper(new EventDispatcher()), $this->createStub(Payments::class)), $connection, $hydrate(Subscription::class, $repository->lookupRecord(Subscription::class, 1)), $types[2]];
    }
    public function testSchedulingCancellationAndBoundaryGuards(): void
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, status_id INTEGER, type_id INTEGER, price_in_pence INTEGER, next_billing_date TEXT, end_date TEXT, cancel_at_period_end INTEGER, scheduled_type_id INTEGER, scheduled_change_at TEXT, date_updated TEXT)');
        $connection->insert('subscription', ['id' => 1, 'status_id' => 1, 'type_id' => 1, 'price_in_pence' => 100, 'next_billing_date' => '2027-01-01 00:00:00', 'cancel_at_period_end' => 0]);
        $repo = new SubscriptionsRepository($db);
        $date = new \DateTimeImmutable('2027-01-01');
        $before = new \DateTimeImmutable('2026-12-01');
        self::assertTrue($repo->setScheduledChange(1, 2, 1, 100, $date, $before));
        self::assertFalse($repo->clearScheduledChange(1, $date));
        self::assertTrue($repo->clearScheduledChange(1, $before));
        self::assertFalse($repo->clearScheduledChange(1, $before));
        self::assertFalse($repo->setScheduledChange(1, 2, 1, 100, $date, $date));
        self::assertFalse($repo->setScheduledChange(1, 2, 1, 99, $date, $before));
        $connection->update('subscription', ['cancel_at_period_end' => 1], ['id' => 1]);
        self::assertFalse($repo->setScheduledChange(1, 2, 1, 100, $date, $before));
    }
}
