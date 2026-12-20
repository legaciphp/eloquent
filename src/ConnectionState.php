<?php

namespace Legaci\Eloquent;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Legaci\Container\Resettable;
use Legaci\Telemetry\Telemetry;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;

/**
 * What Eloquent's connection keeps between queries: Legaci resets it after
 * each request, and reports each query to telemetry as Legaci's own
 * queries are, with a span and a db.client.operation.duration measurement.
 */
final class ConnectionState implements Resettable
{
    private ?SpanInterface $span = null;

    public function __construct(private Connection $connection, private ?Telemetry $telemetry = null)
    {
        if ($telemetry?->on) {
            $connection->beforeExecuting($this->started(...));
            $connection->listen($this->finished(...));
        }
    }

    /**
     * Forget a transaction the request left open, which Legaci's own
     * connection rolls back on the shared PDO, and the request's query log.
     */
    public function reset(): void
    {
        $this->endFailedSpan();

        if ($this->connection->transactionLevel() > 0) {
            $connection = $this->connection;
            (fn () => $this->transactions = 0)->call($connection);
        }

        $this->connection->forgetRecordModificationState();
        $this->connection->flushQueryLog();
    }

    private function started(string $sql): void
    {
        $this->endFailedSpan();

        if ($this->telemetry?->tracing) {
            $this->span = $this->telemetry->start($this->operation($sql), SpanKind::KIND_CLIENT, $this->attributes($sql) + ['db.query.text' => $sql]);
        }
    }

    private function finished(QueryExecuted $query): void
    {
        $this->span?->end();
        $this->span = null;

        if ($this->telemetry?->metrics) {
            $this->telemetry->record('db.client.operation.duration', $query->time / 1000, $this->attributes($query->sql));
        }
    }

    /**
     * Eloquent reports no failed queries, so a span still open when the
     * next query starts, or the request ends, is one that failed.
     */
    private function endFailedSpan(): void
    {
        $this->span?->setStatus(StatusCode::STATUS_ERROR, 'The query failed.')->end();
        $this->span = null;
    }

    /**
     * @return non-empty-string
     */
    private function operation(string $sql): string
    {
        return strtoupper(strtok(ltrim($sql), " \n\t(") ?: 'QUERY');
    }

    /**
     * @return array<non-empty-string, string|null>
     */
    private function attributes(string $sql): array
    {
        $driver = $this->connection->getDriverName();

        return [
            'db.system.name' => $driver === 'pgsql' ? 'postgresql' : $driver,
            'db.operation.name' => $this->operation($sql),
            'db.namespace' => $this->connection->getDatabaseName() ?: null,
        ];
    }
}
