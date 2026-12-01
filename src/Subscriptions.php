<?php

namespace Pantono\Subscriptions;

use Pantono\Subscriptions\Repository\SubscriptionsRepository;
use Pantono\Hydrator\Hydrator;
use Pantono\Core\Events\EventHelper;
use Pantono\Subscriptions\Event\PreSubscriptionSaveEvent;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Event\PostSubscriptionSaveEvent;
use Pantono\Subscriptions\Model\SubscriptionPeriod;
use Pantono\Subscriptions\Event\PreSubscriptionPeriodSaveEvent;
use Pantono\Subscriptions\Event\PostSubscriptionPeriodSaveEvent;
use Pantono\Subscriptions\Filter\SubscriptionFilter;
use Pantono\Subscriptions\Filter\SubscriptionPeriodFilter;
use Symfony\Component\Console\Output\OutputInterface;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Pantono\Payments\Payments;
use Pantono\Subscriptions\Model\SubscriptionPeriodItem;
use Pantono\Subscriptions\Model\SubscriptionTypeItem;
use Pantono\Subscriptions\Event\PreSubscriptionPeriodItemSaveEvent;
use Pantono\Subscriptions\Event\PostSubscriptionPeriodItemSaveEvent;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Pantono\Subscriptions\Model\BillingSchedule;
use InvalidArgumentException;
use DateTimeImmutable;
use RuntimeException;
use Pantono\Subscriptions\Filter\SubscriptionTypeFilter;
use Pantono\Subscriptions\Model\SubscriptionType;
use Pantono\Customers\Model\Customer;
use Pantono\Customers\Model\Company;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Subscriptions\Event\SubscriptionPaymentTakenEvent;
use Pantono\Subscriptions\Event\SubscriptionPaymentFailedEvent;
use Pantono\Subscriptions\Event\SubscriptionStatusChangedEvent;
use Pantono\Subscriptions\Model\PlanChangeResult;
use Pantono\Payments\Exception\ChargeFailedException;
use Pantono\Payments\Exception\ChargeFailureReason;

class Subscriptions
{
    public const int STATUS_ACTIVE = 1;
    public const int STATUS_PAYMENT_FAILED = 2;
    public const int STATUS_CANCELLED = 3;
    public const int STATUS_EXPIRED = 4;
    public const int STATUS_PENDING = 5;
    public const int STATUS_FINAL_PAYMENT_FAILED = 6;
    private SubscriptionsRepository $repository;
    private Hydrator $hydrator;
    private EventHelper $eventHelper;
    private Payments $payments;
    private array $retryAfterDays = [1, 3];

    public function __construct(SubscriptionsRepository $repository, Hydrator $hydrator, EventHelper $eventHelper, Payments $payments)
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->eventHelper = $eventHelper;
        $this->payments = $payments;
    }

    /** @param int[] $retryAfterDays */
    public function setRetryAfterDays(array $retryAfterDays): void
    {
        foreach ($retryAfterDays as $days) {
            if (!is_int($days) || $days < 0) {
                throw new InvalidArgumentException('Retry delays must be nonnegative whole days');
            }
        }
        $this->retryAfterDays = array_values($retryAfterDays);
    }

    public function start(SubscriptionType $type, Customer|Company $owner, ?PaymentMandate $mandate, ?DateTimeImmutable $now = null, ?string $idempotencyKey = null): Subscription
    {
        $this->repository->assertNoPaymentTransaction();
        if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 128)) {
            throw new InvalidArgumentException('Idempotency key must contain between 1 and 128 bytes');
        }
        if ($owner->getId() === null || $type->getId() === null) {
            throw new InvalidArgumentException('A saved owner and subscription type are required');
        }
        if ($idempotencyKey !== null && ($existing = $this->findStart($idempotencyKey, $type, $owner, $mandate)) !== null) {
            return $existing;
        }
        if (!$type->isActive()) {
            throw new InvalidArgumentException('Subscription type must be active');
        }
        $now ??= new DateTimeImmutable();
        if ($type->getPriceInPence() > 0) {
            if ($mandate === null || $mandate->getId() === null || $mandate->getPaymentGateway() === null || $mandate->getStatus()?->isActive() !== true || $mandate->getDeletedAt() !== null || ($mandate->getStartDate() !== null && $mandate->getStartDate() > $now) || ($mandate->getEndDate() !== null && $mandate->getEndDate() <= $now)) {
                throw new InvalidArgumentException('An active saved payment mandate is required');
            }
            if ($owner instanceof Customer && $mandate->getCustomer()?->getId() !== $owner->getId()) {
                throw new InvalidArgumentException('Payment mandate does not belong to the customer');
            }
        }
        $pending = $this->hydrator->lookupRecord(SubscriptionStatus::class, self::STATUS_PENDING);
        $active = $this->hydrator->lookupRecord(SubscriptionStatus::class, self::STATUS_ACTIVE);
        if (!$pending instanceof SubscriptionStatus || !$active instanceof SubscriptionStatus) {
            throw new RuntimeException('Subscription startup statuses do not exist');
        }
        $subscription = new Subscription();
        $subscription->setType($type);
        $subscription->setCustomer($owner instanceof Customer ? $owner : null);
        $subscription->setCompany($owner instanceof Company ? $owner : null);
        $subscription->setPaymentMethod($mandate);
        $subscription->setIdempotencyKey($idempotencyKey);
        $subscription->setPriceInPence($type->getPriceInPence());
        $subscription->setStartDate($now);
        $subscription->setNextBillingDate($now);
        $subscription->setStatus($pending);
        new BillingSchedule()->validate($subscription);
        try {
            $this->saveSubscription($subscription);
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null && ($existing = $this->findStart($idempotencyKey, $type, $owner, $mandate)) !== null) {
                return $existing;
            }
            throw $e;
        }
        $period = new SubscriptionPeriod();
        $period->setSubscription($subscription);
        $period->setStartDate($now);
        $period->setEndDate(new BillingSchedule()->getPeriodEnd($subscription));
        $period->setPriceInPence($subscription->getPriceInPence());
        $this->saveSubscriptionPeriod($period);
        if ($period->getPriceInPence() > 0) {
            if (!$this->repository->claimStartupPayment($period->getId(), $now)) {
                throw new RuntimeException('Startup payment already claimed');
            }
            $period->setDateLastAttempted($now);
            $period->setAttemptCount(1);
            try {
                $payment = $this->payments->getProviderController($mandate->getPaymentGateway())->chargeMandate($mandate, $period->getPriceInPence(), $period->getPaymentDescriptor());
                if (!$payment->getStatus()->isCompleted() && $payment->getStatus()->isFailed()) {
                    throw new ChargeFailedException('Payment declined', ChargeFailureReason::DECLINED, $payment);
                }
            } catch (ChargeFailedException $e) {
                if ($e->getReason() === ChargeFailureReason::GATEWAY_ERROR) {
                    $this->repository->recordPeriodPaymentError($period->getId(), 'Payment outcome requires reconciliation: ' . $e->getMessage());
                } else {
                    $this->recordDecline($subscription, $period, $e, $now);
                }
                throw $e;
            } catch (\Throwable $e) {
                $this->repository->recordPeriodPaymentError($period->getId(), 'Payment outcome requires reconciliation: ' . $e->getMessage());
                throw $e;
            }
            $period->setPaymentError(null);
            $period->setPayments([$payment]);
            $this->saveSubscriptionPeriod($period);
            if ($period->isPaid()) {
                $this->repository->resolveAttempt($period->getId(), 1, null, false, null, 0, null, $now);
            }
        }
        if ($period->isPaid()) {
            $subscription->setStatus($active);
            $subscription->setNextBillingDate($period->getEndDate());
            $this->saveSubscription($subscription);
            if (isset($payment)) {
                $this->eventHelper->fireEvent(SubscriptionPaymentTakenEvent::class, [$subscription, $period, $payment]);
            }
        }
        return $subscription;
    }

    private function findStart(string $key, SubscriptionType $type, Customer|Company $owner, ?PaymentMandate $mandate): ?Subscription
    {
        $row = $this->repository->getSubscriptionByIdempotencyKey($key);
        if ($row === null) {
            return null;
        }
        if ((int)$row['type_id'] !== $type->getId() || (int)($row[$owner instanceof Customer ? 'customer_id' : 'company_id'] ?? 0) !== $owner->getId() || ($row['payment_method_id'] === null ? null : (int)$row['payment_method_id']) !== $mandate?->getId()) {
            throw new InvalidArgumentException('Idempotency key belongs to a different startup request');
        }
        $subscription = $this->hydrator->hydrate(Subscription::class, $row);
        if (!$subscription instanceof Subscription) {
            throw new RuntimeException('Unable to hydrate subscription');
        }
        return $subscription;
    }

    /**
     * @return SubscriptionType[]
     */
    public function getSubscriptionTypesByFilter(SubscriptionTypeFilter $filter): array
    {
        return $this->hydrator->hydrateSet(SubscriptionType::class, $this->repository->getSubscriptionTypesByFilter($filter));
    }

    public function saveSubscription(Subscription $subscription): void
    {
        $this->repository->assertNoPaymentTransaction();
        $previous = $subscription->getId() ? $this->hydrator->lookupRecord(Subscription::class, $subscription->getId()) : null;
        $this->eventHelper->fireEvent(PreSubscriptionSaveEvent::class, $subscription, $previous);
        new BillingSchedule()->validate($subscription);
        if ($subscription->getStatus() === null || $subscription->getStatus()->getId() === null) {
            throw new InvalidArgumentException('A saved subscription status is required');
        }
        if ($subscription->getId() === null) {
            $subscription->setDateCreated(new DateTimeImmutable());
        }
        $subscription->setDateUpdated(new DateTimeImmutable());
        $this->repository->saveModel($subscription);

        $this->eventHelper->fireEvent(PostSubscriptionSaveEvent::class, $subscription, $previous);
        $this->fireStatusChanged($subscription, $previous?->getStatus());
    }

    private function fireStatusChanged(Subscription $subscription, ?SubscriptionStatus $previous): void
    {
        $status = $subscription->getStatus();
        if ($status !== null && $previous?->getId() !== $status->getId()) {
            $this->eventHelper->fireEvent(SubscriptionStatusChangedEvent::class, [$subscription, $previous, $status]);
        }
    }

    public function changeType(Subscription $current, SubscriptionType $new, ?PaymentMandate $mandate = null, ?DateTimeImmutable $now = null): PlanChangeResult
    {
        $now ??= new DateTimeImmutable();
        if ($current->getId() === null || $new->getId() === null) {
            throw new InvalidArgumentException('Saved subscription and type are required');
        }
        $type = $this->hydrator->lookupRecord(SubscriptionType::class, $new->getId());
        if (!$type instanceof SubscriptionType || !$type->isActive()) {
            throw new InvalidArgumentException('An active saved subscription type is required');
        }
        $this->validateDowngrade($current, $type);
        $date = DateTimeImmutable::createFromInterface($current->getNextBillingDate());
        if (!$this->repository->setScheduledChange($current->getId(), $type->getId(), $current->getType()->getId(), $current->getPriceInPence(), $date, $now)) {
            throw new RuntimeException('Subscription cannot be changed in its current state');
        }
        $current->setScheduledType($type);
        $current->setScheduledChangeAt($date);
        $current->setDateUpdated($now);
        return new PlanChangeResult('period_end', $date, 0);
    }

    public function cancelScheduledChange(Subscription $subscription): void
    {
        if ($subscription->getId() === null) {
            throw new InvalidArgumentException('A saved subscription is required');
        }
        $now = new DateTimeImmutable();
        if (!$this->repository->clearScheduledChange($subscription->getId(), $now)) {
            throw new RuntimeException('Scheduled change cannot be cancelled');
        }
        $subscription->setScheduledType(null);
        $subscription->setScheduledChangeAt(null);
        $subscription->setDateUpdated($now);
    }

    public function updatePaymentMethod(Subscription $subscription, PaymentMandate $mandate, ?DateTimeImmutable $now = null): void
    {
        $this->repository->assertNoPaymentTransaction();
        $now ??= new DateTimeImmutable();
        if ($subscription->getId() === null || $mandate->getId() === null || $mandate->getPaymentGateway() === null || $mandate->getStatus()?->isActive() !== true || $mandate->getDeletedAt() !== null || ($mandate->getStartDate() !== null && $mandate->getStartDate() > $now) || ($mandate->getEndDate() !== null && $mandate->getEndDate() <= $now)) {
            throw new InvalidArgumentException('A saved subscription and active saved payment mandate are required');
        }
        $row = $this->repository->lookupRecord(Subscription::class, $subscription->getId());
        if ($row === null) {
            throw new InvalidArgumentException('A saved subscription is required');
        }
        if ($row['customer_id'] !== null && $mandate->getCustomer()?->getId() !== (int)$row['customer_id']) {
            throw new InvalidArgumentException('Payment mandate does not belong to the customer');
        }
        if (!$this->repository->updatePaymentMethod($subscription->getId(), $mandate->getId(), $now)) {
            throw new RuntimeException('Subscription payment method cannot be changed in its current state');
        }
        $subscription->setPaymentMethod($mandate);
        if ((int)$row['status_id'] === self::STATUS_PAYMENT_FAILED) {
            $fresh = $this->hydrator->hydrate(Subscription::class, $this->repository->lookupRecord(Subscription::class, $subscription->getId()));
            if (!$fresh instanceof Subscription) {
                throw new RuntimeException('Unable to hydrate subscription');
            }
            $this->processSubscription($fresh, $now, null, true);
            $updated = $this->repository->lookupRecord(Subscription::class, $subscription->getId());
            if ($updated !== null && (int)$updated['status_id'] === self::STATUS_ACTIVE) {
                $subscription->setStatus($this->hydrator->lookupRecord(SubscriptionStatus::class, self::STATUS_ACTIVE));
                $subscription->setNextBillingDate(new DateTimeImmutable($updated['next_billing_date']));
                $subscription->setFailedAttempts(0);
                $subscription->setNextRetryAt(null);
            }
        }
    }

    private function validateDowngrade(Subscription $current, SubscriptionType $new): void
    {
        new BillingSchedule()->validate($current);
        $old = $current->getType();
        if ($old->getId() === $new->getId() || $new->getPriceInPence() < 0 || $new->getPriceInPence() > $current->getPriceInPence()) {
            throw new InvalidArgumentException('Only a different, no-more-expensive type can be scheduled');
        }
        if (rtrim($old->getBillingIntervalUnit(), 's') !== rtrim($new->getBillingIntervalUnit(), 's') || $old->getBillingIntervalCount() !== $new->getBillingIntervalCount()) {
            throw new InvalidArgumentException('Billing intervals must match');
        }
        $candidate = clone $current;
        $candidate->setType($new);
        $candidate->setPriceInPence($new->getPriceInPence());
        new BillingSchedule()->validate($candidate);
    }

    public function cancelAtPeriodEnd(Subscription $subscription): void
    {
        $this->changeCancellation($subscription, true, null, false);
    }

    public function resume(Subscription $subscription): void
    {
        $this->changeCancellation($subscription, false, null, false);
    }

    public function cancelNow(Subscription $subscription, string $reason): void
    {
        $this->changeCancellation($subscription, false, $reason, true);
    }

    private function changeCancellation(Subscription $subscription, bool $scheduled, ?string $reason, bool $immediate): void
    {
        $this->repository->assertNoPaymentTransaction();
        if ($subscription->getId() === null) {
            throw new InvalidArgumentException('A saved subscription is required');
        }
        $now = new DateTimeImmutable();
        $previous = $this->hydrator->lookupRecord(Subscription::class, $subscription->getId());
        $status = $immediate ? $this->hydrator->lookupRecord(SubscriptionStatus::class, self::STATUS_CANCELLED) : null;
        if ($immediate && !$status instanceof SubscriptionStatus) {
            throw new RuntimeException('Cancelled subscription status does not exist');
        }
        if (!$this->repository->setCancellation($subscription->getId(), $scheduled, $reason, $now, $immediate)) {
            throw new RuntimeException('Subscription cannot be cancelled or resumed in its current state');
        }
        $subscription->setCancelAtPeriodEnd($scheduled);
        $subscription->setDateUpdated($now);
        if ($immediate) {
            $subscription->setStatus($status);
            $subscription->setEndDate($now);
            $subscription->setCancellationReason($reason);
        }
        $this->eventHelper->fireEvent(PostSubscriptionSaveEvent::class, $subscription, $previous);
        if ($immediate) {
            $this->fireStatusChanged($subscription, $previous?->getStatus());
        }
    }

    public function saveSubscriptionPeriod(SubscriptionPeriod $period): void
    {
        $previous = $period->getId() ? $this->hydrator->lookupRecord(SubscriptionPeriod::class, $period->getId()) : null;
        $this->eventHelper->fireEvent(PreSubscriptionPeriodSaveEvent::class, $period, $previous);
        if ($period->getSubscription() === null || $period->getSubscription()->getId() === null || $period->getPriceInPence() < 0 || $period->getEndDate() <= $period->getStartDate()) {
            throw new InvalidArgumentException('A period needs a saved subscription, a nonnegative price and valid dates');
        }
        $this->repository->saveSubscriptionPeriod($period);

        $this->eventHelper->fireEvent(PostSubscriptionPeriodSaveEvent::class, $period, $previous);
    }

    public function saveSubscriptionPeriodItem(SubscriptionPeriodItem $item): void
    {
        $previous = $item->getId() ? $this->hydrator->lookupRecord(SubscriptionPeriodItem::class, $item->getId()) : null;
        $this->eventHelper->fireEvent(PreSubscriptionPeriodItemSaveEvent::class, $item, $previous);
        $period = $this->hydrator->lookupRecord(SubscriptionPeriod::class, $item->getPeriodId());
        if (!$period instanceof SubscriptionPeriod || $item->getType() === null) {
            throw new InvalidArgumentException('A saved period and item type are required');
        }
        $this->validatePeriodItem($period, $item->getType(), $item->getQuantity(), $item->getDate());
        $this->repository->saveModel($item);

        $this->eventHelper->fireEvent(PostSubscriptionPeriodItemSaveEvent::class, $item, $previous);
    }

    /**
     * @return Subscription[]
     */
    public function getSubscriptionsByFilter(SubscriptionFilter $filter): array
    {
        return $this->hydrator->hydrateSet(Subscription::class, $this->repository->getSubscriptionsByFilter($filter));
    }

    /**
     * @return SubscriptionPeriod[]
     */
    public function getSubscriptionPeriodsByFilter(SubscriptionPeriodFilter $filter): array
    {
        return $this->hydrator->hydrateSet(SubscriptionPeriod::class, $this->repository->getSubscriptionPeriodsByFilter($filter));
    }

    /** @return SubscriptionPeriod[] */
    public function getPeriodsNeedingReconciliation(): array
    {
        return $this->hydrator->hydrateSet(SubscriptionPeriod::class, $this->repository->getPeriodsNeedingReconciliation());
    }

    public function processNewSubscriptionPeriods(?OutputInterface $output = null, ?\DateTimeInterface $now = null): void
    {
        $this->repository->assertNoPaymentTransaction();
        $now = DateTimeImmutable::createFromInterface($now ?? new DateTimeImmutable());
        $afterId = 0;
        $errors = [];
        while ($rows = $this->repository->getDueSubscriptions($now, $afterId)) {
            foreach ($rows as $row) {
                $afterId = (int)$row['id'];
                try {
                    $subscription = $this->hydrator->hydrate(Subscription::class, $row);
                    if (!$subscription instanceof Subscription) {
                        throw new RuntimeException('Unable to hydrate subscription ' . $afterId);
                    }
                    $output?->writeln('Processing subscription ' . $afterId);
                    $this->processSubscription($subscription, $now, $output);
                } catch (\Throwable $e) {
                    $errors[] = $e;
                    $output?->writeln('Subscription ' . $afterId . ': ' . $e->getMessage());
                }
            }
        }
        if ($errors !== []) {
            throw new RuntimeException(count($errors) . ' subscription(s) could not be processed; first error: ' . $errors[0]->getMessage(), 0, $errors[0]);
        }
    }

    private function processSubscription(Subscription $subscription, DateTimeImmutable $now, ?OutputInterface $output, bool $ignoreRetryTime = false): void
    {
        new BillingSchedule()->validate($subscription);
        $expectedDate = DateTimeImmutable::createFromInterface($subscription->getNextBillingDate());
        if ($subscription->isCancelAtPeriodEnd() && $expectedDate <= $now && ($subscription->getEndDate() === null || $subscription->getEndDate() >= $expectedDate)) {
            $fromStatus = $subscription->getStatus();
            $status = $this->hydrator->lookupRecord(SubscriptionStatus::class, self::STATUS_CANCELLED);
            if (!$status instanceof SubscriptionStatus) {
                throw new RuntimeException('Cancelled subscription status does not exist');
            }
            $previous = $this->hydrator->lookupRecord(Subscription::class, $subscription->getId());
            $subscription->setStatus($status);
            $subscription->setEndDate($expectedDate);
            $subscription->setDateUpdated($now);
            $this->eventHelper->fireEvent(PreSubscriptionSaveEvent::class, $subscription, $previous);
            if ($this->repository->finishScheduledCancellation($subscription->getId(), $expectedDate, $now)) {
                $this->eventHelper->fireEvent(PostSubscriptionSaveEvent::class, $subscription, $previous);
                $this->fireStatusChanged($subscription, $fromStatus);
            }
            return;
        }
        $statusId = self::STATUS_ACTIVE;
        if ($subscription->getEndDate() !== null && $subscription->getEndDate() <= $now) {
            $statusId = self::STATUS_EXPIRED;
        } else {
            $period = $this->createNewPeriodForSubscription($subscription, $now, $ignoreRetryTime);
            if ($period === null) {
                return;
            }
            if ($period->isPaid()) {
                $subscription->setNextBillingDate($period->getEndDate());
                $subscription->setFailedAttempts(0);
                $subscription->setNextRetryAt(null);
            } elseif (!$period->isPendingPaid()) {
                $statusId = self::STATUS_PAYMENT_FAILED;
                $output?->writeln('Subscription ' . $subscription->getId() . ': ' . ($period->getPaymentError() ?? 'Payment failed; reconciliation is required before retrying'));
            }
        }
        $status = $this->hydrator->lookupRecord(SubscriptionStatus::class, $statusId);
        if (!$status instanceof SubscriptionStatus) {
            throw new RuntimeException('Subscription status ' . $statusId . ' does not exist');
        }
        $previous = $this->hydrator->lookupRecord(Subscription::class, $subscription->getId());
        $fromStatus = $subscription->getStatus();
        $subscription->setStatus($status);
        $subscription->setDateUpdated($now);
        $this->eventHelper->fireEvent(PreSubscriptionSaveEvent::class, $subscription, $previous);
        (new BillingSchedule())->validate($subscription);
        if ($this->repository->saveRenewalSubscription($subscription, $expectedDate)) {
            $this->eventHelper->fireEvent(PostSubscriptionSaveEvent::class, $subscription, $previous);
            $this->fireStatusChanged($subscription, $fromStatus);
            if (isset($period) && $period->isPaid() && $period->getPriceInPence() > 0) {
                foreach (array_reverse($period->getPayments()) as $payment) {
                    if ($payment->getStatus()->isCompleted()) {
                        $this->eventHelper->fireEvent(SubscriptionPaymentTakenEvent::class, [$subscription, $period, $payment]);
                        break;
                    }
                }
            }
        }
    }

    private function createNewPeriodForSubscription(Subscription &$subscription, ?\DateTimeInterface $now = null, bool $ignoreRetryTime = false): ?SubscriptionPeriod
    {
        new BillingSchedule()->validate($subscription);
        if ($subscription->getId() === null) {
            throw new InvalidArgumentException('Renewals require a saved subscription');
        }
        $now = DateTimeImmutable::createFromInterface($now ?? new DateTimeImmutable());
        $period = null;
        $prepared = $this->repository->prepareRenewal($subscription->getId(), $subscription->getNextBillingDate(), function (array $row) use (&$subscription, &$period, $now): void {
            $fresh = $this->hydrator->hydrate(Subscription::class, $row);
            if (!$fresh instanceof Subscription) {
                throw new RuntimeException('Unable to hydrate subscription');
            }
            $subscription = $fresh;
            if ($subscription->getNextBillingDate() > $now || ($subscription->getEndDate() !== null && $subscription->getEndDate() <= $now)) {
                throw new RuntimeException('Subscription is no longer due for renewal');
            }
            $period = $this->loadRenewalPeriod($subscription);
            if ($row['scheduled_type_id'] !== null) {
                if ($row['scheduled_change_at'] !== $row['next_billing_date'] || $period !== null) {
                    throw new RuntimeException('Scheduled change conflicts with an existing renewal');
                }
                $type = $this->hydrator->lookupRecord(SubscriptionType::class, (int)$row['scheduled_type_id']);
                if (!$type instanceof SubscriptionType || !$type->isActive()) {
                    throw new RuntimeException('Scheduled subscription type is unavailable');
                }
                $this->validateDowngrade($subscription, $type);
                $this->repository->applyScheduledChange($subscription->getId(), $type->getId(), $type->getPriceInPence(), $now);
                $subscription->setType($type);
                $subscription->setPriceInPence($type->getPriceInPence());
                $subscription->setScheduledType(null);
                $subscription->setScheduledChangeAt(null);
            }
            if ($period === null) {
                $period = new SubscriptionPeriod();
                $period->setSubscription($subscription);
                $period->setStartDate(DateTimeImmutable::createFromInterface($subscription->getNextBillingDate()));
                $period->setEndDate(new BillingSchedule()->getPeriodEnd($subscription));
                $period->setPriceInPence($subscription->getPriceInPence());
                $this->saveSubscriptionPeriod($period);
            }
        });
        if (!$prepared || !$period instanceof SubscriptionPeriod) {
            throw new RuntimeException('Renewal state changed during processing');
        }
        if ($period->getPriceInPence() === 0 || $period->isPaid()) {
            if ($period->needsReconciliation()) {
                $this->repository->resolveAttempt($period->getId(), $period->getAttemptCount(), null, false, null, 0, null, $now);
            }
            return $period;
        }
        if ($period->needsReconciliation()) {
            return null;
        }
        $mandate = $subscription->getPaymentMethod();
        if ($mandate === null) {
            $period->setPaymentError('A payment mandate is required for a non-free subscription');
            $this->repository->recordPeriodPaymentError($period->getId(), $period->getPaymentError());
            return $period;
        }
        $attempted = $now;
        $attempt = $period->getAttemptCount() + 1;
        if (!$this->repository->claimPeriodPayment($period->getId(), $attempt, $attempted, $ignoreRetryTime)) {
            return null;
        }
        $period->setDateLastAttempted($attempted);
        $period->setAttemptCount($attempt);
        try {
            $controller = $this->payments->getProviderController($mandate->getPaymentGateway());
            $payment = $controller->chargeMandate($mandate, $period->getPriceInPence(), $period->getPaymentDescriptor());
            if (!$payment->getStatus()->isCompleted() && $payment->getStatus()->isFailed()) {
                throw new ChargeFailedException('Payment declined', ChargeFailureReason::DECLINED, $payment);
            }
        } catch (ChargeFailedException $e) {
            if ($e->getReason() === ChargeFailureReason::GATEWAY_ERROR) {
                $this->recordUnknownOutcome($subscription, $period, $e->getMessage(), $now);
            } else {
                $this->recordDecline($subscription, $period, $e, $now);
            }
            return null;
        } catch (\Throwable $e) {
            $this->recordUnknownOutcome($subscription, $period, $e->getMessage(), $now);
            return null;
        }
        $period->setPaymentError(null);
        $period->addPayment($payment);
        $this->saveSubscriptionPeriod($period);
        if (!$period->isPaid()) {
            $this->recordUnknownOutcome($subscription, $period, 'payment not completed', $now);
            return null;
        }
        $this->repository->resolveAttempt($period->getId(), $attempt, null, false, null, 0, null, $now);
        return $period;
    }

    private function recordUnknownOutcome(Subscription $subscription, SubscriptionPeriod $period, string $message, DateTimeImmutable $now): void
    {
        $previous = $subscription->getStatus();
        if ($this->repository->resolveAttempt($period->getId(), $period->getAttemptCount(), 'Payment outcome requires reconciliation: ' . $message, true, self::STATUS_PAYMENT_FAILED, $subscription->getFailedAttempts(), null, $now)) {
            $this->refreshResolvedStatus($subscription, $previous);
        }
    }

    private function refreshResolvedStatus(Subscription $subscription, ?SubscriptionStatus $previous): void
    {
        $row = $this->repository->lookupRecord(Subscription::class, $subscription->getId());
        $status = $row === null ? null : $this->hydrator->lookupRecord(SubscriptionStatus::class, (int)$row['status_id']);
        if ($status instanceof SubscriptionStatus) {
            $subscription->setStatus($status);
            $subscription->setFailedAttempts((int)$row['failed_attempts']);
            $subscription->setNextRetryAt($row['next_retry_at'] === null ? null : new DateTimeImmutable($row['next_retry_at']));
            $subscription->setEndDate($row['end_date'] === null ? null : new DateTimeImmutable($row['end_date']));
            $this->fireStatusChanged($subscription, $previous);
        }
    }

    private function recordDecline(Subscription $subscription, SubscriptionPeriod $period, ChargeFailedException $e, DateTimeImmutable $now): void
    {
        if ($e->getPayment() !== null) {
            $period->addPayment($e->getPayment());
            $this->saveSubscriptionPeriod($period);
        }
        $failures = $subscription->getFailedAttempts() + 1;
        $delay = $this->retryAfterDays[$failures - 1] ?? null;
        $retryAt = $delay === null ? null : $now->modify('+' . $delay . ' days');
        $previous = $subscription->getStatus();
        if ($this->repository->resolveAttempt($period->getId(), $period->getAttemptCount(), $e->getMessage(), false, $retryAt === null ? self::STATUS_FINAL_PAYMENT_FAILED : self::STATUS_PAYMENT_FAILED, $failures, $retryAt, $now)) {
            $period->setPaymentError($e->getMessage());
            $period->setNeedsReconciliation(false);
            $this->refreshResolvedStatus($subscription, $previous);
            $this->eventHelper->fireEvent(SubscriptionPaymentFailedEvent::class, [$subscription, $period, $e->getPayment(), $e->getReason(), $e->getMessage(), $period->getAttemptCount(), $retryAt, $retryAt === null]);
        }
    }

    private function loadRenewalPeriod(Subscription $subscription): ?SubscriptionPeriod
    {
        $row = $this->repository->getRenewalPeriod($subscription->getId(), $subscription->getNextBillingDate());
        if ($row === null) {
            return null;
        }
        $period = $this->hydrator->hydrate(SubscriptionPeriod::class, $row);
        if (!$period instanceof SubscriptionPeriod) {
            throw new RuntimeException('Unable to hydrate renewal period');
        }
        $period->setSubscription($subscription);
        $payments = [];
        foreach ($this->repository->getPeriodPaymentIds($period->getId()) as $id) {
            $payment = $this->payments->getPaymentById($id);
            if ($payment === null) {
                throw new RuntimeException('Linked payment ' . $id . ' does not exist');
            }
            $payments[] = $payment;
        }
        $period->setPayments($payments);
        return $period;
    }

    public function addItemToSubscriptionPeriod(SubscriptionPeriod $period, SubscriptionTypeItem $typeItem, int $quantity, array $metadata, ?\DateTimeInterface $date = null): SubscriptionPeriodItem
    {
        $date ??= new DateTimeImmutable();
        $this->validatePeriodItem($period, $typeItem, $quantity, $date);
        $item = new SubscriptionPeriodItem();
        $item->setDate($date);
        $item->setMetadata($metadata);
        $item->setPeriodId($period->getId());
        $item->setType($typeItem);
        $item->setQuantity($quantity);
        $this->saveSubscriptionPeriodItem($item);
        return $item;
    }

    private function validatePeriodItem(SubscriptionPeriod $period, SubscriptionTypeItem $typeItem, int $quantity, \DateTimeInterface $date): void
    {
        if ($period->getId() === null || $typeItem->getId() === null) {
            throw new InvalidArgumentException('A saved period and item type are required');
        }
        $type = $period->getSubscription()?->getType();
        if ($type === null || $type->getId() !== $typeItem->getSubscriptionTypeId()) {
            throw new InvalidArgumentException('The item does not belong to this subscription type');
        }
        if ($quantity <= 0 || $date < $period->getStartDate() || $date >= $period->getEndDate()) {
            throw new InvalidArgumentException('Item quantity must be positive and its date must be within the period');
        }
    }
}
