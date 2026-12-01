<?php

namespace Pantono\Subscriptions\Tests;

use Pantono\Database\Adapter\Db;

class PostgresRetryFixture
{
    public Db $db;
    private string $schema;

    public function __construct(string $dsn)
    {
        $this->db = new class($dsn) extends Db {
            public function foreignKeyChecks(bool $enabled): void
            {
                throw new \LogicException('Not supported by the PostgreSQL fixture');
            }
        };
        $connection = $this->db->getDoctrineConnection();
        $connection->getNativeConnection();
        $this->schema = 'sub_retry_' . bin2hex(random_bytes(8));
        $connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        try {
            $connection->executeStatement('SET search_path TO ' . $this->schema);
            // The migration identity reseeder hardcodes public, so keep this fixture isolated with equivalent tables.
            $connection->executeStatement('CREATE TABLE subscription (id integer PRIMARY KEY, date_created timestamp NOT NULL, date_updated timestamp NOT NULL, status_id integer NOT NULL, type_id integer NOT NULL, customer_id integer, company_id integer, start_date timestamp NOT NULL, end_date timestamp, price_in_pence integer NOT NULL, next_billing_date timestamp NOT NULL, payment_method_id integer, cancel_at_period_end boolean NOT NULL DEFAULT false, cancellation_reason text, idempotency_key varchar(128) UNIQUE, scheduled_type_id integer, scheduled_change_at timestamp, failed_attempts integer NOT NULL DEFAULT 0, next_retry_at timestamp)');
            $connection->executeStatement('CREATE TABLE subscription_period (id serial PRIMARY KEY, subscription_id integer NOT NULL REFERENCES subscription(id), start_date timestamp NOT NULL, end_date timestamp NOT NULL, price_in_pence integer NOT NULL, date_last_attempted timestamp, payment_error varchar(255), attempt_count integer NOT NULL DEFAULT 0, needs_reconciliation boolean NOT NULL DEFAULT false, UNIQUE (subscription_id, start_date))');
            $connection->executeStatement('CREATE TABLE payment (id integer PRIMARY KEY)');
            $connection->executeStatement('CREATE TABLE subscription_period_payment (period_id integer NOT NULL REFERENCES subscription_period(id), payment_id integer NOT NULL REFERENCES payment(id), PRIMARY KEY (period_id, payment_id))');
            $connection->executeStatement("INSERT INTO subscription (id, date_created, date_updated, status_id, type_id, start_date, price_in_pence, next_billing_date) VALUES (1, '2026-01-31 12:00:00', '2026-01-31 12:00:00', 1, 1, '2026-01-31 12:00:00', 100, '2026-01-31 12:00:00')");
        } catch (\Throwable $e) {
            $this->destroy();
            throw $e;
        }
    }

    public function destroy(): void
    {
        $connection = $this->db->getDoctrineConnection();
        $connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
        $connection->close();
    }
}
