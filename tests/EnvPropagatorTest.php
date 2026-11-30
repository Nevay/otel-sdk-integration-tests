<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('env'), Group('propagation')]
final class EnvPropagatorTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Propagators
     * =========================================================================
     */

    public function testPropagatorsEnvironmentVariableConfiguresTraceContextAndBaggage(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $traceId = '0123456789abcdef0123456789abcdef';
                $spanId = '0123456789abcdef';

                $carrier = [
                    'traceparent' => sprintf(
                        '00-%s-%s-01',
                        $traceId,
                        $spanId,
                    ),
                    'baggage' => 'test-key=test-value',
                ];

                $context = Globals::propagator()->extract($carrier);
                $spanContext = Span::fromContext($context)->getContext();

                echo json_encode([
                    'traceId' => $spanContext->getTraceId(),
                    'spanId' => $spanContext->getSpanId(),
                    'sampled' => $spanContext->isSampled(),
                    'baggage' => Baggage::fromContext($context)->getValue('test-key'),
                ], JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext,baggage',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(
            '0123456789abcdef0123456789abcdef',
            $result['traceId'],
        );

        self::assertSame(
            '0123456789abcdef',
            $result['spanId'],
        );

        self::assertTrue($result['sampled']);

        self::assertSame(
            'test-value',
            $result['baggage'],
        );
    }

    public function testPropagatorsEnvironmentVariableCanConfigureOnlyTraceContextPropagator(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $carrier = [
                    'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                    'baggage' => 'test-key=test-value',
                ];

                $context = Globals::propagator()->extract($carrier);
                $spanContext = Span::fromContext($context)->getContext();

                echo json_encode([
                    'valid' => $spanContext->isValid(),
                    'traceId' => $spanContext->getTraceId(),
                    'baggage' => Baggage::fromContext($context)->getValue('test-key'),
                ], JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($result['valid']);

        self::assertSame(
            '0123456789abcdef0123456789abcdef',
            $result['traceId'],
        );

        self::assertNull($result['baggage']);
    }

    public function testPropagatorsEnvironmentVariableAreUsedForInjection(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $baggage = Baggage::fromContext($context)
                    ->toBuilder()
                    ->set('test-key', 'test-value')
                    ->build();

                $context = $baggage->storeInContext($context);

                $carrier = [];

                Globals::propagator()->inject(
                    $carrier,
                    null,
                    $context,
                );

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext,baggage',
        );

        $carrier = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(
            '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            $carrier['traceparent'],
        );

        self::assertSame(
            'test-key=test-value',
            $carrier['baggage'],
        );
    }

    public function testTraceContextPropagator(): void {
        $this->runOTel(
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('test');

                $parent = $tracer
                    ->spanBuilder('parent')
                    ->startSpan();

                $scope = $parent->activate();

                $carrier = [];
                Globals::propagator()->inject($carrier);

                $scope->detach();
                $parent->end();

                $context = Globals::propagator()->extract($carrier);
                $scope = $context->activate();

                $child = $tracer
                    ->spanBuilder('child')
                    ->startSpan();

                $child->end();
                $scope->detach();
            },
            'OTEL_PROPAGATORS=tracecontext',
            'OTEL_TRACES_SAMPLER=always_on',
        );

        self::assertSame(
            $this->spanIdByName('parent'),
            $this->spanParentIdByName('child'),
        );
    }

    public function testBaggagePropagator(): void {
        $this->runOTel(
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('test');

                $span = $tracer
                    ->spanBuilder('baggage')
                    ->startSpan();

                $scope = $span->activate();

                $carrier = [];
                Globals::propagator()->inject($carrier);

                Globals::propagator()->extract($carrier);

                $scope->detach();
                $span->end();
            },
            'OTEL_PROPAGATORS=baggage',
            'OTEL_TRACES_SAMPLER=always_on',
        );

        self::assertNotEmpty($this->traces);
    }

    public function testBaggagePropagatorDecodesPercentEncodedValuesOnExtract(): void {
        /*
         * W3C Baggage: list-member values are percent-encoded on the wire, and
         * code points outside the baggage-octet range (space, comma, semicolon,
         * double quote) MUST be represented in percent-encoded form. On extract
         * the percent-encoded octet sequences MUST be decoded; only sequences
         * that do not match a UTF-8 encoding are replaced with U+FFFD. So
         * "space=v%20alue" and "comma=a%2Cb" are valid members that must be
         * extracted as "v alue" and "a,b".
         */
        $output = $this->runOTel(
            static function (): void {
                $carrier = [
                    'baggage' => 'space=v%20alue,comma=a%2Cb',
                ];

                $context = Globals::propagator()->extract($carrier);
                $baggage = Baggage::fromContext($context);

                echo json_encode([
                    'space' => $baggage->getValue('space'),
                    'comma' => $baggage->getValue('comma'),
                ], JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=baggage',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('v alue', $result['space']);
        self::assertSame('a,b', $result['comma']);
    }

    public function testMultiplePropagators(): void {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('multiple-propagators')
                    ->startSpan();

                $span->end();
            },
            'OTEL_PROPAGATORS=tracecontext,baggage',
            'OTEL_TRACES_SAMPLER=always_on',
        );

        self::assertNotEmpty($this->traces);
    }

    public function testNonePropagator(): void {
        $this->runOTel(
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('test');

                $parent = $tracer
                    ->spanBuilder('parent')
                    ->startSpan();

                $scope = $parent->activate();

                $carrier = [];
                Globals::propagator()->inject($carrier);

                $scope->detach();
                $parent->end();

                $context = Globals::propagator()->extract($carrier);
                $scope = $context->activate();

                $child = $tracer
                    ->spanBuilder('child')
                    ->startSpan();

                $child->end();
                $scope->detach();
            },
            'OTEL_PROPAGATORS=none',
            'OTEL_TRACES_SAMPLER=always_on',
        );

        self::assertEmpty(
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "child")].parentSpanId',
            ),
        );
    }

    public function testDefaultPropagatorInjectsTraceParent(): void {
        /*
         * Without OTEL_PROPAGATORS, the default propagator still injects a
         * traceparent header. (In contrast, config-file mode without an
         * explicit propagator section does not inject anything.)
         */
        $output = $this->runOTel(
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $carrier = [];
                Globals::propagator()->inject($carrier, null, $context);

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
        );

        self::assertSame(
            [
                'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            ],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testB3PropagatorInjectsSingleHeader(): void {
        $output = $this->runOTel(
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $carrier = [];
                Globals::propagator()->inject($carrier, null, $context);

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=b3',
        );

        /*
         * The B3 single header is {traceId}-{spanId}-{samplingState}.
         */
        self::assertSame(
            [
                'b3' => '0123456789abcdef0123456789abcdef-0123456789abcdef-1',
            ],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testB3MultiPropagatorInjectsHeaders(): void {
        $output = $this->runOTel(
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $carrier = [];
                Globals::propagator()->inject($carrier, null, $context);

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=b3multi',
        );

        self::assertSame(
            [
                'X-B3-TraceId' => '0123456789abcdef0123456789abcdef',
                'X-B3-SpanId' => '0123456789abcdef',
                'X-B3-Sampled' => '1',
            ],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testB3PropagatorExtractsParentContext(): void {
        $this->runOTel(
            static function (): void {
                $carrier = [
                    'b3' => '4193e569320548f7b71d4c5a750d504c-6e0c63258deeeff4-1',
                ];

                $context = Globals::propagator()->extract($carrier);
                $scope = $context->activate();

                $child = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('b3-child')
                    ->startSpan();
                $child->end();

                $scope->detach();
            },
            'OTEL_PROPAGATORS=b3',
        );

        self::assertNotEmpty($this->traces);

        /*
         * The child span continues the extracted remote trace.
         */
        self::assertSame(
            ['6e0c63258deeeff4'],
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "b3-child")].parentSpanId',
            ),
        );

        self::assertSame(
            ['4193e569320548f7b71d4c5a750d504c'],
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "b3-child")].traceId',
            ),
        );
    }

    public function testB3MultiPropagatorExtractsParentContext(): void {
        $this->runOTel(
            static function (): void {
                $carrier = [
                    'X-B3-TraceId' => '4193e569320548f7b71d4c5a750d504c',
                    'X-B3-SpanId' => '6e0c63258deeeff4',
                    'X-B3-Sampled' => '1',
                ];

                $context = Globals::propagator()->extract($carrier);
                $scope = $context->activate();

                $child = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('b3multi-child')
                    ->startSpan();
                $child->end();

                $scope->detach();
            },
            'OTEL_PROPAGATORS=b3multi',
        );

        self::assertNotEmpty($this->traces);

        self::assertSame(
            ['6e0c63258deeeff4'],
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "b3multi-child")].parentSpanId',
            ),
        );
    }

    public function testB3NotSampledRemoteParentIsDropped(): void {
        $this->runOTel(
            static function (): void {
                /*
                 * Sampling state 0 in the B3 header: a parent-based sampler
                 * must not sample the resulting child span.
                 */
                $carrier = [
                    'b3' => '4193e569320548f7b71d4c5a750d504c-6e0c63258deeeff4-0',
                ];

                $context = Globals::propagator()->extract($carrier);
                $scope = $context->activate();

                $child = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('b3-dropped-child')
                    ->startSpan();
                $child->end();

                $scope->detach();
            },
            'OTEL_PROPAGATORS=b3',
            'OTEL_TRACES_SAMPLER=parentbased_always_on',
        );

        self::assertSame([], $this->traces);
    }

    /**
     * OTEL_PROPAGATORS defaults to tracecontext,baggage: without any
     * configuration, an active baggage entry must be injected next to the
     * traceparent header.
     */
    public function testDefaultPropagatorsInjectBaggageWithoutConfiguration(): void
    {
        $carrierJson = $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $scope = $span->activate();

                $context = Baggage::fromContext(Context::getCurrent())
                    ->toBuilder()
                    ->set('user', 'bob')
                    ->build()
                    ->storeInContext(Context::getCurrent());

                $carrier = [];
                Globals::propagator()->inject($carrier, null, $context);

                $scope->detach();
                $span->end();

                echo json_encode($carrier);
            },
        );

        $carrier = json_decode($carrierJson, true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('traceparent', $carrier);
        self::assertArrayHasKey('baggage', $carrier);
        self::assertStringContainsString('user=bob', $carrier['baggage']);
    }

    /**
     * An empty OTEL_PROPAGATORS must be treated as unset, so the default
     * propagators (tracecontext,baggage) apply.
     */
    public function testEmptyPropagatorsEnvironmentVariableFallsBackToDefaults(): void
    {
        $carrierJson = $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $scope = $span->activate();

                $context = Baggage::fromContext(Context::getCurrent())
                    ->toBuilder()
                    ->set('user', 'bob')
                    ->build()
                    ->storeInContext(Context::getCurrent());

                $carrier = [];
                Globals::propagator()->inject($carrier, null, $context);

                $scope->detach();
                $span->end();

                echo json_encode($carrier);
            },
            'OTEL_PROPAGATORS=',
        );

        $carrier = json_decode($carrierJson, true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('traceparent', $carrier);
        self::assertArrayHasKey('baggage', $carrier);
    }

    /**
     * Enum environment variables SHOULD be interpreted in a case-insensitive
     * manner: OTEL_PROPAGATORS=BAGGAGE must register the baggage propagator
     * (and only it).
     * 
     * open-telemetry/sdk currently matches propagator names case-sensitively
     * and falls back to a no-op propagator for unrecognized values.
     */
    public function testPropagatorsEnvironmentVariableIsCaseInsensitive(): void
    {
        $carrierJson = $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $scope = $span->activate();

                $context = Baggage::fromContext(Context::getCurrent())
                    ->toBuilder()
                    ->set('user', 'bob')
                    ->build()
                    ->storeInContext(Context::getCurrent());

                $carrier = [];
                Globals::propagator()->inject($carrier, null, $context);

                $scope->detach();
                $span->end();

                echo json_encode($carrier);
            },
            'OTEL_PROPAGATORS=BAGGAGE',
        );

        $carrier = json_decode($carrierJson, true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('baggage', $carrier);
        self::assertArrayNotHasKey('traceparent', $carrier);
    }

    /**
     * A W3C Trace Context propagator MUST parse and validate the traceparent
     * header as specified in W3C Trace Context Level 2
     * (api-propagators.md, "W3C Trace Context Requirements"). The version 00
     * grammar is (W3C Trace Context Level 2 §3.2.2.1, §3.2.2.2):
     *
     *   version = 2 HEXDIGLC ; this document assumes version 00. Version ff is forbidden
     *   version-format = trace-id "-" parent-id "-" trace-flags
     *   trace-id = 32 HEXDIGLC ; 16 bytes array identifier. All zeroes forbidden
     *   parent-id = 16 HEXDIGLC ; 8 bytes array identifier. All zeroes forbidden
     *   trace-flags = 2 HEXDIGLC ; 8 bit flags.
     *
     * Invalid values MUST make the whole header be ignored: "If the trace-id
     * value is invalid (for example if it contains non-allowed characters or all
     * zeros), vendors MUST ignore the traceparent" (§3.2.2.3), and "Vendors MUST
     * ignore the traceparent when the parent-id is invalid (for example, if it
     * contains non-lowercase hex characters)" (§3.2.2.4). A version prefix that
     * is not 2 hex characters followed by a dash cannot be parsed (§3.2.4), and
     * version 00 defines exactly four fields, so a fifth field is not part of
     * the version-format.
     *
     * Extract MUST NOT throw and MUST NOT store a new value in the Context when
     * a value can not be parsed (api-propagators.md, "Extract"), so no span
     * context may be recovered from any of these carriers.
     */
    public function testTraceContextPropagatorIgnoresInvalidTraceParent(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $carriers = [
                    'uppercase_trace_id' => '00-0123456789ABCDEF0123456789ABCDEF-0123456789abcdef-01',
                    'uppercase_span_id' => '00-0123456789abcdef0123456789abcdef-0123456789ABCDEF-01',
                    'all_zero_trace_id' => '00-00000000000000000000000000000000-0123456789abcdef-01',
                    'all_zero_span_id' => '00-0123456789abcdef0123456789abcdef-0000000000000000-01',
                    'forbidden_version_ff' => 'ff-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                    'three_digit_version' => '000-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                    'non_hex_trace_flags' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-zz',
                    'extra_field_on_version_00' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01-extra',
                    'fewer_than_four_fields' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef',
                ];

                $valid = [];
                $traceIds = [];

                foreach ($carriers as $name => $traceparent) {
                    $context = Globals::propagator()->extract(['traceparent' => $traceparent]);
                    $spanContext = Span::fromContext($context)->getContext();

                    $valid[$name] = $spanContext->isValid();
                    $traceIds[$name] = $spanContext->getTraceId();
                }

                /*
                 * Control: the same probe on a well-formed traceparent must
                 * recover a span context, so the matrix cannot pass vacuously.
                 */
                $context = Globals::propagator()->extract([
                    'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                ]);
                $valid['control'] = Span::fromContext($context)->getContext()->isValid();

                echo json_encode(['valid' => $valid, 'traceIds' => $traceIds], JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue(
            $result['valid']['control'],
            'The control traceparent did not extract a span context.',
        );

        unset($result['valid']['control']);

        self::assertSame(
            [
                'uppercase_trace_id' => false,
                'uppercase_span_id' => false,
                'all_zero_trace_id' => false,
                'all_zero_span_id' => false,
                'forbidden_version_ff' => false,
                'three_digit_version' => false,
                'non_hex_trace_flags' => false,
                'extra_field_on_version_00' => false,
                'fewer_than_four_fields' => false,
            ],
            $result['valid'],
        );

        /*
         * Nothing was stored in the Context: the recovered span context is the
         * invalid one, not a partially parsed remote parent.
         */
        self::assertSame(
            array_fill_keys(array_keys($result['traceIds']), '00000000000000000000000000000000'),
            $result['traceIds'],
        );
    }

    /**
     * "This specification is opinionated about future versions of trace context"
     * (W3C Trace Context Level 2 §3.2.4): "If a higher version is detected, the
     * implementation SHOULD try to parse it" by reading only the fields defined
     * for version 00 - trace-id, parent-id and the sampled bit of the flags -
     * and "Vendors MUST NOT parse or assume anything about unknown fields for
     * this version".
     *
     * A version 01 header with an extra field is therefore not rejected: the
     * three version-00 fields must be extracted from it.
     */
    public function testTraceContextPropagatorParsesHigherTraceParentVersionBestEffort(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $context = Globals::propagator()->extract([
                    'traceparent' => '01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-unknown-field',
                ]);
                $spanContext = Span::fromContext($context)->getContext();

                echo json_encode([
                    'valid' => $spanContext->isValid(),
                    'remote' => $spanContext->isRemote(),
                    'traceId' => $spanContext->getTraceId(),
                    'spanId' => $spanContext->getSpanId(),
                    'sampled' => $spanContext->isSampled(),
                ], JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($result['valid']);
        self::assertTrue($result['remote']);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $result['traceId']);
        self::assertSame('00f067aa0ba902b7', $result['spanId']);
        self::assertTrue($result['sampled']);
    }

    /**
     * "A W3C Trace Context propagator MUST propagate a valid tracestate unless
     * the value is empty" (api-propagators.md, "W3C Trace Context Requirements"),
     * and "Vendors receiving a tracestate request header MUST send it to outgoing
     * requests" (W3C Trace Context Level 2 §3.5). A list is "a list of
     * list-members separated by commas" with at most 32 list-members (§3.3.2), a
     * key "MUST begin with a lowercase letter or a digit" and may contain at
     * signs for the multi-tenant form (§3.3.2.2.1), and "Only one entry per key
     * is allowed" (§3.3.3): a repeated key collapses to the first member.
     *
     * The list must therefore survive an extract/inject round trip unchanged.
     */
    public function testTraceContextPropagatorPropagatesTraceStateUnchanged(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $members = [];
                for ($i = 0; $i < 32; $i++) {
                    $members[] = 'm' . $i . '=v' . $i;
                }

                $carriers = [
                    'two_members' => 'congo=t61rcWkgMzE,rojo=00f067aa0ba902b7',
                    'thirty_two_members' => implode(',', $members),
                    'tenant_key' => 'tenant1@vendor2=value',
                    'duplicate_keys' => 'congo=first,rojo=second,congo=third',
                ];

                $roundTrips = [];

                foreach ($carriers as $name => $tracestate) {
                    $context = Globals::propagator()->extract([
                        'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                        'tracestate' => $tracestate,
                    ]);

                    $reinjected = [];
                    Globals::propagator()->inject($reinjected, null, $context);

                    $roundTrips[$name] = [
                        'received' => $tracestate,
                        'injected' => $reinjected['tracestate'] ?? null,
                    ];
                }

                echo json_encode($roundTrips, JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        foreach (['two_members', 'thirty_two_members', 'tenant_key'] as $name) {
            self::assertSame(
                $result[$name]['received'],
                $result[$name]['injected'],
                sprintf('tracestate "%s" was not propagated unchanged.', $name),
            );
        }

        self::assertSame(
            32,
            count(explode(',', (string) $result['thirty_two_members']['injected'])),
        );

        /*
         * The repeated key collapses to one member and the first value wins:
         * "the entry would be rewritten to only include the most recent
         * position" of a key that is written once (§3.3.3).
         */
        self::assertSame(
            'congo=first,rojo=second',
            $result['duplicate_keys']['injected'],
        );
    }

    /**
     * "The header name is ASCII case-insensitive. That is, TRACEPARENT, TraceParent,
     * and traceparent are considered the same header." (W3C Trace Context Level 2
     * §3.2.1). The getter used by extract is on the same footing: "The Get
     * function is responsible for handling case sensitivity. If the getter is
     * intended to work with an HTTP request object, the getter MUST be case
     * insensitive." (api-propagators.md, "Get").
     */
    public function testTraceContextPropagatorMatchesTraceParentKeyCaseInsensitively(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

                $carriers = [
                    'lowercase' => ['traceparent' => $traceparent],
                    'mixed_case' => ['TraceParent' => $traceparent],
                    'uppercase' => ['TRACEPARENT' => $traceparent],
                ];

                $extracted = [];

                foreach ($carriers as $name => $carrier) {
                    $spanContext = Span::fromContext(Globals::propagator()->extract($carrier))->getContext();

                    $extracted[$name] = [
                        'valid' => $spanContext->isValid(),
                        'traceId' => $spanContext->getTraceId(),
                        'spanId' => $spanContext->getSpanId(),
                        'sampled' => $spanContext->isSampled(),
                    ];
                }

                echo json_encode($extracted, JSON_THROW_ON_ERROR);
            },
            'OTEL_PROPAGATORS=tracecontext',
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $expected = [
            'valid' => true,
            'traceId' => '4bf92f3577b34da6a3ce929d0e0e4736',
            'spanId' => '00f067aa0ba902b7',
            'sampled' => true,
        ];

        self::assertSame(
            [
                'lowercase' => $expected,
                'mixed_case' => $expected,
                'uppercase' => $expected,
            ],
            $result,
        );
    }

    /**
     * "Fields MUST return the header names that correspond to the configured
     * format, i.e., the headers used for the inject operation."
     * (api-propagators.md, "Fields", and the same rule for B3 at
     * api-propagators.md:411-421). The list is also what a caller must clear
     * from a reused carrier before injecting (api-propagators.md, "Fields"), so
     * it must not name a header the propagator never writes, nor omit one it
     * does write.
     */
    public function testPropagatorFieldsListExactlyTheHeadersItInjects(): void
    {
        $probe = static function (): void {
            $spanContext = SpanContext::create(
                '0123456789abcdef0123456789abcdef',
                '0123456789abcdef',
                TraceFlags::SAMPLED,
                new TraceState('congo=t61rcWkgMzE'),
            );

            $context = Context::getCurrent()
                ->withContextValue(Span::wrap($spanContext));

            $context = Baggage::fromContext($context)
                ->toBuilder()
                ->set('test-key', 'test-value')
                ->build()
                ->storeInContext($context);

            $carrier = [];
            Globals::propagator()->inject($carrier, null, $context);

            echo json_encode([
                'fields' => Globals::propagator()->fields(),
                'carrier' => $carrier,
            ], JSON_THROW_ON_ERROR);
        };

        $traceContextAndBaggage = json_decode(
            $this->runOTel($probe, 'OTEL_PROPAGATORS=tracecontext,baggage'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(
            ['traceparent', 'tracestate', 'baggage'],
            $traceContextAndBaggage['fields'],
        );

        self::assertSame(
            [
                'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                'tracestate' => 'congo=t61rcWkgMzE',
                'baggage' => 'test-key=test-value',
            ],
            $traceContextAndBaggage['carrier'],
        );

        $b3 = json_decode(
            $this->runOTel($probe, 'OTEL_PROPAGATORS=b3'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(['b3'], $b3['fields']);
        self::assertSame(['b3' => '0123456789abcdef0123456789abcdef-0123456789abcdef-1'], $b3['carrier']);

        $baggage = json_decode(
            $this->runOTel($probe, 'OTEL_PROPAGATORS=baggage'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(['baggage'], $baggage['fields']);
        self::assertSame(['baggage' => 'test-key=test-value'], $baggage['carrier']);
    }
}
