<?php

namespace Tests;

use ArrayObject;
use Illuminate\Database\QueryException;
use Legaci\Core\Application;
use Legaci\Database\Connection;
use Legaci\Eloquent\EloquentServiceProvider;
use Legaci\Routing\Router;
use Legaci\Telemetry\Telemetry;
use Legaci\Testing\MakesRequests;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter as MetricExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Author;

class TelemetryTest extends TestCase
{
    use MakesRequests;

    private ArrayObject $finished;

    private MetricExporter $metrics;

    protected function createApplication(): Application
    {
        $app = new Application(sys_get_temp_dir().'/legaci-eloquent-telemetry-test');
        $this->finished = new ArrayObject();
        $this->metrics = new MetricExporter();
        $app->instance(Telemetry::class, new Telemetry(
            new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->finished))),
            MeterProvider::builder()->addReader(new ExportingReader($this->metrics))->build(),
        ));

        $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db->execute('create table authors (id integer primary key, name text not null)');
        $app->instance(Connection::class, $db);
        $app->register(EloquentServiceProvider::class);
        $app->make(Router::class)->get('/authors/count', fn (): array => ['count' => Author::count()]);

        return $app;
    }

    public function test_model_queries_nest_in_the_request_span_and_are_timed_like_legacis_own(): void
    {
        $this->get('/authors/count')->assertOk();

        $spans = [];
        foreach ($this->finished as $span) {
            /** @var ImmutableSpan $span */
            $spans[$span->getName()] = $span;
        }
        $query = $spans['SELECT'];
        $this->assertSame(SpanKind::KIND_CLIENT, $query->getKind());
        $this->assertSame($spans['GET /authors/count']->getSpanId(), $query->getParentSpanId());
        $this->assertStringStartsWith('select count(*) as', $query->getAttributes()->get('db.query.text'), 'The SQL, quoted however the installed Laravel version quotes it.');
        $this->assertSame('sqlite', $query->getAttributes()->get('db.system.name'));

        $this->app()->make(Telemetry::class)->flushMetrics();
        $points = [];
        foreach ($this->metrics->collect() as $metric) {
            foreach ($metric->data->dataPoints as $point) {
                $points[$metric->name][] = [$point->attributes->toArray(), $point->count];
            }
        }
        $this->assertSame([[['db.system.name' => 'sqlite', 'db.operation.name' => 'SELECT', 'db.namespace' => ':memory:'], 1]], $points['db.client.operation.duration']);
    }

    public function test_a_failed_query_ends_its_span_as_an_error_when_the_request_ends(): void
    {
        $this->app()->bootstrap();

        try {
            Author::query()->from('missing')->count();
        } catch (QueryException) {
        }
        $this->assertCount(0, $this->finished, 'The span is still open: Eloquent reports no failure.');

        $this->app()->flushRequestState();

        $this->assertCount(1, $this->finished);
        $this->assertSame(StatusCode::STATUS_ERROR, $this->finished[0]->getStatus()->getCode());
    }
}
