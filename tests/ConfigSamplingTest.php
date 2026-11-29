<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file'), Group('traces')]
final class ConfigSamplingTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Sampling
     * =========================================================================
     */

    public function testAlwaysOnSampler(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                always_on:

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('always-on')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertSame(
            ['always-on'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testAlwaysOffSampler(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                always_off:

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('always-off')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertSame([], $this->traces);
    }

    public function testTraceIdRatioBasedSampler(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                trace_id_ratio_based:
                  ratio: 1.0

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('ratio-one')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertSame(
            ['ratio-one'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testTraceIdRatioBasedSamplerZero(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                trace_id_ratio_based:
                  ratio: 0.0

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('ratio-zero')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertSame([], $this->traces);
    }

    public function testParentBasedSampler(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  root:
                    always_on:

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('parent-based')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertSame(
            ['parent-based'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testParentBasedSamplerRootAlwaysOff(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  root:
                    always_off:

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('parent-based-off')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertSame([], $this->traces);
    }

    public function testParentBasedSamplerRootRatioZeroStillSamplesRemoteChild(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  root:
                    trace_id_ratio_based:
                      ratio: 0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                // Root span: ratio 0 -> dropped.
                $root = $tracer->spanBuilder('dropped-root')->startSpan();
                $root->end();

                /*
                 * Child of a sampled local parent: SpanContext::create()
                 * builds an in-process (local) span context, so the default
                 * local_parent_sampled sampler (always_on) applies.
                 */
                $remoteParent = SpanContext::create(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $child = $tracer
                    ->spanBuilder('kept-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();
                $child->end();
            },
        );

        self::assertSame(
            ['kept-child'],
            $this->spanNames($this->traces[0]),
        );

        /*
         * The child inherits the remote parent's trace id. The captured
         * payload carries it as a hex string (native OTLP/JSON, per the
         * OTLP specification) or as base64 (OTLP/protobuf re-serialized by
         * the harness with the canonical proto3 JSON mapping); see the
         * note on id encoding in OTelEndpointTrait::captureRequestBody().
         */
        $childTraceId = $this->pathFirst(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "kept-child")].traceId',
            'the trace id of span "kept-child"',
        );

        self::assertContainsEquals(
            '4193e569320548f7b71d4c5a750d504c',
            [
                $childTraceId,
                bin2hex(base64_decode($childTraceId, true) ?? ''),
            ],
        );
    }

    #[Group('sampler')]
    public function testRuleBasedSamplerRoutesBySpanKindAndAttributes(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - span_kinds: [client]
                        sampler:
                          always_on:
                      - attribute_values:
                          key: db.system
                          values: [mysql]
                        sampler:
                          always_off:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Matches rule 1 (span kind) -> sampled. */
                $client = $tracer->spanBuilder('rule-client')
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->startSpan();
                $client->end();

                /* Matches rule 2 (attribute value) -> dropped. */
                $mysql = $tracer->spanBuilder('rule-mysql')
                    ->setAttribute('db.system', 'mysql')
                    ->startSpan();
                $mysql->end();

                /* Matches no rule -> dropped. */
                $plain = $tracer->spanBuilder('rule-plain')->startSpan();
                $plain->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['rule-client'],
            $this->spanNames($this->traces[0]),
        );
    }


    #[Group('sampler')]
    public function testAlwaysRecordSamplerRequiresRoot(): void {
        /*
         * "Required parameters: root(Sampler)" (specification_trace_sdk.md
         * lines 668-671), and oc_schema.json:116-117 lists "root" in
         * AlwaysRecordSampler.required.
         *
         * The diagnostic must name the missing child rather than merely report
         * a failure: open-telemetry/sdk has no always_record configuration
         * provider at all, so a bare "creation failed" assertion would pass
         * there for the wrong reason - the documented missing-node gap, not
         * this requirement.
         */
        $this->runOTelConfigExpectingInitError(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                always_record:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('always-record-no-root')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertStringContainsString('always_record', $this->lastStderr);
        self::assertStringContainsString('root', $this->lastStderr);

        self::assertSame([], $this->traces);
    }

    #[Group('sampler')]
    public function testAlwaysRecordSamplerRecordsWithoutReporting(): void
    {
        $out = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                always_record:
                  root:
                    always_off:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('always-record')
                    ->startSpan();

                /*
                 * The delegate sampler drops the span, but always_record
                 * downgrades the decision to record-only: the span still
                 * records attributes and events.
                 */
                echo 'RECORDING=' . var_export($span->isRecording(), true) . "\n";

                $span->setAttribute('kept', 'yes');
                $span->addEvent('an-event');
                $span->end();
            },
        );

        self::assertStringContainsString('RECORDING=true', $out);

        /* Record-only spans are not reported to the exporter. */
        self::assertSame([], $this->traces);
    }

    #[Group('sampler')]
    public function testTraceIdRatioBasedSamplerSamplesOnlyAFractionOfSpans(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                trace_id_ratio_based:
                  ratio: 0.5

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('test');

                for ($i = 0; $i < 100; $i++) {
                    $tracer
                        ->spanBuilder('fraction')
                        ->startSpan()
                        ->end();
                }
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * A ratio between the boundaries samples some, but not all, spans.
         */
        $count = count($this->spanNames($this->traces[0]));

        self::assertNotSame(0, $count);
        self::assertNotSame(100, $count);
    }

    #[Group('sampler')]
    public function testTraceIdRatioBasedSamplerIgnoresParentSampledFlag(): void {
        /*
         * "The TraceIdRatioBased MUST ignore the parent SampledFlag"
         * (specification_trace_sdk.md line 490). Both directions are needed:
         * a ratio of zero drops the child of a sampled parent, and a ratio of
         * one keeps the child of an unsampled parent.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                trace_id_ratio_based:
                  ratio: 0.0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $sampledParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('ratio-zero-under-sampled-parent')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($sampledParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames([]);

        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                trace_id_ratio_based:
                  ratio: 1.0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $unsampledParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::DEFAULT,
                );

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('ratio-one-under-unsampled-parent')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($unsampledParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['ratio-one-under-unsampled-parent']);
    }

    #[Group('sampler')]
    public function testTraceIdRatioBasedSamplerMonotonicAcrossRatios(): void {
        /*
         * "A TraceIdRatioBased sampler with a given sampling probability MUST
         * also sample all traces that any TraceIdRatioBased sampler with a
         * lower sampling probability would sample" (specification_trace_sdk.md
         * lines 510-511).
         *
         * The fixture trace IDs make the comparison non-vacuous: their
         * rightmost 56 bits are 0x2345... and 0x1d4c... (below the rejection
         * thresholds of both ratios), 0x9000... (between the threshold of a
         * ratio of one quarter and that of a ratio of one half), and 0xd0a8...
         * and 0xffff... (above both). That fixture property is a sanity check
         * on the test data, not a normative claim about how an SDK derives
         * randomness from a trace ID.
         */
        $emitFixtureSpans = static function (): void {
            $tracer = Globals::tracerProvider()->getTracer('config-test');

            foreach ([
                'ratio-low-1' => '0123456789abcdef0123456789abcdef',
                'ratio-low-2' => '4193e569320548f7b71d4c5a750d504c',
                'ratio-middle' => '4193e569320548f7b790000000000000',
                'ratio-high-1' => '4193e569320548f7b7d0a8f5e4d3c2b1',
                'ratio-high-2' => 'ffffffffffffffffffffffffffffffff',
            ] as $name => $traceId) {
                /*
                 * A remote parent fixes the trace id, so the decision is made
                 * for a known trace instead of a randomly generated one.
                 */
                $parent = SpanContext::createFromRemoteParent(
                    $traceId,
                    '6e0c63258deeeff4',
                    TraceFlags::DEFAULT,
                );

                $tracer
                    ->spanBuilder($name)
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($parent)))
                    ->startSpan()
                    ->end();
            }
        };

        /*
         * The configuration is identical for every ratio; the ratio this test
         * varies is carried by the environment, so the block below is a
         * document that could be pasted into OTEL_CONFIG_FILE unchanged.
         */
        $ratioConfig = <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                trace_id_ratio_based:
                  ratio: ${env:OTEL_TEST_TRACE_ID_RATIO}
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML;

        /* The lower sampling probability ... */
        $this->runOTelConfig($ratioConfig, $emitFixtureSpans, 'OTEL_TEST_TRACE_ID_RATIO=0.25');
        $lowerRatio = $this->spanNames($this->combinedTracePayload());

        self::assertSame(['ratio-high-1', 'ratio-high-2'], $lowerRatio);

        /* ...then the higher one. The capture accumulates, so the decisions of
         * this run are the names appended after the ones already captured.
         */
        $this->runOTelConfig($ratioConfig, $emitFixtureSpans, 'OTEL_TEST_TRACE_ID_RATIO=0.5');
        $all = $this->spanNames($this->combinedTracePayload());
        $higherRatio = array_slice($all, count($lowerRatio));

        self::assertSame(['ratio-middle', 'ratio-high-1', 'ratio-high-2'], $higherRatio);

        self::assertSame(
            [],
            array_diff($lowerRatio, $higherRatio),
            'A trace sampled at the lower ratio must also be sampled at the higher one.',
        );
        self::assertContains('ratio-middle', $higherRatio);
    }

    #[Group('sampler')]
    public function testRuleBasedSamplerMatchesAttributePatterns(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - attribute_patterns:
                          key: component
                          included: [http-*]
                        sampler:
                          always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Matches the wildcard pattern -> sampled. */
                $http = $tracer->spanBuilder('rule-http')
                    ->setAttribute('component', 'http-client')
                    ->startSpan();
                $http->end();

                /* Does not match the pattern -> dropped. */
                $grpc = $tracer->spanBuilder('rule-grpc')
                    ->setAttribute('component', 'grpc-client')
                    ->startSpan();
                $grpc->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['rule-http'],
            $this->spanNames($this->traces[0]),
        );
    }











    #[Group('async'), Group('jaeger')]
    public function testJaegerRemoteSamplerDialsPlaintextEndpoint(): void
    {
        $configFile = '';
        $this->assertPlaintextGrpcDial(
            static function (int $port) use (&$configFile): array {
                $configFile = sys_get_temp_dir() . '/otel-test-jaeger-' . uniqid() . '.yaml';
                file_put_contents($configFile, <<<'YAML'
                file_format: "1.2"

                tracer_provider:
                  sampler:
                    jaeger_remote/development:
                      endpoint: ${env:OTEL_TEST_JAEGER_REMOTE_ENDPOINT}
                      interval: 50
                  processors:
                    - simple:
                        exporter:
                          console:
                YAML);

                return [
                    'OTEL_CONFIG_FILE' => $configFile,
                    'OTEL_TEST_JAEGER_REMOTE_ENDPOINT' => 'http://127.0.0.1:' . $port,
                ];
            },
            static function (): void {
                /*
                 * Keep the event loop alive past the first 50 ms poll tick;
                 * no span is needed — the sampler polls on its own timer.
                 */
                \Amp\delay(0.5);
            },
        );

        @unlink($configFile);
    }

    public function testParentBasedSamplerHonorsPerParentOriginSamplers(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  root:
                    always_off:
                  remote_parent_sampled:
                    always_on:
                  remote_parent_not_sampled:
                    always_off:
                  local_parent_sampled:
                    always_off:
                  local_parent_not_sampled:
                    always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                // Root span: root sampler is always_off -> dropped.
                $root = $tracer->spanBuilder('root-dropped')->startSpan();
                $root->end();

                /*
                 * Child of a sampled remote parent: the
                 * remote_parent_sampled sampler applies -> kept.
                 */
                $sampledRemoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $remoteChild = $tracer
                    ->spanBuilder('remote-sampled-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($sampledRemoteParent)))
                    ->startSpan();
                $remoteChild->end();

                /*
                 * Child of an unsampled remote parent: the
                 * remote_parent_not_sampled sampler applies -> dropped.
                 */
                $unsampledRemoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504d',
                    '6e0c63258deeeff5',
                );

                $tracer
                    ->spanBuilder('remote-unsampled-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($unsampledRemoteParent)))
                    ->startSpan()
                    ->end();

                /*
                 * Child of a sampled local parent (the kept remote child):
                 * the local_parent_sampled sampler applies -> dropped.
                 */
                $tracer
                    ->spanBuilder('local-sampled-grandchild')
                    ->setParent(Context::getCurrent()->withContextValue($remoteChild))
                    ->startSpan()
                    ->end();

                /*
                 * Child of an unsampled local parent: the
                 * local_parent_not_sampled sampler applies -> kept.
                 */
                $localRoot = $tracer->spanBuilder('local-root')->startSpan();

                $tracer
                    ->spanBuilder('local-unsampled-child')
                    ->setParent(Context::getCurrent()->withContextValue($localRoot))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['remote-sampled-child', 'local-unsampled-child'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('sampler')]
    public function testParentBasedSamplerDefaultsToAlwaysOnForSampledParents(): void {
        /*
         * Only the root sampler is configured; the four per-parent samplers
         * fall back to their spec defaults: always_on for sampled parents
         * (remote and local), always_off for unsampled parents.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  root:
                    always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                // Root span: the configured root sampler (always_on) -> kept.
                $root = $tracer->spanBuilder('root-kept')->startSpan();
                $root->end();

                /*
                 * Child of a sampled remote parent: the default
                 * remote_parent_sampled (always_on) applies -> kept.
                 */
                $sampledRemoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff0',
                    TraceFlags::SAMPLED,
                );

                $remoteChild = $tracer
                    ->spanBuilder('remote-sampled-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($sampledRemoteParent)))
                    ->startSpan();
                $remoteChild->end();

                /*
                 * Child of an unsampled remote parent: the default
                 * remote_parent_not_sampled (always_off) applies -> dropped.
                 */
                $unsampledRemoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff1',
                );

                $tracer
                    ->spanBuilder('remote-unsampled-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($unsampledRemoteParent)))
                    ->startSpan()
                    ->end();

                /*
                 * Grandchild of the sampled remote child: the default
                 * local_parent_sampled (always_on) applies -> kept.
                 */
                $tracer
                    ->spanBuilder('local-sampled-grandchild')
                    ->setParent(Context::getCurrent()->withContextValue($remoteChild))
                    ->startSpan()
                    ->end();

                /*
                 * Child of an unsampled local parent: the default
                 * local_parent_not_sampled (always_off) applies -> dropped.
                 */
                $unsampledLocalParent = SpanContext::create(
                    '4193e569320548f7b71d4c5a750d504d',
                    '6e0c63258deeeff2',
                );

                $tracer
                    ->spanBuilder('local-unsampled-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($unsampledLocalParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['root-kept', 'remote-sampled-child', 'local-sampled-grandchild'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('sampler')]
    public function testParentBasedSamplerWithoutRootDefaultsToAlwaysOn(): void {
        /*
         * oc_schema.json, ParentBasedSampler (lines 2076-2079): "root" is an
         * optional property - "If omitted, always_on is used." Only
         * remote_parent_sampled is configured, so the root sampler must fall
         * back to always_on while the configured child sampler still decides
         * for children of remote parents.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  remote_parent_sampled:
                    always_off:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* No root node configured: the default always_on root applies. */
                $tracer->spanBuilder('root-kept')->startSpan()->end();

                /*
                 * Child of a sampled remote parent: the explicitly configured
                 * remote_parent_sampled (always_off) applies. Without this
                 * span the test could not tell a defaulted root sampler from a
                 * sampler that ignores its configuration altogether.
                 */
                $sampledRemoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $tracer
                    ->spanBuilder('remote-child-dropped')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($sampledRemoteParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['root-kept']);
    }

    #[Group('sampler')]
    public function testRuleBasedSamplerWithoutRulesDropsAllSpans(): void {
        /*
         * A rule-based sampler without a rules list matches nothing: per the
         * spec, "if omitted, no span is sampled".
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('dropped-by-empty-rules')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames([]);
    }

    #[Group('sampler')]
    public function testRuleBasedSamplerRejectsExplicitEmptyRules(): void {
        /*
         * The other half of the requirement asserted by
         * ::testRuleBasedSamplerWithoutRulesDropsAllSpans. oc_schema.json puts
         * "minItems: 1" on ExperimentalComposableRuleBasedSampler.rules (line
         * 558), while the description of that same property keeps the key
         * itself optional (line 562): "If omitted, no span is sampled."
         *
         * Omitting the key is valid and drops every span; present-but-empty is
         * a schema violation and must fail Create.
         */
        $this->runOTelConfigExpectingInitError(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules: []
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('rules-empty')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSame([], $this->traces);
    }

    #[Group('sampler')]
    public function testRuleBasedSamplerMatchesParentOrigin(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - parent: [none]
                        sampler:
                          always_on:
                      - parent: [remote]
                        sampler:
                          always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Matches the parent: [none] rule -> sampled. */
                $root = $tracer->spanBuilder('rule-root')->startSpan();
                $root->end();

                /* Matches the parent: [remote] rule -> sampled. */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $tracer
                    ->spanBuilder('rule-remote-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan()
                    ->end();

                /*
                 * A local parent matches no rule (only none and remote are
                 * listed) -> dropped.
                 */
                $tracer
                    ->spanBuilder('rule-local-child')
                    ->setParent(Context::getCurrent()->withContextValue($root))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['rule-root', 'rule-remote-child'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testRuleBasedSamplerRoutesByRemainingSpanKinds(): void
    {
        /*
         * The span_kinds condition matches every kind except client, which
         * is the only one not listed in the rule.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - span_kinds: [server, producer, consumer, internal]
                        sampler:
                          always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Each listed kind matches the rule -> sampled. */
                foreach ([
                    ['server', SpanKind::KIND_SERVER],
                    ['producer', SpanKind::KIND_PRODUCER],
                    ['consumer', SpanKind::KIND_CONSUMER],
                    ['internal', SpanKind::KIND_INTERNAL],
                ] as [$name, $kind]) {
                    $tracer->spanBuilder($name)
                        ->setSpanKind($kind)
                        ->startSpan()
                        ->end();
                }

                /* The unlisted client kind matches no rule -> dropped. */
                $tracer->spanBuilder('client')
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['server', 'producer', 'consumer', 'internal'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testRuleBasedSamplerMatchesLocalParentOrigin(): void {
        /*
         * The parent: [local] condition matches only children of local
         * (in-process) parents; roots and children of remote parents are
         * dropped.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - parent: [local]
                        sampler:
                          always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* No parent -> matches no rule -> dropped. */
                $root = $tracer->spanBuilder('rule-root')->startSpan();
                $root->end();

                /* Remote parent -> matches no rule -> dropped. */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $tracer
                    ->spanBuilder('rule-remote-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan()
                    ->end();

                /* Local parent -> matches the rule -> sampled. */
                $tracer
                    ->spanBuilder('rule-local-child')
                    ->setParent(Context::getCurrent()->withContextValue($root))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['rule-local-child'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testConfigModeDefaultSamplerIsParentBasedAlwaysOn(): void {
        /*
         * Without a sampler node the default applies: a parent-based
         * sampler with an always_on root. Roots are sampled, and children
         * inherit the decision of their remote parent.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Root span -> sampled by the always_on root. */
                $root = $tracer->spanBuilder('default-root')->startSpan();
                $root->end();

                /* Child of a sampled remote parent -> sampled. */
                $sampledRemote = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $tracer
                    ->spanBuilder('default-remote-sampled')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($sampledRemote)))
                    ->startSpan()
                    ->end();

                /* Child of an unsampled remote parent -> dropped. */
                $unsampledRemote = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504d',
                    '6e0c63258deeeff5',
                    TraceFlags::DEFAULT,
                );

                $tracer
                    ->spanBuilder('default-remote-unsampled')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($unsampledRemote)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['default-root', 'default-remote-sampled'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('sampler')]
    public function testRuleBasedSamplerExcludedAttributePatterns(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - attribute_patterns:
                          key: http.status_code
                          included: ['2*']
                          excluded: ['204']
                        sampler:
                          always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Included by the pattern -> sampled. */
                $ok = $tracer->spanBuilder('status-200')
                    ->setAttribute('http.status_code', '200')
                    ->startSpan();
                $ok->end();

                /* Matches the pattern but is excluded -> dropped. */
                $noContent = $tracer->spanBuilder('status-204')
                    ->setAttribute('http.status_code', '204')
                    ->startSpan();
                $noContent->end();

                /* Not included by the pattern -> dropped. */
                $moved = $tracer->spanBuilder('status-301')
                    ->setAttribute('http.status_code', '301')
                    ->startSpan();
                $moved->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['status-200'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('sampler')]
    public function testCompositeAlwaysOffDropsAllSpans(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  always_off:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('composite-off')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSame([], $this->traces);
    }

    #[Group('sampler')]
    public function testCompositeAlwaysOnSamplesAllSpans(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('composite-on')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSame(
            ['composite-on'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('async'), Group('jaeger')]
    public function testJaegerRemoteInitialSamplerAppliesWhileBackendUnreachable(): void {
        /*
         * While the Jaeger backend cannot be reached, the configured initial
         * sampler makes the sampling decisions: with always_on, spans are
         * exported even though every poll fails.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                jaeger_remote/development:
                  endpoint: http://127.0.0.1:1
                  interval: 50
                  initial_sampler:
                    always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                // Let a few polls fail against the closed port.
                \Amp\delay(0.3);

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('initial-sampled')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['initial-sampled']);
    }

    #[Group('async'), Group('jaeger')]
    public function testJaegerRemoteSamplerInitializesWithoutExplicitInterval(): void {
        /*
         * Without an explicit interval, the spec default of 60 seconds
         * applies: the SDK must initialize cleanly and fall back to the
         * initial sampler while the (unreachable) backend is polled on that
         * schedule.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                jaeger_remote/development:
                  endpoint: http://127.0.0.1:1
                  initial_sampler:
                    always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                // Let a poll attempt fail against the closed port.
                \Amp\delay(0.3);

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('jaeger-default-interval')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['jaeger-default-interval']);
    }

    #[Group('sampler')]
    public function testTraceIdRatioBasedSamplerWarnsWhenUsedAsChildSampler(): void {
        /*
         * "Compatibility warnings for TraceIdRatioBased sampler": when this
         * sampler observes a non-empty parent span context, ie when it is used
         * not as a root sampler, the SDK SHOULD emit "a warning such as" the
         * quoted sentence. The sentence is an example, so neither its wording
         * nor the number of occurrences is asserted - only that a warning is
         * emitted, ie more warnings than a run that must not produce any.
         *
         * Both runs use one and the same configuration, which places the ratio
         * sampler in the root position AND in a child position. The first run
         * creates a root span only: the sampler then runs as the root sampler
         * and no warning is due (negative control). The second run creates a
         * child of a sampled remote parent, which parent_based routes to its
         * remote_parent_sampled delegate, ie the ratio sampler - now queried
         * with a non-empty parent span context.
         *
         * A plain "no warning at all" assertion is not usable here: the
         * open-telemetry/sdk configuration layer logs an unrelated warning about
         * the 1.2 file format on every configuration run, so the control is a
         * same-configuration baseline rather than zero.
         */
        $config = <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                parent_based:
                  root:
                    trace_id_ratio_based:
                      ratio: 1.0
                  remote_parent_sampled:
                    trace_id_ratio_based:
                      ratio: 1.0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML;

        $this->runOTelConfig(
            $config,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('ratio-as-root')
                    ->startSpan()
                    ->end();
            },
        );

        /* The root-position instance was used, and sampled. */
        self::assertSpanNames(['ratio-as-root']);

        $rootPosition = self::warningCount($this->lastStderr);

        $this->runOTelConfig(
            $config,
            static function (): void {
                /*
                 * No OpenTelemetry tracestate: with `ot=` carrying `th` or
                 * `rv`, a sampler may instead take the more direct variant the
                 * spec allows when a ProbabilitySampler parent is in use.
                 */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('ratio-as-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['ratio-as-root', 'ratio-as-child']);

        self::assertGreaterThan(
            $rootPosition,
            self::warningCount($this->lastStderr),
            'Expected a warning about the ratio sampler operating as a child sampler, above the same-configuration baseline.',
        );
    }

    #[Group('sampler')]
    public function testProbabilitySamplerWarnsWhenTraceRandomFlagIsNotSet(): void {
        /*
         * "Compatibility warnings for ProbabilitySampler": when a probability
         * sampler makes a decision for a non-root span using TraceID randomness
         * while the Trace random flag was not set, the SDK SHOULD issue a
         * warning statement in its log; the quoted sentence is given "as an
         * example" only, so it is not asserted, and neither is the number of
         * occurrences.
         *
         * Both runs use the identical configuration and the same child position;
         * only the parent span context differs. The control parent carries the
         * Trace random flag, which confirms trace randomness; the trigger parent
         * carries neither that flag nor an explicit `rv` randomness value, so
         * the sampler has to presume the TraceID is random and decides from its
         * rightmost 56 bits. A ratio of one samples the span in either case, so
         * both runs must export - only the warning differs.
         */
        $config = <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                probability/development:
                  ratio: 1.0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML;

        $this->runOTelConfig(
            $config,
            static function (): void {
                $randomParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                );

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('probability-random-flag')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($randomParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['probability-random-flag']);

        $confirmedRandomness = self::warningCount($this->lastStderr);

        $this->runOTelConfig(
            $config,
            static function (): void {
                $unconfirmedParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('probability-no-random-flag')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($unconfirmedParent)))
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSpanNames(['probability-random-flag', 'probability-no-random-flag']);

        self::assertGreaterThan(
            $confirmedRandomness,
            self::warningCount($this->lastStderr),
            'Expected a warning about presuming TraceID randomness while the Trace random flag was not set, above the same-configuration baseline.',
        );
    }

    /**
     * Number of warning-level self-diagnostics in the captured stderr of the
     * child process. tbachert/otel-sdk logs through a Monolog channel named
     * "otel" ("otel.WARNING: ..."), while open-telemetry/sdk writes its PSR-3
     * level through its default log writer ("OpenTelemetry: [warning] ...");
     * only the level marker is matched, so that the tests assert that a warning
     * is emitted rather than freezing either SDK wording. Counting - instead of
     * merely detecting - lets a test compare a triggering run against a run of
     * the identical configuration that must not warn.
     */
    private static function warningCount(string $stderr): int {
        return (int) preg_match_all('/otel\.warning|\[warning\]/i', $stderr);
    }

    /**
     * Emits the given span context as a JSON line on stdout, for assertions
     * in the parent process.
     */
    private static function emitSpanContext(object $spanContext): void {
        $traceState = $spanContext->getTraceState();

        fwrite(STDOUT, json_encode([
            'trace_id' => $spanContext->getTraceId(),
            'flags' => $spanContext->getTraceFlags(),
            'ot' => $traceState === null ? null : $traceState->get('ot'),
            'tracestate' => $traceState === null ? null : (string) $traceState,
        ]) . "\n");
    }
}
