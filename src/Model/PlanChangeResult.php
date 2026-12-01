<?php

namespace Pantono\Subscriptions\Model;

final class PlanChangeResult
{
    public function __construct(
        private readonly string $timing,
        private readonly \DateTimeImmutable $effectiveAt,
        private readonly int $amountChargedInPence
    ) {
    }

    public function getTiming(): string { return $this->timing; }
    public function getEffectiveAt(): \DateTimeImmutable { return $this->effectiveAt; }
    public function getAmountChargedInPence(): int { return $this->amountChargedInPence; }
}
