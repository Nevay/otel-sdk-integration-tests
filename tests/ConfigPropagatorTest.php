<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Baggage\Baggage;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use function sprintf;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file'), Group('propagation')]
final class ConfigPropagatorTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Propagators
     * =========================================================================
     */

    public function testConfigFilePropagatorsConfigureTraceContextAndBaggage(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
                - baggage:
            YAML,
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

    public function testConfigFileCanConfigureOnlyTraceContextPropagator(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
            YAML,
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
        );

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($result['valid']);

        self::assertSame(
            '0123456789abcdef0123456789abcdef',
            $result['traceId'],
        );

        self::assertNull($result['baggage']);
    }

    public function testConfigFilePropagatorsAreUsedForInjection(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
                - baggage:
            YAML,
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

    public function testConfigFileWithoutPropagatorInjectsNothing(): void
    {
        /*
         * The config file schema only supports 'propagator.composite' (or
         * 'propagator.composite_list'); there is no 'none' propagator
         * component. Omitting the propagator section entirely leaves the
         * default, which injects nothing.
         */
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"
            YAML,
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
        );

        self::assertSame(
            [],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testConfigFilePropagatorB3CompositeInjectsSingleHeader(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - b3:
            YAML,
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $carrier = [];

                Globals::propagator()->inject(
                    $carrier,
                    null,
                    $context,
                );

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
        );

        self::assertSame(
            [
                'b3' => '0123456789abcdef0123456789abcdef-0123456789abcdef-1',
            ],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testConfigFilePropagatorB3MultiCompositeInjectsHeaders(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - b3multi:
            YAML,
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $carrier = [];

                Globals::propagator()->inject(
                    $carrier,
                    null,
                    $context,
                );

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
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

    public function testConfigFileCompositeListConfiguresPropagators(): void
    {
        /*
         * composite_list is the scalar alternative to the composite list;
         * it configures the same propagators from a comma-separated string.
         */
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite_list: tracecontext,baggage
            YAML,
            static function (): void {
                $spanContext = SpanContext::create(
                    '0123456789abcdef0123456789abcdef',
                    '0123456789abcdef',
                    TraceFlags::SAMPLED,
                );

                $context = Context::getCurrent()
                    ->withContextValue(Span::wrap($spanContext));

                $context = Baggage::fromContext($context)
                    ->toBuilder()
                    ->set('test-key', 'test-value')
                    ->build()
                    ->storeInContext($context);

                $carrier = [];

                Globals::propagator()->inject(
                    $carrier,
                    null,
                    $context,
                );

                echo json_encode($carrier, JSON_THROW_ON_ERROR);
            },
        );

        self::assertSame(
            [
                'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                'baggage' => 'test-key=test-value',
            ],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * The tracecontext component of the configuration file is the same W3C Trace
     * Context propagator the environment variable configures, so it MUST parse
     * and validate traceparent as W3C Trace Context Level 2 prescribes
     * (api-propagators.md, "W3C Trace Context Requirements").
     *
     *   version = 2 HEXDIGLC ; this document assumes version 00. Version ff is forbidden
     *   trace-id = 32 HEXDIGLC ; 16 bytes array identifier. All zeroes forbidden
     *   parent-id = 16 HEXDIGLC ; 8 bytes array identifier. All zeroes forbidden
     *   trace-flags = 2 HEXDIGLC ; 8 bit flags.
     *
     * An invalid trace-id or parent-id MUST make the whole header be ignored
     * (§3.2.2.3, §3.2.2.4), a version prefix that is not 2 hex characters cannot
     * be parsed (§3.2.4), and version 00 defines exactly four fields. Extract
     * MUST NOT store a new value in the Context when nothing could be parsed
     * (api-propagators.md, "Extract"), so no span context may be recovered.
     */
    public function testConfigFileTraceContextPropagatorIgnoresInvalidTraceParent(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
            YAML,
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
                    $spanContext = Span::fromContext(Globals::propagator()->extract(['traceparent' => $traceparent]))->getContext();

                    $valid[$name] = $spanContext->isValid();
                    $traceIds[$name] = $spanContext->getTraceId();
                }

                /*
                 * Control: the same probe on a well-formed traceparent must
                 * recover a span context, so the matrix cannot pass vacuously.
                 */
                $spanContext = Span::fromContext(Globals::propagator()->extract([
                    'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
                ]))->getContext();
                $valid['control'] = $spanContext->isValid();

                echo json_encode(['valid' => $valid, 'traceIds' => $traceIds], JSON_THROW_ON_ERROR);
            },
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
     * "If a higher version is detected, the implementation SHOULD try to parse
     * it" by reading only the fields defined for version 00, and "Vendors MUST
     * NOT parse or assume anything about unknown fields for this version"
     * (W3C Trace Context Level 2 §3.2.4). A version 01 header carrying an extra
     * field is therefore parsed best-effort rather than rejected.
     */
    public function testConfigFileTraceContextPropagatorParsesHigherTraceParentVersionBestEffort(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
            YAML,
            static function (): void {
                $spanContext = Span::fromContext(Globals::propagator()->extract([
                    'traceparent' => '01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-unknown-field',
                ]))->getContext();

                echo json_encode([
                    'valid' => $spanContext->isValid(),
                    'remote' => $spanContext->isRemote(),
                    'traceId' => $spanContext->getTraceId(),
                    'spanId' => $spanContext->getSpanId(),
                    'sampled' => $spanContext->isSampled(),
                ], JSON_THROW_ON_ERROR);
            },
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
     * the value is empty" (api-propagators.md, "W3C Trace Context Requirements")
     * and "Vendors receiving a tracestate request header MUST send it to outgoing
     * requests" (W3C Trace Context Level 2 §3.5). A list holds at most 32
     * list-members (§3.3.2), a key may use the multi-tenant form with an at sign
     * (§3.3.2.2.1), and only one entry per key is allowed (§3.3.3), so a
     * repeated key collapses to the first member.
     */
    public function testConfigFileTraceContextPropagatorPropagatesTraceStateUnchanged(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
            YAML,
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

        self::assertSame(
            'congo=first,rojo=second',
            $result['duplicate_keys']['injected'],
        );
    }

    /**
     * "The header name is ASCII case-insensitive. That is, TRACEPARENT,
     * TraceParent, and traceparent are considered the same header."
     * (W3C Trace Context Level 2 §3.2.1); the getter used by extract "MUST be
     * case insensitive" (api-propagators.md, "Get").
     */
    public function testConfigFileTraceContextPropagatorMatchesTraceParentKeyCaseInsensitively(): void
    {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            propagator:
              composite:
                - tracecontext:
            YAML,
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
     * api-propagators.md:411-421). The list is what a caller clears from a
     * reused carrier before injecting, so it may neither name a header the
     * propagator never writes nor omit one it does.
     */
    public function testConfigFilePropagatorFieldsListExactlyTheHeadersTheyInject(): void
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
            $this->runOTelConfig(
                <<<'YAML'
                file_format: "1.2"

                propagator:
                  composite:
                    - tracecontext:
                    - baggage:
                YAML,
                $probe,
            ),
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
            $this->runOTelConfig(
                <<<'YAML'
                file_format: "1.2"

                propagator:
                  composite:
                    - b3:
                YAML,
                $probe,
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(['b3'], $b3['fields']);
        self::assertSame(['b3' => '0123456789abcdef0123456789abcdef-0123456789abcdef-1'], $b3['carrier']);

        $baggage = json_decode(
            $this->runOTelConfig(
                <<<'YAML'
                file_format: "1.2"

                propagator:
                  composite:
                    - baggage:
                YAML,
                $probe,
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(['baggage'], $baggage['fields']);
        self::assertSame(['baggage' => 'test-key=test-value'], $baggage['carrier']);
    }
}
