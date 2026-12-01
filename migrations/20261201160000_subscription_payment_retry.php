<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class SubscriptionPaymentRetry extends BasePantonoMigration
{
    public function up(): void
    {
        $this->tablePrefix('subscription')
            ->addColumn('failed_attempts', 'integer', ['default' => 0])
            ->addColumn('next_retry_at', 'datetime', ['null' => true])
            ->addIndex(['status_id', 'next_retry_at'])
            ->update();
        $this->tablePrefix('subscription_period')
            ->addColumn('attempt_count', 'integer', ['default' => 0])
            ->addColumn('needs_reconciliation', 'boolean', ['default' => false])
            ->update();
        $this->execute('UPDATE ' . $this->addTablePrefix('subscription_period') . ' SET attempt_count = 1 WHERE date_last_attempted IS NOT NULL');
        $this->execute('UPDATE ' . $this->addTablePrefix('subscription_period') . ' SET needs_reconciliation = TRUE WHERE date_last_attempted IS NOT NULL AND payment_error IS NOT NULL');
        $this->tablePrefix('subscription_status')->insert(['id' => 6, 'name' => 'Final payment failed', 'active' => false])->saveData();
    }

    public function down(): void
    {
        if ($this->fetchRow('SELECT id FROM ' . $this->addTablePrefix('subscription') . ' WHERE status_id = 6 LIMIT 1')) {
            throw new \RuntimeException('Resolve final payment failed subscriptions before rolling back');
        }
        $this->execute('DELETE FROM ' . $this->addTablePrefix('subscription_status') . ' WHERE id = 6');
        $this->tablePrefix('subscription_period')->removeColumn('attempt_count')->removeColumn('needs_reconciliation')->update();
        $this->tablePrefix('subscription')->removeIndex(['status_id', 'next_retry_at'])->removeColumn('failed_attempts')->removeColumn('next_retry_at')->update();
    }
}