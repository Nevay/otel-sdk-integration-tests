<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\ObserverInterface;
use Opentelemetry\Proto\Metrics\V1\AggregationTemporality;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use function Amp\delay;

#[Group('spec')]
#[Group('env'), Group('metrics')]
final class EnvMetricsTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Metrics
     * =========================================================================
     */

    #[Group('prometheus')]
    public function testPrometheusExporterServesMetricsOnConfiguredPort(): void {
        /*
         * Under the Linux ephemeral range, so an outbound connection in the same
         * container cannot have taken it before the SDK server binds it.
         */
        $port = 19464;

        $exposition = $this->runOTel(
            static function () use ($port): void {
                Globals::meterProvider()
                    ->getMeter('prom-test')
                    ->createCounter('test.counter', 'requests', 'a probe counter')
                    ->add(42);

                /*
                 * The Prometheus exporter starts its HTTP server during
                 * SDK initialization, which completes before this closure
                 * runs, so a single scrape is sufficient.
                 */
                $client = HttpClientBuilder::buildDefault();
                $request = new Request('http://127.0.0.1:' . $port . '/metrics');
                $request->setHeader('accept', 'text/plain;version=0.0.4');
                $response = $client->request($request);

                echo (string) $response->getBody();
            },
            'OTEL_METRICS_EXPORTER=prometheus',
            'OTEL_EXPORTER_PROMETHEUS_HOST=127.0.0.1',
            'OTEL_EXPORTER_PROMETHEUS_PORT=' . $port,
        );

        /*
         * The counter is exposed in the Prometheus text format: dots are
         * translated to underscores, the unit is inserted before the _total
         * suffix, and the meter name becomes a scope label.
         */
        self::assertStringContainsString('# TYPE test_counter_requests_total counter', $exposition);
        self::assertStringContainsString('# HELP test_counter_requests_total a probe counter', $exposition);
        self::assertStringContainsString('test_counter_requests_total{otel_scope_name="prom-test"} 42', $exposition);

        /*
         * Resource attributes are exposed as the target_info metric.
         */
        self::assertMatchesRegularExpression('/^target_info\{.*\} 1$/m', $exposition);

        /*
         * Metrics no longer go through the OTLP metrics endpoint.
         */
        self::assertSame([], $this->metrics);
    }



    public function testInvalidExemplarFilterFallsBackToTraceBased(): void {
        $this->runOTel(
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('test');

                $span = $tracer
                    ->spanBuilder('exemplar-invalid-filter')
                    ->startSpan();

                $scope = $span->activate();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('invalid-filter.counter')
                    ->add(1);

                $scope->detach();
                $span->end();
            },
            'OTEL_METRICS_EXEMPLAR_FILTER=bogus-value',
        );

        self::assertNotEmpty($this->metrics);

        /*
         * An unknown filter value must not break startup; per the common
         * configuration guidance it is ignored and the default (trace_based)
         * applies: the measurement inside a sampled span becomes an exemplar.
         */
        $exemplars = $this->path(
            $this->metrics[0],
            '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "invalid-filter.counter")]..exemplars[*]',
        );

        self::assertCount(1, $exemplars);
    }

    public function testMetricsExemplarFilterAlwaysOff(): void {
        $this->runOTel(
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('test');

                $span = $tracer
                    ->spanBuilder('exemplar')
                    ->startSpan();

                $scope = $span->activate();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('exemplar.counter')
                    ->add(1);

                $scope->detach();
                $span->end();
            },
            'OTEL_METRICS_EXEMPLAR_FILTER=always_off',
            'OTEL_TRACES_SAMPLER=always_on',
        );

        self::assertNotEmpty($this->metrics);

        self::assertEmpty(
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[*]..exemplars[*]',
            ),
        );
    }

    public function testMetricsExemplarFilterAlwaysOnCapturesWithoutSpan(): void {
        $this->runOTel(
            static function (): void {
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('no-span.counter')
                    ->add(1);
            },
            'OTEL_METRICS_EXEMPLAR_FILTER=always_on',
        );

        $exemplars = $this->path(
            $this->metrics[0],
            '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "no-span.counter")]..exemplars[*]',
        );

        /*
         * always_on captures measurements even without an active span;
         * the exemplar then carries no trace context.
         */
        self::assertCount(1, $exemplars);
        self::assertSame('1', $exemplars[0]['asInt']);
        self::assertArrayNotHasKey('traceId', $exemplars[0]);
        self::assertArrayNotHasKey('spanId', $exemplars[0]);
    }

    public function testMetricsExemplarFilterTraceBasedOnlyCapturesInSampledSpans(): void {
        $this->runOTel(
            static function (): void {
                // Measurement without an active span: no exemplar.
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('outside.counter')
                    ->add(1);

                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('tb-parent')
                    ->startSpan();

                $scope = $span->activate();

                // Measurement inside a sampled span: exemplar with trace context.
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('inside.counter')
                    ->add(1);

                $scope->detach();
                $span->end();
            },
            'OTEL_METRICS_EXEMPLAR_FILTER=trace_based',
        );

        self::assertEmpty(
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "outside.counter")]..exemplars[*]',
            ),
        );

        $exemplars = $this->path(
            $this->metrics[0],
            '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "inside.counter")]..exemplars[*]',
        );

        self::assertCount(1, $exemplars);
        self::assertSame('1', $exemplars[0]['asInt']);
        self::assertArrayHasKey('traceId', $exemplars[0]);
        self::assertArrayHasKey('spanId', $exemplars[0]);
    }

    #[Group('async')]
    /*
     * OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE is a specification
     * variable (Metrics SDK exporters, OTLP) and both SDKs implement it. The
     * test needs multiple periodic exports to observe delta values, so it
     * also depends on OTEL_METRIC_EXPORT_INTERVAL being applied; the
     * official SDK currently only exports at shutdown, where a single
     * collection cannot distinguish delta from cumulative.
     */
    public function testMetricsTemporalityPreferenceEnvVarUsesDelta(): void
    {
        $this->runOTel(
            static function (): void {
                $counter = Globals::meterProvider()
                    ->getMeter('temporality-test')
                    ->createCounter('test.requests', 'requests');

                $counter->add(5);
                \Amp\delay(0.4);
                $counter->add(3);
                \Amp\delay(0.4);
            },
            'OTEL_METRIC_EXPORT_INTERVAL=250',
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta',
        );

        self::assertGreaterThanOrEqual(
            2,
            count($this->metrics),
            'Expected multiple periodic metric exports.',
        );

        $exports = [];

        foreach ($this->metrics as $payload) {
            $dataPoints = $this->dataPoints($payload, 'test.requests');

            if ($dataPoints !== []) {
                $exports[] = $dataPoints[0];
            }
        }

        $exports = $this->sortByCollectionTime($exports);

        /*
         * Delta temporality: each collection cycle exports only the values
         * recorded since the previous cycle.
         */
        self::assertSame('5', $exports[0]['asInt']);
        self::assertSame('3', $exports[1]['asInt']);
    }

    /*
     * OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE accepts the values
     * cumulative, delta and LowMemory (case-insensitive). LowMemory uses
     * delta aggregation temporality for synchronous counter and histogram
     * instruments and cumulative aggregation temporality for asynchronous
     * counters. The temporality is carried on every data point, so a single
     * shutdown export is enough to observe it.
     */
    public function testMetricsTemporalityPreferenceEnvVarUsesLowMemory(): void {
        $this->runOTel(
            static function (): void {
                $meter = Globals::meterProvider()->getMeter('low-memory-test');

                $counter = $meter->createCounter('test.requests', 'requests');
                $counter->add(5);

                $asyncCounter = $meter->createObservableCounter(
                    'test.async.requests',
                    'requests',
                );

                $asyncCounter->observe(
                    static function (ObserverInterface $observer): void {
                        $observer->observe(7);
                    },
                );
            },
            'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=lowmemory',
        );

        self::assertNotEmpty(
            $this->metrics,
            'Expected a metrics export at shutdown.',
        );

        $payload = $this->metrics[array_key_last($this->metrics)];

        $sync = $this->metric($payload, 'test.requests');

        self::assertSame(
            AggregationTemporality::AGGREGATION_TEMPORALITY_DELTA,
            $sync['sum']['aggregationTemporality'],
            'The synchronous counter must use delta temporality under LowMemory.',
        );

        self::assertTrue($sync['sum']['isMonotonic']);

        $async = $this->metric($payload, 'test.async.requests');

        self::assertSame(
            AggregationTemporality::AGGREGATION_TEMPORALITY_CUMULATIVE,
            $async['sum']['aggregationTemporality'],
            'The asynchronous counter must use cumulative temporality under LowMemory.',
        );

        self::assertTrue($async['sum']['isMonotonic']);
    }

    public function testDefaultHistogramAggregationEnvVarUsesExponentialBuckets(): void {
        $this->runOTel(
            static function (): void {
                $histogram = Globals::meterProvider()
                    ->getMeter('env-test')
                    ->createHistogram('agg.histogram');

                foreach ([0.5, 1, 2, 4, 8, 16] as $value) {
                    $histogram->record($value);
                }
            },
            'OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION=base2_exponential_bucket_histogram',
        );

        self::assertNotEmpty($this->metrics);

        /*
         * The environment variable switches the default histogram aggregation
         * to base-2 exponential buckets: data points carry a scale and
         * offset/bucket-count pairs instead of explicit bounds.
         */
        $dataPoints = $this->path(
            $this->metrics[0],
            '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "agg.histogram")].exponentialHistogram.dataPoints',
        );

        self::assertNotEmpty(
            $dataPoints,
            'No exponential histogram data points were exported.',
        );

        $dataPoint = $dataPoints[0][0];

        self::assertArrayNotHasKey('explicitBounds', $dataPoint);
        self::assertIsInt($dataPoint['scale']);
        self::assertSame(
            6,
            array_sum(array_map('intval', $dataPoint['positive']['bucketCounts'])),
        );
    }

    /*
     * OTEL_METRIC_EXPORT_INTERVAL (spec) sets the periodic metric reader's
     * collection interval in milliseconds. With a 250 ms interval and two
     * measurement rounds spread over 800 ms, the collector must receive more
     * than one export.
     */
    #[Group('async')]
    public function testMetricExportIntervalEnvVarControlsCollectionFrequency(): void
    {
        $this->runOTel(
            static function (): void {
                $counter = Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('interval.counter');

                $counter->add(5);
                \Amp\delay(0.4);
                $counter->add(3);
                \Amp\delay(0.4);
            },
            'OTEL_METRIC_EXPORT_INTERVAL=250',
        );

        self::assertGreaterThanOrEqual(2, count($this->metrics));
    }

    /*
     * OTEL_METRIC_EXPORT_MAX_BATCH_SIZE (spec: configuration/sdk-environment-
     * variables.md, "Periodic exporting MetricReader") is the "Maximum number
     * of metric data points in a batch that are provided to a single export",
     * default: no limit. Run 1 records five data points without the variable
     * and requires all five inside one export payload, which documents the
     * "no limit" default. Run 2 repeats the identical recording with the
     * variable set to 2 and requires that no export payload carries more than
     * two data points while all five attribute sets are still exported. Both
     * runs are observed from the shutdown export, so no
     * OTEL_METRIC_EXPORT_INTERVAL is set.
     */
    public function testMetricExportMaxBatchSizeLimitsDataPointsPerExport(): void {
        $metricName = 'test.batch.counter';

        $record = static function (): void {
            $counter = Globals::meterProvider()
                ->getMeter('batch-size-test')
                ->createCounter('test.batch.counter');

            foreach (range(0, 4) as $slot) {
                $counter->add(1, ['slot' => (string) $slot]);
            }
        };

        // Run 1: control, no variable set.
        $this->runOTel($record);

        $controlCounts = array_map('count', $this->dataPointsPerExport($this->metrics, $metricName));

        self::assertSame(
            [5],
            $controlCounts,
            sprintf(
                'Expected all five data points in a single export (the default is no limit), but the captured exports carried %s.',
                json_encode($controlCounts, JSON_THROW_ON_ERROR),
            ),
        );

        // Run 2: the same recording with the batch limit set.
        $offset = count($this->metrics);
        $this->runOTel($record, 'OTEL_METRIC_EXPORT_MAX_BATCH_SIZE=2');

        $payloads = array_slice($this->metrics, $offset);

        self::assertNotEmpty(
            $payloads,
            'Expected a metric export at shutdown with OTEL_METRIC_EXPORT_MAX_BATCH_SIZE=2.',
        );

        $groups = $this->dataPointsPerExport($payloads, $metricName);
        $counts = array_map('count', $groups);

        self::assertNotEmpty(
            $counts,
            'Expected the metric recorded with OTEL_METRIC_EXPORT_MAX_BATCH_SIZE=2 to be exported.',
        );

        self::assertLessThanOrEqual(
            2,
            max($counts),
            sprintf(
                'OTEL_METRIC_EXPORT_MAX_BATCH_SIZE=2 must not provide more than 2 data points to a single export, but the captured exports carried %s.',
                json_encode($counts, JSON_THROW_ON_ERROR),
            ),
        );

        $slots = [];

        foreach ($groups as $dataPoints) {
            foreach ($dataPoints as $dataPoint) {
                foreach ($dataPoint['attributes'] ?? [] as $attribute) {
                    if ($attribute['key'] === 'slot') {
                        $slots[] = (string) $this->attributeValue($attribute['value'] ?? []);
                    }
                }
            }
        }

        self::assertEqualsCanonicalizing(
            ['0', '1', '2', '3', '4'],
            $slots,
            sprintf(
                'All five recorded attribute sets must still be exported; got slots %s from %d exports carrying %s data points.',
                json_encode($slots, JSON_THROW_ON_ERROR),
                count($counts),
                json_encode($counts, JSON_THROW_ON_ERROR),
            ),
        );
    }

    /**
     * Data points of a metric grouped by the export payload that carried them;
     * payloads that do not carry the metric at all are left out.
     *
     * @param list<string> $payloads
     * @return list<list<array<string, mixed>>>
     */
    private function dataPointsPerExport(array $payloads, string $metricName): array {
        $groups = [];

        foreach ($payloads as $payload) {
            $dataPoints = $this->dataPoints($payload, $metricName);

            if ($dataPoints !== []) {
                $groups[] = $dataPoints;
            }
        }

        return $groups;
    }

    /**
     * OTEL_METRICS_EXPORTER=console must export metrics to stdout.
     */
    #[Group('async')]
    public function testMetricsConsoleExporterWritesToStdout(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $meter = Globals::meterProvider()->getMeter('probe');

                $counter = $meter->createCounter('probe_counter', 'count');
                $counter->add(42);

                delay(0.3);
            },
            'OTEL_METRICS_EXPORTER=console',
        );

        self::assertStringContainsString('probe_counter', $output);
    }
}
