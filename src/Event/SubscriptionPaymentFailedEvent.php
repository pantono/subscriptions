<?php

namespace Pantono\Subscriptions\Event;

use Pantono\Payments\Exception\ChargeFailureReason;
use Pantono\Payments\Model\Payment;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionPeriod;
use Symfony\Contracts\EventDispatcher\Event;

class SubscriptionPaymentFailedEvent extends Event
{
    private Subscription $subscription;
    private SubscriptionPeriod $period;
    private ?Payment $payment;
    private ChargeFailureReason $reason;
    private string $message;
    private int $attempt;
    private ?\DateTimeInterface $nextRetryAt;
    private bool $isFinal;

    /** @param array{Subscription, SubscriptionPeriod, ?Payment, ChargeFailureReason, string, int, ?\DateTimeInterface, bool} $current */
    public function setCurrent(array $current): void
    {
        [$this->subscription, $this->period, $this->payment, $this->reason, $this->message, $this->attempt, $this->nextRetryAt, $this->isFinal] = $current;
    }

    public function getSubscription(): Subscription { return $this->subscription; }
    public function getPeriod(): SubscriptionPeriod { return $this->period; }
    public function getPayment(): ?Payment { return $this->payment; }
    public function getReason(): ChargeFailureReason { return $this->reason; }
    public function getMessage(): string { return $this->message; }
    public function getAttempt(): int { return $this->attempt; }
    public function getNextRetryAt(): ?\DateTimeInterface { return $this->nextRetryAt; }
    public function isFinal(): bool { return $this->isFinal; }
}
