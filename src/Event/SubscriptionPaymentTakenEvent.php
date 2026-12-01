<?php

namespace Pantono\Subscriptions\Event;

use Pantono\Payments\Model\Payment;
use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionPeriod;

class SubscriptionPaymentTakenEvent extends \Symfony\Contracts\EventDispatcher\Event
{
    private Subscription $subscription;
    private SubscriptionPeriod $period;
    private Payment $payment;

    /** @param array{Subscription, SubscriptionPeriod, Payment} $current */
    public function setCurrent(array $current): void
    {
        [$this->subscription, $this->period, $this->payment] = $current;
    }

    public function getSubscription(): Subscription { return $this->subscription; }
    public function getPeriod(): SubscriptionPeriod { return $this->period; }
    public function getPayment(): Payment { return $this->payment; }
}