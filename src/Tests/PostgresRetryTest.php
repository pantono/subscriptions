<?php

namespace Pantono\Subscriptions\Tests;

use Pantono\Core\Events\EventHelper;
use Pantono\Database\Adapter\Db;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Exception\ChargeFailedException;
use Pantono\Payments\Exception\ChargeFailureReason;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\AbstractProvider;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionPeriod;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Pantono\Subscriptions\Model\SubscriptionType;
use Pantono\Subscriptions\Repository\SubscriptionsRepository;
use Pantono\Subscriptions\Subscriptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once __DIR__ . '/PostgresRetryFixture.php';

class PostgresRetryTest extends TestCase
{
    private ?PostgresRetryFixture $fixture = null;

    protected function setUp(): void
    {
        $dsn = getenv('SUBSCRIPTIONS_POSTGRES_DSN');
        if (!$dsn || !extension_loaded('pdo_pgsql')) {
            self::markTestSkipped('Set SUBSCRIPTIONS_POSTGRES_DSN (Doctrine pdo-pgsql URL) and enable pdo_pgsql to run PostgreSQL tests');
        }
        try {
            $probe = new class($dsn) extends Db {
                public function foreignKeyChecks(bool $enabled): void
                {
                    throw new \LogicException('Not supported by the PostgreSQL fixture');
                }
            };
            $probe->getDoctrineConnection()->getNativeConnection();
            $probe->getDoctrineConnection()->close();
        } catch (\Doctrine\DBAL\Exception $e) {
            self::markTestSkipped('PostgreSQL unavailable: ' . $e->getMessage());
        }
        $this->fixture = new PostgresRetryFixture($dsn);
    }

    protected function tearDown(): void
    {
        $this->fixture?->destroy();
    }

    public function testDeclinesRetryAndEventuallyTerminate(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::exactly(3))->method('chargeMandate')->willThrowException(new ChargeFailedException('Declined', ChargeFailureReason::DECLINED));
        $service = $this->service($provider);
        $db = $this->fixture->db->getDoctrineConnection();
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-01'));
        self::assertSame('2026-02-02 00:00:00', $db->fetchOne('SELECT next_retry_at FROM subscription'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-01 23:59:59'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-02'));
        self::assertSame('2026-02-05 00:00:00', $db->fetchOne('SELECT next_retry_at FROM subscription'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-05'));
        $row = $db->fetchAssociative('SELECT * FROM subscription');
        self::assertSame(6, (int)$row['status_id']);
        self::assertSame(3, (int)$row['failed_attempts']);
        self::assertNull($row['next_retry_at']);
        self::assertSame('2026-02-05 00:00:00', $row['end_date']);
        self::assertSame(3, (int)$db->fetchOne('SELECT attempt_count FROM subscription_period'));
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM subscription_period'));
    }

    public function testRetrySuccessResetsFailureAndAdvancesOnePeriod(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $calls = 0;
        $provider->expects(self::exactly(2))->method('chargeMandate')->willReturnCallback(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ChargeFailedException('Declined', ChargeFailureReason::DECLINED);
            }
            $status = new PaymentStatus();
            $status->setCompleted(true);
            $payment = new Payment();
            $payment->setId(1);
            $payment->setAmount(100);
            $payment->setStatus($status);
            return $payment;
        });
        $db = $this->fixture->db->getDoctrineConnection();
        $db->insert('payment', ['id' => 1]);
        $service = $this->service($provider);
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-01'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-02'));
        $row = $db->fetchAssociative('SELECT * FROM subscription');
        self::assertSame(1, (int)$row['status_id']);
        self::assertSame(0, (int)$row['failed_attempts']);
        self::assertNull($row['next_retry_at']);
        self::assertSame('2026-02-28 12:00:00', $row['next_billing_date']);
        self::assertSame(2, (int)$db->fetchOne('SELECT attempt_count FROM subscription_period'));
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM subscription_period_payment'));
    }

    public function testUnknownOutcomeIsNotRetriedAndRequiresReconciliation(): void
    {
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects(self::once())->method('chargeMandate')->willThrowException(new \RuntimeException('timeout'));
        $service = $this->service($provider);
        $db = $this->fixture->db->getDoctrineConnection();
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-01'));
        $service->processNewSubscriptionPeriods(null, new \DateTimeImmutable('2026-02-10'));
        self::assertNull($db->fetchOne('SELECT next_retry_at FROM subscription'));
        self::assertSame(1, (int)$db->fetchOne('SELECT attempt_count FROM subscription_period'));
        self::assertCount(1, (new SubscriptionsRepository($this->fixture->db))->getPeriodsNeedingReconciliation());
        self::assertStringContainsString('timeout', $db->fetchOne('SELECT payment_error FROM subscription_period'));
    }

    public function testAttemptClaimsAreCompareAndSet(): void
    {
        $db = $this->fixture->db->getDoctrineConnection();
        $db->executeStatement("INSERT INTO subscription_period (subscription_id, start_date, end_date, price_in_pence) VALUES (1, '2026-01-31 12:00:00', '2026-02-28 12:00:00', 100)");
        $id = (int)$db->fetchOne('SELECT id FROM subscription_period');
        $repository = new SubscriptionsRepository($this->fixture->db);
        $now = new \DateTimeImmutable('2026-02-01');
        self::assertTrue($repository->claimPeriodPayment($id, 1, $now));
        self::assertFalse($repository->claimPeriodPayment($id, 1, $now));
        self::assertFalse($repository->claimPeriodPayment($id, 2, $now));
        self::assertTrue($repository->resolveAttempt($id, 1, 'Declined', false, 2, 1, new \DateTimeImmutable('2026-02-02'), $now));
        self::assertFalse($repository->claimPeriodPayment($id, 2, $now));
        self::assertTrue($repository->claimPeriodPayment($id, 2, new \DateTimeImmutable('2026-02-02')));
        self::assertFalse($repository->claimPeriodPayment($id, 2, new \DateTimeImmutable('2026-02-02')));
    }

    private function service(AbstractProvider $provider): Subscriptions
    {
        $repository = new SubscriptionsRepository($this->fixture->db);
        $type = new SubscriptionType();
        $type->setId(1); $type->setName('Plan'); $type->setBillingIntervalUnit('month'); $type->setBillingIntervalCount(1);
        $template = new Subscription();
        $template->setId(1); $template->setType($type); $template->setStartDate(new \DateTimeImmutable('2026-01-31 12:00:00'));
        $mandate = new PaymentMandate(); $mandate->setId(1); $mandate->setPaymentGateway(new PaymentGateway());
        $template->setPaymentMethod($mandate);
        $hydrate = function (string $class, ?array $row) use ($template): ?object {
            if ($row === null) { return null; }
            if ($class === Subscription::class) {
                $subscription = clone $template;
                $subscription->setPriceInPence((int)$row['price_in_pence']);
                $subscription->setFailedAttempts((int)$row['failed_attempts']);
                $subscription->setNextRetryAt($row['next_retry_at'] === null ? null : new \DateTimeImmutable($row['next_retry_at']));
                $subscription->setNextBillingDate(new \DateTimeImmutable($row['next_billing_date']));
                $status = new SubscriptionStatus(); $status->setId((int)$row['status_id']); $subscription->setStatus($status);
                return $subscription;
            }
            $period = new SubscriptionPeriod();
            $period->setId((int)$row['id']); $period->setSubscription($template);
            $period->setStartDate(new \DateTimeImmutable($row['start_date'])); $period->setEndDate(new \DateTimeImmutable($row['end_date']));
            $period->setPriceInPence((int)$row['price_in_pence']);
            $period->setDateLastAttempted($row['date_last_attempted'] === null ? null : new \DateTimeImmutable($row['date_last_attempted']));
            $period->setPaymentError($row['payment_error']); $period->setAttemptCount((int)$row['attempt_count']);
            $period->setNeedsReconciliation((bool)$row['needs_reconciliation']);
            return $period;
        };
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('hydrate')->willReturnCallback($hydrate);
        $hydrator->method('lookupRecord')->willReturnCallback(function (string $class, int $id) use ($repository, $hydrate): ?object {
            if ($class === SubscriptionStatus::class) { $status = new SubscriptionStatus(); $status->setId($id); return $status; }
            return $hydrate($class, $repository->lookupRecord($class, $id));
        });
        $payments = $this->createStub(Payments::class);
        $payments->method('getProviderController')->willReturn($provider);
        return new Subscriptions($repository, $hydrator, new EventHelper(new EventDispatcher()), $payments);
    }
}
