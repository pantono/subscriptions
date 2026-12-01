<?php

namespace Pantono\Subscriptions\Repository;

use Pantono\Database\Repository\DefaultRepository;
use Pantono\Subscriptions\Filter\SubscriptionFilter;
use Pantono\Subscriptions\Filter\SubscriptionPeriodFilter;
use Pantono\Subscriptions\Model\SubscriptionPeriod;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Subscriptions;
use Doctrine\DBAL\ParameterType;
use Pantono\Subscriptions\Filter\SubscriptionTypeFilter;

class SubscriptionsRepository extends DefaultRepository
{

    public function updatePaymentMethod(int $id, int $mandateId, \DateTimeInterface $now): bool
    {
        return $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
            ->set('payment_method_id', ':mandate')->set('date_updated', ':now')
            ->where('id = :id AND status_id IN (:active, :failed)')
            ->setParameter('id', $id)->setParameter('mandate', $mandateId)
            ->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->setParameter('active', Subscriptions::STATUS_ACTIVE)->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)
            ->executeStatement() === 1;
    }

    public function setScheduledChange(int $id, int $typeId, int $currentTypeId, int $price, \DateTimeInterface $date, \DateTimeInterface $now): bool
    {
        return $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
            ->set('scheduled_type_id', ':type')->set('scheduled_change_at', ':date')->set('date_updated', ':now')
            ->where('id = :id AND status_id = :active AND cancel_at_period_end = FALSE AND type_id = :current_type AND price_in_pence = :price AND next_billing_date = :date AND next_billing_date > :now AND (end_date IS NULL OR end_date > :date)')
            ->setParameter('type', $typeId)->setParameter('current_type', $currentTypeId)->setParameter('price', $price)
            ->setParameter('id', $id)->setParameter('active', Subscriptions::STATUS_ACTIVE)
            ->setParameter('date', $date->format('Y-m-d H:i:s'))->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->executeStatement() === 1;
    }

    public function clearScheduledChange(int $id, \DateTimeInterface $now): bool
    {
        return $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
            ->set('scheduled_type_id', 'NULL')->set('scheduled_change_at', 'NULL')->set('date_updated', ':now')
            ->where('id = :id AND status_id = :active AND scheduled_type_id IS NOT NULL AND scheduled_change_at > :now AND next_billing_date = scheduled_change_at')
            ->setParameter('id', $id)->setParameter('active', Subscriptions::STATUS_ACTIVE)->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->executeStatement() === 1;
    }

    /** @param callable(array<string,mixed>): void $prepare */
    public function prepareRenewal(int $id, \DateTimeInterface $expectedDate, callable $prepare): bool
    {
        $this->assertNoPaymentTransaction();
        $this->beginTransaction();
        try {
            $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
                ->set('date_updated', 'date_updated')->where('id = :id')->setParameter('id', $id)->executeStatement();
            $row = $this->lookupRecord(Subscription::class, $id);
            if ($row === null || $row['next_billing_date'] !== $expectedDate->format('Y-m-d H:i:s') || !in_array((int)$row['status_id'], [Subscriptions::STATUS_ACTIVE, Subscriptions::STATUS_PAYMENT_FAILED], true) || (bool)$row['cancel_at_period_end']) {
                $this->endTransaction();
                return false;
            }
            $prepare($row);
            $this->endTransaction();
            return true;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function applyScheduledChange(int $id, int $typeId, int $price, \DateTimeInterface $now): void
    {
        $this->getDb()->update($this->pt('subscription'), [
            'type_id' => $typeId, 'price_in_pence' => $price, 'scheduled_type_id' => null,
            'scheduled_change_at' => null, 'date_updated' => $now->format('Y-m-d H:i:s')
        ], ['id' => $id]);
    }

    public function assertNoPaymentTransaction(): void
    {
        if ($this->getDb()->getDoctrineConnection()->isTransactionActive()) {
            throw new \LogicException('Subscription startup must run outside an enclosing database transaction');
        }
    }

    /** @return array<string,mixed>|null */
    public function getSubscriptionByIdempotencyKey(string $key): ?array
    {
        return $this->getDb()->fetchRow($this->getDb()->select('s.*')->from($this->pt('subscription'), 's')
            ->where('s.idempotency_key = :key')->setParameter('key', $key));
    }

    public function claimStartupPayment(int $periodId, \DateTimeInterface $now): bool
    {
        $this->assertNoPaymentTransaction();
        return $this->getDb()->createQueryBuilder()->update($this->pt('subscription_period'))
            ->set('date_last_attempted', ':now')->set('payment_error', ':error')->set('attempt_count', '1')->set('needs_reconciliation', 'TRUE')
            ->where('id = :id AND attempt_count = 0 AND needs_reconciliation = FALSE')
            ->setParameter('id', $periodId)->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->setParameter('error', 'Payment attempt started; reconcile before retrying if no payment is linked')
            ->executeStatement() === 1;
    }

    /**
     * @return array<int,mixed>
     */
    public function getSubscriptionsByFilter(SubscriptionFilter $filter): array
    {
        $select = $this->getDb()->select('s.*')->from($this->pt('subscription'), 's');

        if ($filter->getCustomer() !== null) {
            $select->andWhere('s.customer_id=:customer_id')
                ->setParameter('customer_id', $filter->getCustomer()->getId());
        }
        if ($filter->getCompany() !== null) {
            $select->andWhere('s.company_id=:company_id')
                ->setParameter('company_id', $filter->getCompany()->getId());
        }
        if ($filter->getNextBillingDateStart() !== null) {
            $select->andWhere('s.next_billing_date>=:next_billing_date_start')
                ->setParameter('next_billing_date_start', $filter->getNextBillingDateStart()->format('Y-m-d H:i:s'));
        }
        if ($filter->getNextBillingDateEnd() !== null) {
            $select->andWhere('s.next_billing_date<=:next_billing_date_end')
                ->setParameter('next_billing_date_end', $filter->getNextBillingDateEnd()->format('Y-m-d H:i:s'));
        }

        if ($filter->getStatus() !== null) {
            $select->andWhere('s.status_id=:status')
                ->setParameter('status', $filter->getStatus()->getId());
        }
        $this->applySort($select, $filter);
        $this->applyCountAndLimit($select, $filter);
        return $this->getDb()->fetchAll($select);
    }

    /**
     * @param SubscriptionPeriodFilter $filter
     * @return array<int,mixed>
     */
    public function getSubscriptionPeriodsByFilter(SubscriptionPeriodFilter $filter): array
    {
        $select = $this->getDb()->select('p.*')->from($this->pt('subscription_period'), 'p');

        if ($filter->getDateWithin() !== null) {
            $select->andWhere('start_date <= :date_within and end_date > :date_within')
                ->setParameter('date_within', $filter->getDateWithin()->format('Y-m-d H:i:s'));
        }

        if ($filter->getSubscription() !== null) {
            $select->andWhere('p.subscription_id=:subscription_id')
                ->setParameter('subscription_id', $filter->getSubscription()->getId());
        }
        if ($filter->getStartDateFrom() !== null) {
            $select->andWhere('start_date >= :start_date_from')
                ->setParameter('start_date_from', $filter->getStartDateFrom()->format('Y-m-d H:i:s'));
        }
        if ($filter->getStartDateTo() !== null) {
            $select->andWhere('start_date <= :start_date_to')
                ->setParameter('start_date_to', $filter->getStartDateTo()->format('Y-m-d H:i:s'));
        }

        if ($filter->getEndDateFrom() !== null) {
            $select->andWhere('end_date >= :end_date_from')
                ->setParameter('end_date_from', $filter->getEndDateFrom()->format('Y-m-d H:i:s'));
        }
        if ($filter->getEndDateTo() !== null) {
            $select->andWhere('end_date <= :end_date_to')
                ->setParameter('end_date_to', $filter->getEndDateTo()->format('Y-m-d H:i:s'));
        }

        if ($filter->getMinPriceInPence() !== null) {
            $select->andWhere('price_in_pence >= :min_price_in_pence')
                ->setParameter('min_price_in_pence', $filter->getMinPriceInPence());
        }
        if ($filter->getMaxPriceInPence() !== null) {
            $select->andWhere('price_in_pence <= :max_price_in_pence')
                ->setParameter('max_price_in_pence', $filter->getMaxPriceInPence());
        }

        $this->applySort($select, $filter);
        $this->applyCountAndLimit($select, $filter);

        return $this->getDb()->fetchAll($select);
    }

    public function saveSubscriptionPeriod(SubscriptionPeriod $period): void
    {
        $previousId = $period->getId();
        $this->beginTransaction();
        try {
            if ($previousId === null) {
                $this->saveModel($period);
            } else {
                $current = $this->lookupRecord(SubscriptionPeriod::class, $previousId);
                if ($current === null || (int)$current['subscription_id'] !== $period->getSubscription()->getId() || $current['start_date'] !== $period->getStartDate()->format('Y-m-d H:i:s')) {
                    throw new \InvalidArgumentException('A saved renewal identity cannot be changed');
                }
                $data = $period->getAllData();
                unset($data['date_last_attempted'], $data['attempt_count'], $data['needs_reconciliation']);
                $this->getDb()->update($this->pt('subscription_period'), $data, ['id' => $previousId]);
                $period->setDateLastAttempted($current['date_last_attempted'] === null ? null : new \DateTimeImmutable($current['date_last_attempted']));
            }
            $this->getDb()->delete($this->pt('subscription_period_payment'), ['period_id' => $period->getId()]);
            $ids = [];
            foreach ($period->getPayments() as $payment) {
                if ($payment->getId() === null) {
                    throw new \InvalidArgumentException('Only saved payments can be linked to a period');
                }
                if (!in_array($payment->getId(), $ids, true)) {
                    $this->getDb()->insert($this->pt('subscription_period_payment'), ['period_id' => $period->getId(), 'payment_id' => $payment->getId()]);
                    $ids[] = $payment->getId();
                }
            }
            $this->endTransaction();
        } catch (\Throwable $e) {
            $this->rollback();
            $period->setId($previousId);
            throw $e;
        }
    }

    /**
     * @return array<int,mixed>
     */
    public function getDueSubscriptions(\DateTimeInterface $now, int $afterId, int $limit = 100): array
    {
        $select = $this->getDb()->select('s.*')->from($this->pt('subscription'), 's')
            ->andWhere('s.id > :after_id')
            ->andWhere('((s.status_id = :active AND (s.next_billing_date <= :now OR s.end_date <= :now)) OR (s.status_id = :failed AND (s.next_retry_at <= :now OR s.end_date <= :now OR (s.cancel_at_period_end = TRUE AND s.next_billing_date <= :now) OR EXISTS (SELECT 1 FROM ' . $this->pt('subscription_period') . ' p JOIN ' . $this->pt('subscription_period_payment') . ' pp ON pp.period_id = p.id WHERE p.subscription_id = s.id AND p.start_date = s.next_billing_date AND p.needs_reconciliation = TRUE))))')
            ->setParameter('after_id', $afterId)
            ->setParameter('active', Subscriptions::STATUS_ACTIVE)
            ->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)
            ->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->orderBy('s.id', 'ASC')->setMaxResults($limit);
        return $this->getDb()->fetchAll($select);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getRenewalPeriod(int $subscriptionId, \DateTimeInterface $start): ?array
    {
        return $this->getDb()->fetchRow($this->getDb()->select('p.*')->from($this->pt('subscription_period'), 'p')
            ->where('subscription_id = :subscription_id AND start_date = :start_date')
            ->setParameter('subscription_id', $subscriptionId)
            ->setParameter('start_date', $start->format('Y-m-d H:i:s')));
    }

    /**
     * @return int[]
     */
    public function getPeriodPaymentIds(int $periodId): array
    {
        $rows = $this->getDb()->fetchAll($this->getDb()->select('payment_id')->from($this->pt('subscription_period_payment'))
            ->where('period_id = :period_id')->setParameter('period_id', $periodId));
        return array_map(static fn(array $row): int => (int)$row['payment_id'], $rows);
    }

    public function claimPeriodPayment(int $periodId, int $attempt, \DateTimeInterface $now, bool $ignoreRetryTime = false): bool
    {
        if ($this->getDb()->getDoctrineConnection()->isTransactionActive()) {
            throw new \LogicException('Renewal payments must run outside an enclosing database transaction');
        }
        $periodTable = $this->pt('subscription_period');
        $subscriptionTable = $this->pt('subscription');
        $this->beginTransaction();
        try {
            $this->getDb()->createQueryBuilder()->update($subscriptionTable)
                ->set('date_updated', 'date_updated')
                ->where('id = (SELECT subscription_id FROM ' . $periodTable . ' WHERE id = :id)')
                ->andWhere('cancel_at_period_end = FALSE AND status_id IN (:active, :failed)')
                ->setParameter('id', $periodId)
                ->setParameter('active', Subscriptions::STATUS_ACTIVE)
                ->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)
                ->executeStatement();
            $claimed = $this->getDb()->createQueryBuilder()->update($this->pt('subscription_period'))
                ->set('date_last_attempted', ':now')
                ->set('payment_error', ':error')
                ->set('attempt_count', ':attempt')->set('needs_reconciliation', 'TRUE')
                ->where('id = :id AND attempt_count = :previous_attempt AND needs_reconciliation = FALSE')
                ->andWhere('EXISTS (SELECT 1 FROM ' . $subscriptionTable . ' s WHERE s.id = ' . $periodTable . '.subscription_id AND s.next_billing_date = ' . $periodTable . '.start_date AND s.next_billing_date <= :now AND (s.status_id = :active OR (s.status_id = :failed AND ' . ($ignoreRetryTime ? 's.next_retry_at IS NOT NULL' : 's.next_retry_at <= :now') . ')) AND s.cancel_at_period_end = FALSE AND (s.end_date IS NULL OR s.end_date > :now))')
                ->setParameter('id', $periodId)
                ->setParameter('attempt', $attempt)->setParameter('previous_attempt', $attempt - 1)
                ->setParameter('active', Subscriptions::STATUS_ACTIVE)
                ->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)
                ->setParameter('now', $now->format('Y-m-d H:i:s'))
                ->setParameter('error', 'Payment attempt started; reconcile before retrying if no payment is linked')
                ->executeStatement() === 1;
            $this->endTransaction();
            return $claimed;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function setCancellation(int $id, bool $scheduled, ?string $reason, \DateTimeInterface $now, bool $immediate = false): bool
    {
        $query = $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
            ->set('cancel_at_period_end', ':scheduled')->set('date_updated', ':now')
            ->where('id = :id AND status_id IN (:active, :failed)')
            ->setParameter('id', $id)->setParameter('scheduled', $scheduled, ParameterType::BOOLEAN)
            ->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->setParameter('active', Subscriptions::STATUS_ACTIVE)->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED);
        if ($immediate) {
            $query->set('status_id', ':cancelled')->set('end_date', ':now')->set('cancellation_reason', ':reason')
                ->setParameter('cancelled', Subscriptions::STATUS_CANCELLED)->setParameter('reason', $reason);
        } else {
            $query->andWhere('next_billing_date > :now');
        }
        return $query->executeStatement() === 1;
    }

    public function finishScheduledCancellation(int $id, \DateTimeInterface $expectedDate, \DateTimeInterface $now): bool
    {
        return $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
            ->set('status_id', ':cancelled')->set('end_date', ':expected_date')->set('date_updated', ':now')
            ->where('id = :id AND status_id IN (:active, :failed) AND cancel_at_period_end = TRUE AND next_billing_date = :expected_date AND next_billing_date <= :now')
            ->setParameter('id', $id)->setParameter('cancelled', Subscriptions::STATUS_CANCELLED)
            ->setParameter('active', Subscriptions::STATUS_ACTIVE)->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)
            ->setParameter('expected_date', $expectedDate->format('Y-m-d H:i:s'))->setParameter('now', $now->format('Y-m-d H:i:s'))
            ->executeStatement() === 1;
    }

    public function recordPeriodPaymentError(int $periodId, ?string $error): void
    {
        $this->getDb()->update($this->pt('subscription_period'), ['payment_error' => $error], ['id' => $periodId]);
    }

    /** @return array<int, array<string, mixed>> */
    public function getPeriodsNeedingReconciliation(): array
    {
        return $this->getDb()->fetchAll($this->getDb()->select('p.*')->from($this->pt('subscription_period'), 'p')->where('p.needs_reconciliation = TRUE'));
    }

    public function resolveAttempt(int $periodId, int $attempt, ?string $error, bool $reconcile, ?int $status, int $failedAttempts, ?\DateTimeInterface $retryAt, \DateTimeInterface $now): bool
    {
        $this->beginTransaction();
        try {
            $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
                ->set('date_updated', 'date_updated')
                ->where('id = (SELECT subscription_id FROM ' . $this->pt('subscription_period') . ' WHERE id = :id)')
                ->setParameter('id', $periodId)->executeStatement();
            $period = $this->getDb()->createQueryBuilder()->update($this->pt('subscription_period'))
                ->set('payment_error', ':error')->set('needs_reconciliation', ':reconcile')
                ->where('id = :id AND attempt_count = :attempt AND needs_reconciliation = TRUE')
                ->setParameter('error', $error)->setParameter('reconcile', $reconcile, ParameterType::BOOLEAN)
                ->setParameter('id', $periodId)->setParameter('attempt', $attempt)->executeStatement();
            if ($period === 1 && $status !== null) {
                $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
                    ->set('status_id', ':status')->set('failed_attempts', ':failures')->set('next_retry_at', ':retry')
                    ->set('date_updated', ':now')
                    ->set('end_date', $status === Subscriptions::STATUS_FINAL_PAYMENT_FAILED ? ':now' : 'end_date')
                    ->where('id = (SELECT subscription_id FROM ' . $this->pt('subscription_period') . ' WHERE id = :period) AND status_id IN (:pending, :active, :failed)')
                    ->setParameter('status', $status)->setParameter('failures', $failedAttempts)
                    ->setParameter('retry', $retryAt?->format('Y-m-d H:i:s'))->setParameter('now', $now->format('Y-m-d H:i:s'))
                    ->setParameter('period', $periodId)->setParameter('pending', Subscriptions::STATUS_PENDING)
                    ->setParameter('active', Subscriptions::STATUS_ACTIVE)->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)->executeStatement();
            }
            $this->endTransaction();
            return $period === 1;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function saveRenewalSubscription(Subscription $subscription, \DateTimeInterface $expectedDate): bool
    {
        return $this->getDb()->createQueryBuilder()->update($this->pt('subscription'))
                ->set('next_billing_date', ':next_date')->set('status_id', ':status')->set('date_updated', ':updated')
                ->set('failed_attempts', ':failures')->set('next_retry_at', ':retry')
                ->where('id = :id AND next_billing_date = :expected_date AND status_id IN (:active, :failed) AND cancel_at_period_end = FALSE')
                ->setParameter('id', $subscription->getId())
                ->setParameter('expected_date', $expectedDate->format('Y-m-d H:i:s'))
                ->setParameter('next_date', $subscription->getNextBillingDate()->format('Y-m-d H:i:s'))
                ->setParameter('status', $subscription->getStatus()->getId())
                ->setParameter('failures', $subscription->getFailedAttempts())->setParameter('retry', $subscription->getNextRetryAt()?->format('Y-m-d H:i:s'))
                ->setParameter('updated', $subscription->getDateUpdated()->format('Y-m-d H:i:s'))
                ->setParameter('active', Subscriptions::STATUS_ACTIVE)
                ->setParameter('failed', Subscriptions::STATUS_PAYMENT_FAILED)
                ->executeStatement() === 1;
    }

    /**
     * @param SubscriptionTypeFilter $filter
     * @return array<int,mixed>
     */
    public function getSubscriptionTypesByFilter(SubscriptionTypeFilter $filter): array
    {
        $select = $this->getDb()->select('t.*')->from($this->pt('subscription_type'), 't');

        if ($filter->getActive() !== null) {
            $select->andWhere('t.active = :active')
                ->setParameter('active', $filter->getActive(), ParameterType::BOOLEAN);
        }
        if ($filter->getSearch() !== null) {
            $select->andWhere('t.name like :search or description like :search')
                ->setParameter('search', '%' . $filter->getSearch() . '%');
        }
        if ($filter->getIsCompany() !== null) {
            $select->andWhere('t.allow_company = :allow_company')
                ->setParameter('allow_company', $filter->getIsCompany(), ParameterType::BOOLEAN);
        }
        if ($filter->getIsCustomer() !== null) {
            $select->andWhere('t.allow_customer = :allow_customer')
                ->setParameter('allow_customer', $filter->getIsCustomer(), ParameterType::BOOLEAN);
        }
        $this->applyCountAndLimit($select, $filter);
        $this->applySort($select, $filter);

        return $this->getDb()->fetchAll($select);
    }
}
