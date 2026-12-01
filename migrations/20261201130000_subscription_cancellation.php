<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class SubscriptionCancellation extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('subscription')
            ->addColumn('cancel_at_period_end', 'boolean', ['default' => false])
            ->addColumn('cancellation_reason', 'text', ['null' => true])
            ->addColumn('idempotency_key', 'string', ['limit' => 128, 'null' => true])
            ->addColumn('scheduled_type_id', 'integer', ['null' => true])
            ->addColumn('scheduled_change_at', 'datetime', ['null' => true])
            ->addIndex(['idempotency_key'], ['unique' => true])
            ->update();
    }
}
