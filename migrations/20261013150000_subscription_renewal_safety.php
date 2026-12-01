<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class SubscriptionRenewalSafety extends BasePantonoMigration
{
    public function up(): void
    {
        $name = $this->addTablePrefix('subscription_period');
        $duplicates = $this->fetchRow('SELECT subscription_id FROM ' . $name . ' GROUP BY subscription_id, start_date HAVING COUNT(*) > 1');
        if ($duplicates) {
            throw new \RuntimeException('Reconcile duplicate subscription periods before migrating');
        }
        $table = $this->tablePrefix('subscription_period');
        if (!$table->hasColumn('date_last_attempted')) {
            $table->addColumn('date_last_attempted', 'datetime', ['null' => true]);
        }
        if (!$table->hasColumn('payment_error')) {
            $table->addColumn('payment_error', 'string', ['null' => true]);
        }
        if (!$table->hasIndex(['subscription_id', 'start_date'])) {
            $table->addIndex(['subscription_id', 'start_date'], ['unique' => true]);
        }
        $table->update();
        $this->execute('UPDATE ' . $name . ' SET date_last_attempted = start_date WHERE date_last_attempted IS NULL');
    }

    public function down(): void
    {
        $name = $this->addTablePrefix('subscription_period');
        if ($this->fetchRow('SELECT id FROM ' . $name . ' WHERE payment_error IS NOT NULL LIMIT 1')) {
            throw new \RuntimeException('Reconcile payment errors before rolling back renewal safety');
        }
        $this->tablePrefix('subscription_period')->removeColumn('payment_error')->update();
    }
}