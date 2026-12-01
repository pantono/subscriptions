<?php

namespace Pantono\Subscriptions\Tests;

use Pantono\Core\Events\EventHelper;
use Pantono\Customers\Model\Company;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Payments;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Pantono\Subscriptions\Model\SubscriptionType;
use Pantono\Subscriptions\Repository\SubscriptionsRepository;
use Pantono\Subscriptions\Subscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class SubscriptionTransactionTest extends TestCase
{
    #[DataProvider('transactionOutcomes')]
    public function testPendingSubscriptionSaveJoinsEnclosingTransaction(bool $commit): void
    {
        $db = $this->database();
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE company (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY AUTOINCREMENT, date_created TEXT, date_updated TEXT, status_id INTEGER, type_id INTEGER, customer_id INTEGER, company_id INTEGER, start_date TEXT, end_date TEXT, price_in_pence INTEGER, payment_method_id INTEGER, next_billing_date TEXT, cancel_at_period_end BOOLEAN, cancellation_reason TEXT, idempotency_key TEXT, scheduled_type_id INTEGER, scheduled_change_at TEXT, failed_attempts INTEGER, next_retry_at TEXT)');
        $payments = $this->createMock(Payments::class);
        $payments->expects(self::never())->method('getProviderController');
        $service = new Subscriptions(new SubscriptionsRepository($db), $this->createStub(Hydrator::class), new EventHelper(new EventDispatcher()), $payments);
        $type = new SubscriptionType();
        $type->setId(1);
        $type->setAllowCompany(true);
        $type->setBillingIntervalUnit('month');
        $type->setBillingIntervalCount(1);
        $status = new SubscriptionStatus();
        $status->setId(Subscriptions::STATUS_PENDING);
        $company = new Company();
        $company->setId(1);
        $subscription = new Subscription();
        $subscription->setType($type);
        $subscription->setStatus($status);
        $subscription->setCompany($company);
        $subscription->setStartDate(new \DateTimeImmutable('2026-01-01'));
        $subscription->setNextBillingDate(new \DateTimeImmutable('2026-01-01'));
        $subscription->setPriceInPence(100);

        $connection->beginTransaction();
        try {
            $connection->insert('company', ['id' => 1]);
            $service->saveSubscription($subscription);
            self::assertTrue($connection->isTransactionActive());
            self::assertNotNull($subscription->getId());
            self::assertSame(1, (int)$connection->fetchOne('SELECT COUNT(*) FROM subscription WHERE company_id = 1 AND status_id = 5'));
            if ($commit) {
                $connection->commit();
            } else {
                $connection->rollBack();
            }
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
        self::assertSame($commit ? 1 : 0, (int)$connection->fetchOne('SELECT COUNT(*) FROM company'));
        self::assertSame($commit ? 1 : 0, (int)$connection->fetchOne('SELECT COUNT(*) FROM subscription'));
    }

    public static function transactionOutcomes(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('paymentOperations')]
    public function testPaymentOperationsRejectEnclosingTransactions(string $operation): void
    {
        $db = $this->database();
        $service = new Subscriptions(new SubscriptionsRepository($db), $this->createStub(Hydrator::class), new EventHelper(new EventDispatcher()), $this->createStub(Payments::class));
        $connection = $db->getDoctrineConnection();
        $connection->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            match ($operation) {
                'start' => $service->start(new SubscriptionType(), new Company(), null),
                'billing' => $service->processNewSubscriptionPeriods(),
                'payment method' => $service->updatePaymentMethod(new Subscription(), new PaymentMandate()),
            };
        } finally {
            $connection->rollBack();
        }
    }

    public static function paymentOperations(): array
    {
        return [['start'], ['billing'], ['payment method']];
    }

    private function database(): Db
    {
        return new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
    }
}