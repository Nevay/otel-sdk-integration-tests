<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\ObserverInterface;
use function Amp\delay;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file'), Group('metrics')]
final class ConfigMetricPipelineTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Pipeline & collection cycles
     * =========================================================================
     */

    #[Group('async')]
    public function testMetricsPipelineExportsMultipleInstrumentsAcrossMultipleCollectionCycles(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: service.name
                  value: metrics-pipeline-test
                - name: service.version
                  value: 1.0.0
                - name: deployment.environment
                  value: test

            meter_provider:
              readers:
                - periodic:
                    interval: 250
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $meter = Globals::meterProvider()->getMeter(
                    'metrics-test',
                    '1.2.3',
                );

                $requests = $meter->createCounter(
                    'http.server.requests',
                    'requests',
                    'Number of HTTP requests',
                );

                $activeRequests = $meter->createUpDownCounter(
                    'http.server.active_requests',
                    'requests',
                    'Number of active HTTP requests',
                );

                $duration = $meter->createHistogram(
                    'http.server.duration',
                    'ms',
                    'Duration of HTTP requests',
                );

                /*
                 * Cycle 1
                 *
                 * Counter:
                 *   GET /users    = 5
                 *   POST /users   = 2
                 *
                 * UpDownCounter:
                 *   instance-1    = 10
                 *
                 * Histogram:
                 *   GET /users    = 10, 25
                 */
                $requests->add(5, [
                    'http.method' => 'GET',
                    'http.route' => '/users',
                    'http.status_code' => 200,
                ]);

                $requests->add(2, [
                    'http.method' => 'POST',
                    'http.route' => '/users',
                    'http.status_code' => 201,
                ]);

                $activeRequests->add(10, [
                    'service.instance.id' => 'instance-1',
                ]);

                $duration->record(10, [
                    'http.method' => 'GET',
                    'http.route' => '/users',
                ]);

                $duration->record(25, [
                    'http.method' => 'GET',
                    'http.route' => '/users',
                ]);

                delay(0.4);

                /*
                 * Cycle 2
                 *
                 * Counter:
                 *   GET /users    = 5 + 3 = 8
                 *   POST /users   = 2
                 *   GET /health   = 1
                 *
                 * UpDownCounter:
                 *   instance-1    = 10 - 4 = 6
                 *
                 * Histogram:
                 *   GET /users    = 10, 25, 50
                 *   GET /health   = 100
                 */
                $requests->add(3, [
                    'http.method' => 'GET',
                    'http.route' => '/users',
                    'http.status_code' => 200,
                ]);

                $requests->add(1, [
                    'http.method' => 'GET',
                    'http.route' => '/health',
                    'http.status_code' => 200,
                ]);

                $activeRequests->add(-4, [
                    'service.instance.id' => 'instance-1',
                ]);

                $duration->record(50, [
                    'http.method' => 'GET',
                    'http.route' => '/users',
                ]);

                $duration->record(100, [
                    'http.method' => 'GET',
                    'http.route' => '/health',
                ]);

                delay(0.4);

                /*
                 * Cycle 3
                 *
                 * Counter:
                 *   GET /users    = 8
                 *   POST /users   = 2
                 *   GET /health   = 1
                 *   DELETE /users = 10
                 *
                 * UpDownCounter:
                 *   instance-1    = 6 - 6 = 0
                 *
                 * Histogram:
                 *   GET /users     = 10, 25, 50
                 *   GET /health    = 100
                 *   DELETE /users  = 5
                 */
                $requests->add(10, [
                    'http.method' => 'DELETE',
                    'http.route' => '/users/{id}',
                    'http.status_code' => 204,
                ]);

                $activeRequests->add(-6, [
                    'service.instance.id' => 'instance-1',
                ]);

                $duration->record(5, [
                    'http.method' => 'DELETE',
                    'http.route' => '/users/{id}',
                ]);

                delay(0.4);

                echo 'done';
            },
        );

        self::assertSame('done', $output);

        /*
         * With a 250 ms reader interval and 400 ms delays, we expect
         * multiple completed collection/export cycles.
         */
        self::assertGreaterThanOrEqual(
            2,
            count($this->metrics),
            'Expected multiple periodic metric exports.',
        );

        /*
         * We expect the final export to contain all cumulative data.
         */
        $payload = $this->metrics[array_key_last($this->metrics)];

        /*
         * Resource.
         *
         * Other instrumentation may contribute metrics, so we only
         * assert the resource attributes relevant to this test.
         */
        self::assertSame(
            'metrics-pipeline-test',
            $this->resourceAttribute(
                $payload,
                'service.name',
                '$.resourceMetrics[*].resource',
            ),
        );

        self::assertSame(
            '1.0.0',
            $this->resourceAttribute(
                $payload,
                'service.version',
                '$.resourceMetrics[*].resource',
            ),
        );

        self::assertSame(
            'test',
            $this->resourceAttribute(
                $payload,
                'deployment.environment',
                '$.resourceMetrics[*].resource',
            ),
        );

        /*
         * Instrumentation scope.
         *
         * Find the scope belonging specifically to our metric rather
         * than asserting against all scopes in the payload.
         */
        $scope = $this->scopeForMetric(
            $payload,
            'http.server.requests',
        );

        self::assertSame(
            'metrics-test',
            $scope['name'],
        );

        self::assertSame(
            '1.2.3',
            $scope['version'],
        );

        /*
         * Counter metadata.
         */
        $requests = $this->metric(
            $payload,
            'http.server.requests',
        );

        self::assertSame(
            'Number of HTTP requests',
            $requests['description'],
        );

        self::assertSame(
            'requests',
            $requests['unit'],
        );

        /*
         * Counter series.
         *
         * Counters are cumulative, so the final export must contain
         * the sum of all additions made during the process.
         */
        self::assertSame(
            '8',
            $this->dataPoint(
                $payload,
                'http.server.requests',
                [
                    'http.method' => 'GET',
                    'http.route' => '/users',
                    'http.status_code' => '200',
                ],
            )['asInt'],
        );

        self::assertSame(
            '2',
            $this->dataPoint(
                $payload,
                'http.server.requests',
                [
                    'http.method' => 'POST',
                    'http.route' => '/users',
                    'http.status_code' => '201',
                ],
            )['asInt'],
        );

        self::assertSame(
            '1',
            $this->dataPoint(
                $payload,
                'http.server.requests',
                [
                    'http.method' => 'GET',
                    'http.route' => '/health',
                    'http.status_code' => '200',
                ],
            )['asInt'],
        );

        self::assertSame(
            '10',
            $this->dataPoint(
                $payload,
                'http.server.requests',
                [
                    'http.method' => 'DELETE',
                    'http.route' => '/users/{id}',
                    'http.status_code' => '204',
                ],
            )['asInt'],
        );

        /*
         * UpDownCounter.
         *
         * 10 - 4 - 6 = 0
         */
        self::assertSame(
            '0',
            $this->dataPoint(
                $payload,
                'http.server.active_requests',
                [
                    'service.instance.id' => 'instance-1',
                ],
            )['asInt'],
        );

        /*
         * Histogram: GET /users.
         *
         * Five observations:
         *
         *   10 + 25 + 50 = 85
         */
        $usersDuration = $this->dataPoint(
            $payload,
            'http.server.duration',
            [
                'http.method' => 'GET',
                'http.route' => '/users',
            ],
            'histogram',
        );

        self::assertSame(
            '3',
            $usersDuration['count'],
        );

        self::assertSame(
            85,
            $usersDuration['sum'],
        );

        self::assertSame(
            10,
            $usersDuration['min'],
        );

        self::assertSame(
            50,
            $usersDuration['max'],
        );

        /*
         * Histogram: GET /health.
         */
        $healthDuration = $this->dataPoint(
            $payload,
            'http.server.duration',
            [
                'http.method' => 'GET',
                'http.route' => '/health',
            ],
            'histogram',
        );

        self::assertSame(
            '1',
            $healthDuration['count'],
        );

        self::assertSame(
            100,
            $healthDuration['sum'],
        );

        self::assertSame(
            100,
            $healthDuration['min'],
        );

        self::assertSame(
            100,
            $healthDuration['max'],
        );

        /*
         * Histogram: DELETE /users/{id}.
         */
        $deleteDuration = $this->dataPoint(
            $payload,
            'http.server.duration',
            [
                'http.method' => 'DELETE',
                'http.route' => '/users/{id}',
            ],
            'histogram',
        );

        self::assertSame(
            '1',
            $deleteDuration['count'],
        );

        self::assertSame(
            5,
            $deleteDuration['sum'],
        );

        self::assertSame(
            5,
            $deleteDuration['min'],
        );

        self::assertSame(
            5,
            $deleteDuration['max'],
        );
    }

    #[Group('async')]
    public function testMetricsPipelineKeepsMetricSeriesSeparateByAttributes(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 250
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $meter = Globals::meterProvider()->getMeter('attributes-test');

                $counter = $meter->createCounter(
                    'jobs.processed',
                    'jobs',
                    'Number of processed jobs',
                );

                // Collection 1.
                $counter->add(10, [
                    'queue' => 'default',
                    'worker' => 'worker-1',
                ]);

                $counter->add(20, [
                    'queue' => 'default',
                    'worker' => 'worker-2',
                ]);

                $counter->add(30, [
                    'queue' => 'priority',
                    'worker' => 'worker-1',
                ]);

                delay(0.3);

                // Collection 2.
                $counter->add(5, [
                    'queue' => 'default',
                    'worker' => 'worker-1',
                ]);

                $counter->add(40, [
                    'queue' => 'priority',
                    'worker' => 'worker-2',
                ]);

                delay(0.3);

                echo json_encode([
                    'completed' => true,
                ], JSON_THROW_ON_ERROR);
            },
        );

        $result = json_decode(
            $output,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertTrue($result['completed']);

        self::assertGreaterThanOrEqual(
            2,
            count($this->metrics),
            'Expected multiple periodic metric exports.',
        );

        $payload = $this->lastMetricExport();

        self::assertSame(
            '15',
            $this->dataPoint(
                $payload,
                'jobs.processed',
                [
                    'queue' => 'default',
                    'worker' => 'worker-1',
                ],
            )['asInt'],
        );

        self::assertSame(
            '20',
            $this->dataPoint(
                $payload,
                'jobs.processed',
                [
                    'queue' => 'default',
                    'worker' => 'worker-2',
                ],
            )['asInt'],
        );

        self::assertSame(
            '30',
            $this->dataPoint(
                $payload,
                'jobs.processed',
                [
                    'queue' => 'priority',
                    'worker' => 'worker-1',
                ],
            )['asInt'],
        );

        self::assertSame(
            '40',
            $this->dataPoint(
                $payload,
                'jobs.processed',
                [
                    'queue' => 'priority',
                    'worker' => 'worker-2',
                ],
            )['asInt'],
        );
    }

    #[Group('async')]
    public function testMetricsPipelineExportsHistogramAggregationAcrossCollections(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 250
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $meter = Globals::meterProvider()->getMeter('histogram-test');

                $histogram = $meter->createHistogram(
                    'request.duration',
                    'ms',
                    'Request duration',
                );

                // Collection 1.
                $histogram->record(5, [
                    'route' => '/users',
                ]);

                $histogram->record(10, [
                    'route' => '/users',
                ]);

                $histogram->record(20, [
                    'route' => '/users',
                ]);

                delay(0.3);

                // Collection 2.
                $histogram->record(50, [
                    'route' => '/users',
                ]);

                $histogram->record(100, [
                    'route' => '/users',
                ]);

                $histogram->record(15, [
                    'route' => '/health',
                ]);

                delay(0.3);

                echo json_encode([
                    'completed' => true,
                ], JSON_THROW_ON_ERROR);
            },
        );

        $result = json_decode(
            $output,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertTrue($result['completed']);

        self::assertGreaterThanOrEqual(
            2,
            count($this->metrics),
            'Expected multiple periodic metric exports.',
        );

        $payload = $this->lastMetricExport();

        $metric = $this->metric(
            $payload,
            'request.duration',
        );

        self::assertSame(
            'Request duration',
            $metric['description'],
        );

        self::assertSame(
            'ms',
            $metric['unit'],
        );

        $users = $this->dataPoint(
            $payload,
            'request.duration',
            ['route' => '/users'],
            'histogram',
        );

        self::assertSame('5', $users['count']);
        self::assertSame(185, $users['sum']);
        self::assertSame(5, $users['min']);
        self::assertSame(100, $users['max']);

        $health = $this->dataPoint(
            $payload,
            'request.duration',
            ['route' => '/health'],
            'histogram',
        );

        self::assertSame('1', $health['count']);
        self::assertSame(15, $health['sum']);
        self::assertSame(15, $health['min']);
        self::assertSame(15, $health['max']);
    }

    #[Group('async')]
    public function testMetricsGaugeExportsLastValuePerCollection(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 200
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $gauge = Globals::meterProvider()
                    ->getMeter('gauge-test')
                    ->createGauge('probe.gauge');

                $gauge->record(1);

                delay(0.35);

                $gauge->record(9);

                delay(0.35);

                echo 'done';
            },
        );

        self::assertSame('done', $output);

        $exports = [];

        foreach ($this->metrics as $payload) {
            $dataPoints = $this->dataPoints(
                $payload,
                'probe.gauge',
                'gauge',
            );

            if ($dataPoints !== []) {
                $exports[] = $dataPoints[0];
            }
        }

        $exports = $this->sortByCollectionTime($exports);

        self::assertGreaterThanOrEqual(
            2,
            count($exports),
            'Expected the gauge to be exported in multiple collection cycles.',
        );

        /*
         * The first collection happens before the second record, so it
         * must report the first recorded value...
         */
        self::assertSame('1', $exports[0]['asInt']);

        /*
         * ...and every subsequent collection reports the latest value,
         * even when no new record was made.
         */
        foreach (array_slice($exports, 1) as $export) {
            self::assertSame('9', $export['asInt']);
        }
    }

    #[Group('async')]
    public function testMultipleMetersProduceSeparateScopesInOneExport(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 200
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $meterA = Globals::meterProvider()->getMeter(
                    'meter-a',
                    '1.0.0',
                );
                $meterB = Globals::meterProvider()->getMeter(
                    'meter-b',
                    '2.0.0',
                );

                $meterA->createCounter('scope.a')->add(1);
                $meterB->createCounter('scope.b')->add(2);

                delay(0.35);

                echo 'done';
            },
        );

        self::assertSame('done', $output);

        $payload = $this->lastMetricExport();

        /*
         * Auto-instrumentation can add its own instrumentation scope to
         * the same export (the Revolt adapter, for example, ships an
         * observable up-down counter), so every scope assertion filters
         * to the scopes of the two meters under test instead of
         * asserting on the complete export.
         */
        $testedScopes = '$.resourceMetrics[*].scopeMetrics[?(@.scope.name == "meter-a" || @.scope.name == "meter-b")]';

        /*
         * Each meter maps to its own scopeMetrics entry, keeping its
         * name and version.
         */
        $scopes = $this->path($payload, $testedScopes . '.scope');

        self::assertCount(2, $scopes);

        $scopeNames = array_column($scopes, 'name');
        $scopeVersions = array_column($scopes, 'version');

        self::assertSame(['1.0.0', '2.0.0'], $scopeVersions);
        self::assertContains('meter-a', $scopeNames);
        self::assertContains('meter-b', $scopeNames);

        /*
         * Each metric is only reported by the scope of its own meter.
         */
        $metricScopes = [];

        foreach ($this->path($payload, $testedScopes) as $scopeMetric) {
            foreach ($scopeMetric['metrics'] ?? [] as $metric) {
                $metricScopes[$metric['name']] = $scopeMetric['scope']['name'];
            }
        }

        self::assertSame('meter-a', $metricScopes['scope.a']);
        self::assertSame('meter-b', $metricScopes['scope.b']);
    }

    #[Group('async')]
    public function testUpDownCounterExportsNonMonotonicSum(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 200
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $active = Globals::meterProvider()
                    ->getMeter('updown-test')
                    ->createUpDownCounter('active.requests');

                $active->add(5);

                delay(0.25);

                $active->add(-2);

                delay(0.3);

                echo 'done';
            },
        );

        self::assertSame('done', $output);

        $exports = [];

        foreach ($this->metrics as $payload) {
            $dataPoints = $this->dataPoints(
                $payload,
                'active.requests',
            );

            if ($dataPoints !== []) {
                $exports[] = $dataPoints[0];
            }
        }

        $values = array_map(
            static fn(array $export): string => $export['asInt'],
            $this->sortByCollectionTime($exports),
        );

        self::assertNotEmpty($values);

        /*
         * The cumulative sum includes the negative addition, so the
         * final collection reports the net value 5 + (-2) = 3.
         */
        self::assertSame('3', $values[array_key_last($values)]);

        /*
         * Only the two intermediate totals can be observed...
         */
        foreach ($values as $value) {
            self::assertContains($value, ['5', '3']);
        }

        /*
         * ...and a cumulative sum only ever decreases here once the
         * negative addition has been made.
         */
        if (in_array('5', $values, true) && in_array('3', $values, true)) {
            self::assertLessThan(
                array_search('3', $values, true),
                array_search('5', $values, true),
            );
        }
    }

    #[Group('async')]
    public function testObservableCounterExportsCumulativeObservedValue(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 200
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $counter = Globals::meterProvider()
                    ->getMeter('observable-test')
                    ->createObservableCounter('obs.counter');

                /*
                 * The callback runs once per collection cycle and reports
                 * a growing cumulative value.
                 */
                $counter->observe(
                    static function (ObserverInterface $observer): void {
                        static $value = 0;
                        $value += 10;
                        $observer->observe($value);
                    },
                );

                delay(0.5);

                echo 'done';
            },
        );

        self::assertSame('done', $output);

        $exports = [];

        foreach ($this->metrics as $payload) {
            $dataPoints = $this->dataPoints(
                $payload,
                'obs.counter',
            );

            if ($dataPoints !== []) {
                $exports[] = $dataPoints[0];
            }
        }

        $values = array_map(
            static fn(array $export): int => (int) $export['asInt'],
            $this->sortByCollectionTime($exports),
        );

        self::assertGreaterThanOrEqual(2, count($values));

        /*
         * Every collection cycle observes the next cumulative value.
         */
        foreach ($values as $index => $value) {
            self::assertSame(10 * ($index + 1), $value);
        }

        /*
         * Observable counters are monotonic sums.
         */
        $metric = $this->metric($this->lastMetricExport(), 'obs.counter');

        self::assertTrue($metric['sum']['isMonotonic']);
    }

    #[Group('async')]
    public function testObservableGaugeExportsObservedValue(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 200
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $gauge = Globals::meterProvider()
                    ->getMeter('observable-test')
                    ->createObservableGauge('obs.gauge');

                $gauge->observe(
                    static function (ObserverInterface $observer): void {
                        $observer->observe(42);
                    },
                );

                delay(0.5);

                echo 'done';
            },
        );

        self::assertSame('done', $output);

        $exports = [];

        foreach ($this->metrics as $payload) {
            $dataPoints = $this->path(
                $payload,
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "obs.gauge")].gauge.dataPoints[*]',
            );

            if ($dataPoints !== []) {
                $exports[] = $dataPoints[0];
            }
        }

        self::assertGreaterThanOrEqual(2, count($exports));

        /*
         * The observed value is reported in every collection cycle.
         */
        foreach ($exports as $export) {
            self::assertSame('42', $export['asInt']);
        }
    }

    /*
     * What a collection carries over to the next one depends on the point kind
     * (metrics/sdk.md:1481-1489, with the accumulation rule for asynchronous
     * instruments at :872):
     *
     * - A synchronous counter contributes recorded measurements. Under
     *   cumulative temporality its series MUST keep appearing in every
     *   collection, with a startTimeUnixNano that does not change; under delta
     *   temporality it MUST only appear in the collection that consumed the
     *   measurement.
     * - An asynchronous counter contributes what its callback observed for the
     *   current collection: an attribute set observed in an earlier collection
     *   is not re-aggregated, so the metric stream moves to the newly observed
     *   attribute set.
     *
     * The scenario records 7 with {k:a} once and then idles, while the async
     * callback observes {k:first} on its first invocation only and {k:later}
     * on every later one. MeterProvider::forceFlush() drives the collections,
     * so their number does not depend on the reader's own schedule.
     */
    public function testCrossCollectionPersistenceDiffersBetweenSynchronousAndAsynchronousPoints(): void
    {
        $scenario = static function (): void {
            $meter = Globals::meterProvider()->getMeter('persistence-test');

            $meter->createCounter('persist.sync.counter')
                ->add(7, ['k' => 'a']);

            $meter->createObservableCounter('persist.async.counter')
                ->observe(
                    static function (ObserverInterface $observer): void {
                        static $observations = 0;
                        $observations++;

                        if ($observations === 1) {
                            $observer->observe(1, ['k' => 'first']);
                        } else {
                            $observer->observe($observations, ['k' => 'later']);
                        }
                    },
                );

            for ($cycle = 0; $cycle < 3; $cycle++) {
                Globals::meterProvider()->forceFlush();

                delay(0.05);
            }

            echo 'done';
        };

        /*
         * Cumulative preference.
         */
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
                        temporality_preference: cumulative
            YAML,
            $scenario,
        );

        self::assertSame('done', $output);

        /*
         * The async metric is observed in every collection, so its collections
         * are the timeline the synchronous metric is compared against.
         */
        $collections = $this->collectionsOf('persist.async.counter');
        $times = array_keys($collections);

        self::assertGreaterThanOrEqual(
            3,
            count($times),
            'Expected the metrics to be exported by multiple collection cycles.',
        );

        $sync = $this->collectionsOf('persist.sync.counter');
        $recorded = self::seriesKey(['k' => 'a']);
        $start = null;

        foreach ($times as $index => $time) {
            $point = $sync[$time][$recorded] ?? null;

            self::assertNotNull(
                $point,
                sprintf(
                    'Collection %d no longer carries the synchronous counter series under cumulative temporality.',
                    $index + 1,
                ),
            );

            self::assertSame('7', $point['asInt']);

            $start ??= (string) $point['startTimeUnixNano'];

            self::assertSame(
                $start,
                (string) $point['startTimeUnixNano'],
                sprintf(
                    'The startTimeUnixNano of the cumulative series changed in collection %d.',
                    $index + 1,
                ),
            );
        }

        $first = self::seriesKey(['k' => 'first']);
        $later = self::seriesKey(['k' => 'later']);

        self::assertArrayHasKey(
            $first,
            $collections[$times[0]],
            'The first collection does not carry the attribute set observed by the callback.',
        );

        foreach (array_slice($times, 1) as $index => $time) {
            self::assertArrayNotHasKey(
                $first,
                $collections[$time],
                sprintf(
                    'Collection %d re-aggregated an attribute set the callback observed in an earlier collection.',
                    $index + 2,
                ),
            );

            self::assertArrayHasKey(
                $later,
                $collections[$time],
                sprintf(
                    'Collection %d does not carry the attribute set the callback observed for it.',
                    $index + 2,
                ),
            );
        }

        /*
         * Delta preference. Captures are not reset between runs of one test
         * method, so they are reset here.
         */
        $this->metrics = [];

        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
                        temporality_preference: delta
            YAML,
            $scenario,
        );

        self::assertSame('done', $output);

        $collections = $this->collectionsOf('persist.async.counter');
        $times = array_keys($collections);

        self::assertGreaterThanOrEqual(
            3,
            count($times),
            'Expected the metrics to be exported by multiple collection cycles.',
        );

        $sync = $this->collectionsOf('persist.sync.counter');

        self::assertArrayHasKey(
            $times[0],
            $sync,
            'The first collection does not carry the recorded measurement.',
        );

        self::assertSame(
            '7',
            $sync[$times[0]][$recorded]['asInt'] ?? null,
        );

        foreach (array_slice($times, 1) as $index => $time) {
            self::assertArrayNotHasKey(
                $time,
                $sync,
                sprintf(
                    'Collection %d carries the synchronous counter, although delta temporality only exports measurements recorded since the previous collection.',
                    $index + 2,
                ),
            );
        }

        self::assertArrayHasKey(
            $first,
            $collections[$times[0]],
            'The first collection does not carry the attribute set observed by the callback.',
        );

        foreach (array_slice($times, 1) as $index => $time) {
            self::assertArrayNotHasKey(
                $first,
                $collections[$time],
                sprintf(
                    'Collection %d re-aggregated an attribute set the callback observed in an earlier collection.',
                    $index + 2,
                ),
            );

            self::assertArrayHasKey(
                $later,
                $collections[$time],
                sprintf(
                    'Collection %d does not carry the attribute set the callback observed for it.',
                    $index + 2,
                ),
            );
        }
    }

    public function testDefaultHistogramUsesSpecBoundaries(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 200
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
            YAML,
            static function (): void {
                $histogram = Globals::meterProvider()
                    ->getMeter('test')
                    ->createHistogram('duration');

                $histogram->record(7);
            },
        );

        self::assertNotEmpty($this->metrics);

        $dataPoint = $this->dataPoint(
            $this->lastMetricExport(),
            'duration',
            [],
            'histogram',
        );

        /*
         * Without explicit boundaries, the SDK uses the specification's
         * default explicit bucket histogram boundaries.
         */
        self::assertEquals(
            [0, 5, 10, 25, 50, 75, 100, 250, 500, 750, 1000, 2500, 5000, 7500, 10000],
            $dataPoint['explicitBounds'],
        );

        /*
         * The recorded value falls into the (5.0, 10.0] bucket.
         */
        self::assertSame('1', $dataPoint['bucketCounts'][2]);
    }

    /*
     * The ExplicitBucketBoundaries advisory parameter applies whenever the
     * explicit bucket histogram aggregation is used: it MUST be used when no
     * view matches the instrument, and also when a matching view selects the
     * default aggregation, while a view that specifies explicit bucket
     * histogram aggregation itself - with or without boundaries - MUST take
     * precedence over the advisory parameter.
     */
    public function testAdvisoryExplicitBucketBoundariesAreUsedUnlessAViewSpecifiesTheAggregation(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}

              views:
                - selector:
                    instrument_name: advisory.default.histogram
                  stream:
                    aggregation:
                      default:

                - selector:
                    instrument_name: advisory.overridden.histogram
                  stream:
                    aggregation:
                      explicit_bucket_histogram:
                        boundaries:
                          - 10
                          - 100
            YAML,
            static function (): void {
                $meter = Globals::meterProvider()->getMeter('advisory-test');

                /*
                 * All three instruments carry the same advisory boundaries;
                 * only the view configuration differs.
                 */
                $advisory = ['ExplicitBucketBoundaries' => [1, 2, 4]];

                foreach (
                    [
                        'advisory.unmatched.histogram',
                        'advisory.default.histogram',
                        'advisory.overridden.histogram',
                    ] as $name
                ) {
                    $meter->createHistogram($name, 'ms', null, $advisory)->record(3);
                }
            },
        );

        self::assertNotEmpty($this->metrics);

        $payload = $this->lastMetricExport();

        /*
         * No view matches the instrument: the advisory boundaries are used.
         */
        self::assertEquals(
            [1, 2, 4],
            $this->dataPoint(
                $payload,
                'advisory.unmatched.histogram',
                [],
                'histogram',
            )['explicitBounds'],
        );

        /*
         * A matching view that selects the default aggregation keeps the
         * advisory boundaries.
         */
        self::assertEquals(
            [1, 2, 4],
            $this->dataPoint(
                $payload,
                'advisory.default.histogram',
                [],
                'histogram',
            )['explicitBounds'],
        );

        /*
         * A matching view with its own explicit bucket histogram aggregation
         * takes precedence over the advisory parameter.
         */
        self::assertEquals(
            [10, 100],
            $this->dataPoint(
                $payload,
                'advisory.overridden.histogram',
                [],
                'histogram',
            )['explicitBounds'],
        );
    }

    /*
     * =========================================================================
     * Collection helpers
     * =========================================================================
     */

    /**
     * The collections of one metric contained in the captured exports, ordered
     * by collection time: collection time => attribute set (see seriesKey())
     * => data point. A collection is what a single Collect() produced - all of
     * its data points carry the same timeUnixNano - while the export requests
     * carrying them may still arrive out of order.
     *
     * @return array<int, array<string, array<string, mixed>>>
     */
    private function collectionsOf(string $metricName): array {
        $collections = [];

        foreach ($this->metrics as $payload) {
            foreach ($this->dataPoints($payload, $metricName) as $point) {
                $attributes = [];

                foreach ($point['attributes'] ?? [] as $attribute) {
                    $attributes[$attribute['key']] = $this->attributeValue($attribute['value'] ?? []);
                }

                $collections[(int) $point['timeUnixNano']][self::seriesKey($attributes)] = $point;
            }
        }

        ksort($collections);

        return $collections;
    }

    /**
     * Canonical key of an attribute set, as used by collectionsOf().
     *
     * @param array<non-empty-string, mixed> $attributes
     */
    private static function seriesKey(array $attributes): string {
        ksort($attributes);

        return json_encode($attributes, JSON_THROW_ON_ERROR);
    }
}
