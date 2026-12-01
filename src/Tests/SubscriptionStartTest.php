<?php

namespace Pantono\Subscriptions\Tests;

use Pantono\Core\Events\EventHelper;
use Pantono\Customers\Model\Customer;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Model\PaymentMandateStatus;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Subscriptions\Event\SubscriptionPaymentTakenEvent;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\AbstractProvider;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Pantono\Subscriptions\Model\SubscriptionType;
use Pantono\Subscriptions\Repository\SubscriptionsRepository;
use Pantono\Subscriptions\Subscriptions;
use Phinx\Db\Adapter\SQLiteAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;

class SubscriptionStartTest extends TestCase
{
    public function testGatewayErrorOnStartupIsUnknownAndNotRetried(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())->method('chargeMandate')->willThrowException(new \Pantono\Payments\Exception\ChargeFailedException('timeout', \Pantono\Payments\Exception\ChargeFailureReason::GATEWAY_ERROR));
        $payments = $this->createStub(Payments::class);
        $payments->method('getProviderController')->willReturn($provider);
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(\Pantono\Subscriptions\Event\SubscriptionPaymentFailedEvent::class, function ($event) use (&$events): void { $events[] = $event; });
        [$service, $db, $type, $customer] = $this->setupStart(100, $payments, $dispatcher);
        $mandate = new PaymentMandate();
        $mandate->setId(1); $mandate->setCustomer($customer); $mandate->setPaymentGateway(new PaymentGateway());
        $status = new PaymentMandateStatus(); $status->setActive(true); $mandate->setStatus($status);
        try {
            $service->start($type, $customer, $mandate, new \DateTimeImmutable('2026-01-31'), 'gateway');
            self::fail('Expected gateway error');
        } catch (\Pantono\Payments\Exception\ChargeFailedException $e) {
            self::assertSame('timeout', $e->getMessage());
        }
        $service->start($type, $customer, $mandate, null, 'gateway');
        $connection = $db->getDoctrineConnection();
        self::assertSame([], $events);
        self::assertSame(1, (int)$connection->fetchOne('SELECT needs_reconciliation FROM subscription_period'));
        self::assertSame(0, (int)$connection->fetchOne('SELECT failed_attempts FROM subscription'));
        self::assertNull($connection->fetchOne('SELECT next_retry_at FROM subscription'));
    }
    public function testDeclinedStartupSchedulesRetryAndRethrows(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())->method('chargeMandate')->willThrowException(new \Pantono\Payments\Exception\ChargeFailedException('Declined', \Pantono\Payments\Exception\ChargeFailureReason::DECLINED));
        $payments = $this->createStub(Payments::class);
        $payments->method('getProviderController')->willReturn($provider);
        [$service, $db, $type, $customer] = $this->setupStart(100, $payments);
        $mandate = new PaymentMandate();
        $mandate->setId(1); $mandate->setCustomer($customer); $mandate->setPaymentGateway(new PaymentGateway());
        $status = new PaymentMandateStatus(); $status->setActive(true); $mandate->setStatus($status);
        try {
            $service->start($type, $customer, $mandate, new \DateTimeImmutable('2026-01-31'), 'declined');
            self::fail('Expected decline');
        } catch (\Pantono\Payments\Exception\ChargeFailedException $e) {
            self::assertSame('Declined', $e->getMessage());
        }
        $connection = $db->getDoctrineConnection();
        self::assertSame(2, (int)$connection->fetchOne('SELECT status_id FROM subscription'));
        self::assertSame('2026-02-01 00:00:00', $connection->fetchOne('SELECT next_retry_at FROM subscription'));
        self::assertSame('Declined', $connection->fetchOne('SELECT payment_error FROM subscription_period'));
        self::assertSame(0, (int)$connection->fetchOne('SELECT needs_reconciliation FROM subscription_period'));
    }
    public function testCompletedPaymentActivatesAndEmitsEvent(): void
    {
        $status = new PaymentStatus();
        $status->setCompleted(true);
        $payment = new Payment();
        $payment->setId(1); $payment->setAmount(100); $payment->setStatus($status);
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())->method('chargeMandate')->willReturn($payment);
        $payments = $this->createStub(Payments::class);
        $payments->method('getProviderController')->willReturn($provider);
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(SubscriptionPaymentTakenEvent::class, static function ($event) use (&$events): void { $events[] = $event; });
        [$service, $db, $type, $customer] = $this->setupStart(100, $payments, $dispatcher);
        $db->getDoctrineConnection()->insert('payment', ['id' => 1]);
        $mandate = new PaymentMandate(); $mandate->setId(1); $mandate->setCustomer($customer); $mandate->setPaymentGateway(new PaymentGateway());
        $mandateStatus = new PaymentMandateStatus(); $mandateStatus->setActive(true); $mandate->setStatus($mandateStatus);
        $subscription = $service->start($type, $customer, $mandate, new \DateTimeImmutable('2026-01-31'), 'success');
        self::assertSame(1, $subscription->getStatus()->getId());
        self::assertSame('2026-02-28', $subscription->getNextBillingDate()->format('Y-m-d'));
        self::assertCount(1, $events);
        self::assertSame($payment, $events[0]->getPayment());
        self::assertSame($subscription->getId(), $service->start($type, $customer, $mandate, null, 'success')->getId());
    }
    public function testFreeStartAndDuplicate(): void
    {
        [$service, $db, $type, $customer] = $this->setupStart(0);
        $first = $service->start($type, $customer, null, new \DateTimeImmutable('2026-01-31'), 'free');
        self::assertSame(Subscriptions::STATUS_ACTIVE, $first->getStatus()->getId());
        self::assertSame('2026-02-28', $first->getNextBillingDate()->format('Y-m-d'));
        self::assertSame($first->getId(), $service->start($type, $customer, null, null, 'free')->getId());
        self::assertSame(1, (int)$db->getDoctrineConnection()->fetchOne('SELECT COUNT(*) FROM subscription'));
    }

    public function testUnknownOutcomeIsNotDispatchedTwice(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())->method('chargeMandate')->willThrowException(new \RuntimeException('timeout'));
        $payments = $this->createStub(Payments::class);
        $payments->method('getProviderController')->willReturn($provider);
        [$service, $db, $type, $customer] = $this->setupStart(100, $payments);
        $mandate = new PaymentMandate();
        $mandate->setId(1);
        $mandate->setCustomer($customer);
        $mandate->setPaymentGateway(new PaymentGateway());
        $status = new PaymentMandateStatus();
        $status->setActive(true);
        $mandate->setStatus($status);
        try {
            $service->start($type, $customer, $mandate, new \DateTimeImmutable('2026-01-31'), 'paid');
            self::fail('Expected timeout');
        } catch (\RuntimeException $e) {
            self::assertSame('timeout', $e->getMessage());
        }
        $subscription = $service->start($type, $customer, $mandate, null, 'paid');
        self::assertSame(5, $subscription->getStatus()->getId());
        $row = $db->getDoctrineConnection()->fetchAssociative('SELECT * FROM subscription_period');
        self::assertNotNull($row['date_last_attempted']);
        self::assertStringContainsString('reconciliation', $row['payment_error']);
    }

    private function setupStart(int $price, ?Payments $payments = null, ?EventDispatcher $dispatcher = null): array
    {
        $db = new class('pdo-sqlite:///:memory:') extends Db {
            public function foreignKeyChecks(bool $enabled): void {}
        };
        $connection = $db->getDoctrineConnection();
        foreach (['customer', 'company', 'payment_mandate', 'payment'] as $table) {
            $connection->executeStatement('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY)');
        }
        require_once __DIR__ . '/../../migrations/20170300100001_subscriptions_migration.php';
        require_once __DIR__ . '/../../migrations/20261201130000_subscription_cancellation.php';
        require_once __DIR__ . '/../../migrations/20261201140000_subscription_start.php';
        require_once __DIR__ . '/../../migrations/20261201150000_subscription_scheduled_change.php';
        require_once __DIR__ . '/../../migrations/20261201160000_subscription_payment_retry.php';
        $adapter = new SQLiteAdapter(['adapter' => 'sqlite', 'connection' => $connection->getNativeConnection()], null, new NullOutput());
        foreach ([new \SubscriptionsMigration('test', 20170300100001), new \SubscriptionCancellation('test', 20261201130000), new \SubscriptionStart('test', 20261201140000), new \SubscriptionScheduledChange('test', 20261201150000)] as $migration) {
            $migration->setAdapter($adapter);
            $migration->change();
        }
        $retryMigration = new \SubscriptionPaymentRetry('test', 20261201160000);
        $retryMigration->setAdapter($adapter);
        $retryMigration->up();
        $connection->insert('customer', ['id' => 1]);
        $connection->insert('payment_mandate', ['id' => 1]);
        $connection->insert('subscription_type', ['id' => 1, 'name' => 'Plan', 'description' => '', 'allow_customer' => 1, 'allow_company' => 1, 'price_in_pence' => $price, 'active' => 1, 'billing_interval_unit' => 'month', 'billing_interval_count' => 1, 'metadata' => '{}']);
        $type = new SubscriptionType();
        $type->setId(1); $type->setName('Plan'); $type->setActive(true); $type->setAllowCustomer(true);
        $type->setPriceInPence($price); $type->setBillingIntervalUnit('month'); $type->setBillingIntervalCount(1);
        $customer = new Customer(); $customer->setId(1);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('lookupRecord')->willReturnCallback(static function (string $class, int $id): ?object {
            if ($class !== SubscriptionStatus::class) { return null; }
            $status = new SubscriptionStatus(); $status->setId($id); return $status;
        });
        $hydrator->method('hydrate')->willReturnCallback(static function (string $class, array $row): Subscription {
            $subscription = new Subscription(); $subscription->setId((int)$row['id']);
            $status = new SubscriptionStatus(); $status->setId((int)$row['status_id']); $subscription->setStatus($status);
            return $subscription;
        });
        return [new Subscriptions(new SubscriptionsRepository($db), $hydrator, new EventHelper($dispatcher ?? new EventDispatcher()), $payments ?? $this->createStub(Payments::class)), $db, $type, $customer];
    }
}
