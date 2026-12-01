<?php

namespace Pantono\Subscriptions\Event;

use Pantono\Subscriptions\Model\Subscription;
use Pantono\Subscriptions\Model\SubscriptionStatus;
use Symfony\Contracts\EventDispatcher\Event;

class SubscriptionStatusChangedEvent extends Event
{
    private Subscription $subscription;
    private ?SubscriptionStatus $fromStatus;
    private SubscriptionStatus $toStatus;

    /** @param array{Subscription, ?SubscriptionStatus, SubscriptionStatus} $current */
    public function setCurrent(array $current): void
    {
        [$this->subscription, $this->fromStatus, $this->toStatus] = $current;
    }

    public function getSubscription(): Subscription { return $this->subscription; }
    public function getFromStatus(): ?SubscriptionStatus { return $this->fromStatus; }
    public function getToStatus(): SubscriptionStatus { return $this->toStatus; }
}
