<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file'), Group('traces')]
final class ConfigProbabilitySamplerTest extends TestCase {
    use OTelEndpointTrait;

    #[Group('sampler')]
    public function testComposableProbabilitySampler(): void {
        $emitSpan = static function (): void {
            $tracer = Globals::tracerProvider()->getTracer('config-test');

            $span = $tracer->spanBuilder('probability')->startSpan();
            $span->end();
        };

        /* A ratio of zero drops every span... */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
                    ratio: 0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            $emitSpan,
        );

        self::assertSame([], $this->traces);

        /* ...while a ratio of one keeps every span. */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
                    ratio: 1
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            $emitSpan,
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['probability'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testComposableProbabilitySamplerDefaultsToRatioOne(): void {
        /*
         * Without a ratio, the spec default of 1.0 applies: every span is
         * sampled.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                foreach (['kept-one', 'kept-two'] as $name) {
                    $tracer->spanBuilder($name)->startSpan()->end();
                }
            },
        );

        self::assertSpanNames(['kept-one', 'kept-two']);
    }

    #[Group('sampler')]
    public function testProbabilitySamplerWritesThresholdTraceState(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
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
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('prob-th')
                    ->startSpan();

                self::emitSpanContext($span->getContext());
                $span->end();
            },
        );

        /*
         * The non-composable probability sampler is a consistent-probability
         * sampler: it encodes its rejection threshold in the OpenTelemetry
         * TraceState `th` sub-key (a ratio of one keeps every span, so the
         * threshold is zero) and sets the W3C Trace Context Level 2 random
         * flag on generated trace IDs. The explicit `rv` randomness value is
         * only inserted when the trace ID does not carry the random flag,
         * which cannot be configured through environment variables or the
         * configuration file.
         */
        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('ot=th:0', $context['tracestate']);
        self::assertSame(
            TraceFlags::SAMPLED | TraceFlags::RANDOM,
            $context['flags'],
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['prob-th'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testProbabilitySamplerThresholdMatchesSamplingDecisions(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                probability/development:
                  ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                for ($i = 0; $i < 40; $i++) {
                    $span = $tracer->spanBuilder('prob-decision')->startSpan();
                    self::emitSpanContext($span->getContext());
                    $span->end();
                }
            },
        );

        /*
         * A ratio of one half maps to the rejection threshold 2**55, encoded
         * as `th:8` (trailing zeros are stripped). The threshold is written
         * for sampled decisions only — dropped spans carry no ot entry — so
         * that downstream participants can reproduce the same decision; each
         * decision must match the comparison of the trace ID's rightmost 56
         * bits of randomness with the threshold.
         */
        $lines = array_values(array_filter(explode("\n", trim($output))));

        self::assertCount(40, $lines);

        foreach ($lines as $line) {
            $context = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            $randomness = hexdec(substr($context['trace_id'], -14));
            $sampled = ($context['flags'] & TraceFlags::SAMPLED) !== 0;

            self::assertSame(
                $randomness >= 0x80000000000000,
                $sampled,
                sprintf('Decision for %s does not match the threshold.', $context['trace_id']),
            );

            /* The threshold accompanies sampled decisions only. */
            self::assertSame($sampled ? 'th:8' : null, $context['ot']);
        }
    }
    #[Group('sampler')]
    public function testComposableProbabilitySamplerWritesThresholdTraceState(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
                    ratio: 1.0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('prob-composable')
                    ->startSpan();

                self::emitSpanContext($span->getContext());
                $span->end();
            },
        );

        /* The composable form is wrapped in the composite sampler, which
         * performs the same consistent-probability bookkeeping. */
        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('ot=th:0', $context['tracestate']);
        self::assertSame(
            TraceFlags::SAMPLED | TraceFlags::RANDOM,
            $context['flags'],
        );
    }
    #[Group('sampler')]
    public function testCompositeAlwaysOnWritesZeroThreshold(): void {
        $output = $this->runOTelConfig(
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
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('composite-always-on-th')
                    ->startSpan();

                self::emitSpanContext($span->getContext());
                $span->end();
            },
        );

        /*
         * ComposableAlwaysOn "Always returns a SamplingIntent with threshold
         * set to sample all spans (threshold = 0)" and "Sets
         * adjusted_count_reliable to true" (specification_trace_sdk.md lines
         * 732-735); for a positive decision the CompositeSampler then writes
         * that threshold as the th sub-key of the OpenTelemetry TraceState
         * (line 690).
         *
         * Only the sub-key is asserted: an SDK may add its own explicit
         * randomness value alongside the threshold it was asked to write.
         */
        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);
        $entries = self::traceStateEntries($context['ot'] ?? null);

        self::assertSame(TraceFlags::SAMPLED, $context['flags'] & TraceFlags::SAMPLED);
        self::assertArrayHasKey('th', $entries);
        self::assertSame('0', $entries['th']);

        self::assertSpanNames(['composite-always-on-th']);
    }
    #[Group('sampler')]
    public function testProbabilitySamplerTraceStatePropagatesToChildSpans(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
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
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                $root = $tracer->spanBuilder('prob-parent')->startSpan();
                $child = $tracer
                    ->spanBuilder('prob-child')
                    ->setParent($root->storeInContext(Context::getCurrent()))
                    ->startSpan();

                self::emitSpanContext($root->getContext());
                self::emitSpanContext($child->getContext());

                $child->end();
                $root->end();
            },
        );

        /*
         * The threshold (and any explicit randomness value) propagates through
         * span contexts unmodified, so that child samplers can make the same
         * decision as their parent.
         */
        [$parent, $child] = array_values(array_filter(explode("\n", trim($output))));
        $parentContext = json_decode($parent, true, 512, JSON_THROW_ON_ERROR);
        $childContext = json_decode($child, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('ot=th:0', $parentContext['tracestate']);
        self::assertSame($parentContext['tracestate'], $childContext['tracestate']);
        self::assertSame($parentContext['trace_id'], $childContext['trace_id']);

        /* The child ends first, so it is exported first. */
        self::assertCount(1, $this->traces);
        self::assertSame(
            ['prob-child', 'prob-parent'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testProbabilitySamplerPreservesPropagatedExplicitRandomness(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                probability/development:
                  ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                /*
                 * A remote parent whose trace ID's rightmost 56 bits fall
                 * below the threshold (0x1d4c... < 0x8000...) but which
                 * carries an explicit randomness value above it.
                 */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'rv:fd70a400000000'),
                );

                $child = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('rv-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();
            },
        );

        /*
         * The explicit randomness value takes precedence over the trace ID's
         * own bits as the source of randomness - the decision is positive
         * here, while the trace ID alone would have been dropped - and SDKs
         * and samplers must not overwrite it; the sampler adds its threshold
         * alongside.
         */
        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('4193e569320548f7b71d4c5a750d504c', $context['trace_id']);
        self::assertSame(TraceFlags::SAMPLED, $context['flags'] & TraceFlags::SAMPLED);

        $entries = array_flip(explode(';', (string) $context['ot']));

        self::assertArrayHasKey('rv:fd70a400000000', $entries);
        self::assertArrayHasKey('th:8', $entries);

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['rv-child'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testProbabilitySamplerDecidesFromExplicitRandomnessAndKeepsItOnDrop(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                probability/development:
                  ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                /*
                 * A remote parent carrying a spec-valid explicit randomness
                 * value: exactly 14 lower-case hexadecimal digits, which is
                 * the value used by the specification's own worked example
                 * for the `rv` sub-key (0x6e6d1a75832a2f, a 56-bit fraction
                 * of 43.1%). That example states that this value supports
                 * positive decisions for sampling probabilities from 56.9%
                 * through 100% only, so at the configured ratio of one half
                 * - rejection threshold 2**55, i.e. 0x80000000000000 - the
                 * explicit randomness value is unambiguously below the
                 * threshold and the decision is negative.
                 *
                 * The trace ID was chosen to point the other way: its
                 * rightmost 56 bits (0xc3a1b6e8d0f4a2) are above that
                 * threshold, so a sampler that used TraceID randomness would
                 * have kept this span. A negative decision is therefore only
                 * possible when the explicit randomness value is used instead
                 * of the trace ID, as the specification prescribes when an
                 * `rv` value is present.
                 */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b7c3a1b6e8d0f4a2',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'rv:6e6d1a75832a2f'),
                );

                $child = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('rv-drop')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();
            },
        );

        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        /* The child continues the parent's trace, using its trace ID. */
        self::assertSame('4193e569320548f7b7c3a1b6e8d0f4a2', $context['trace_id']);

        /* Randomness value 0x6e6d... is below the threshold 0x8000..., so the
         * span is dropped. */
        self::assertSame(0, $context['flags'] & TraceFlags::SAMPLED);

        /*
         * A negative decision does not erase the explicit randomness value:
         * tracestate-handling.md defines explicit randomness values as meant
         * to propagate through span contexts unmodified and says they SHOULD
         * NOT be erased from the OpenTelemetry TraceState once associated
         * with a TraceID, so that the decision made with it stays consistent
         * for later participants.
         */
        self::assertSame('rv:6e6d1a75832a2f', $context['ot']);

        /*
         * The parent's tracestate contained the `ot` entry only and the
         * sampler had nothing to add for a negative decision, so the child's
         * header is that entry unchanged.
         */
        self::assertSame('ot=rv:6e6d1a75832a2f', $context['tracestate']);

        self::assertSame([], $this->traces);
    }
    #[Group('sampler')]
    public function testComposableProbabilitySamplerUsesPropagatedExplicitRandomness(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
                    ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                /*
                 * Two remote parents whose trace IDs' rightmost 56 bits point
                 * in opposite directions (0x1d4c... below, 0xf5e4... above
                 * the threshold), while their explicit randomness values
                 * point in the opposite direction again.
                 */
                $kept = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'rv:fd70a400000000'),
                );

                $dropped = SpanContext::createFromRemoteParent(
                    'f7e6d5c4b3a29180a8f5e4d3c2b1a098',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'rv:0123456789abcd'),
                );

                $tracer = Globals::tracerProvider()->getTracer('config-test');

                $keptChild = $tracer
                    ->spanBuilder('prob-rv-kept')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($kept)))
                    ->startSpan();

                self::emitSpanContext($keptChild->getContext());
                $keptChild->end();

                $droppedChild = $tracer
                    ->spanBuilder('prob-rv-dropped')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($dropped)))
                    ->startSpan();

                self::emitSpanContext($droppedChild->getContext());
                $droppedChild->end();
            },
        );

        /*
         * The composable form (wrapped in the composite sampler) makes both
         * decisions from the explicit randomness value, not from the trace
         * ID's own bits: the span whose randomness is above the threshold is
         * sampled despite its trace ID, and the one below it is dropped
         * despite its trace ID. The randomness values are preserved in both
         * outcomes (MUST NOT be modified); the threshold accompanies the
         * sampled decision only, as the spec's CompositeSampler section
         * requires removing `th` for negative decisions.
         */
        [$keptLine, $droppedLine] = array_values(array_filter(explode("\n", trim($output))));
        $keptContext = json_decode($keptLine, true, 512, JSON_THROW_ON_ERROR);
        $droppedContext = json_decode($droppedLine, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('4193e569320548f7b71d4c5a750d504c', $keptContext['trace_id']);
        self::assertSame(TraceFlags::SAMPLED, $keptContext['flags'] & TraceFlags::SAMPLED);

        $entries = array_flip(explode(';', (string) $keptContext['ot']));

        self::assertArrayHasKey('rv:fd70a400000000', $entries);
        self::assertArrayHasKey('th:8', $entries);

        self::assertSame('f7e6d5c4b3a29180a8f5e4d3c2b1a098', $droppedContext['trace_id']);
        self::assertSame(0, $droppedContext['flags'] & TraceFlags::SAMPLED);

        /*
         * Negative decision: the randomness value is preserved and no
         * threshold may be written, so the ot entry stays as received.
         */
        self::assertSame('rv:0123456789abcd', $droppedContext['ot']);

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['prob-rv-kept'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testComposableProbabilitySamplerConsistentAcrossThresholds(): void {
        $makeSpan = static function (): void {
            /*
             * A remote parent whose trace ID's rightmost 56 bits fall below
             * both thresholds (0x1d4c...), while its explicit randomness
             * value sits between them: above the threshold of a ratio of one
             * half (2**55) and below the threshold of a ratio of one quarter
             * (3*2**54).
             */
            $remoteParent = SpanContext::createFromRemoteParent(
                '4193e569320548f7b71d4c5a750d504c',
                '6e0c63258deeeff4',
                TraceFlags::SAMPLED | TraceFlags::RANDOM,
                (new TraceState())->with('ot', 'rv:a0000000000000'),
            );

            $child = Globals::tracerProvider()
                ->getTracer('config-test')
                ->spanBuilder('prob-threshold')
                ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                ->startSpan();

            self::emitSpanContext($child->getContext());
            $child->end();
        };

        /* A participant with the looser threshold keeps the span... */
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
                    ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            $makeSpan,
        );

        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(TraceFlags::SAMPLED, $context['flags'] & TraceFlags::SAMPLED);

        $entries = array_flip(explode(';', (string) $context['ot']));

        self::assertArrayHasKey('rv:a0000000000000', $entries);
        self::assertArrayHasKey('th:8', $entries);

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['prob-threshold'],
            $this->spanNames($this->traces[0]),
        );

        /* ...while a participant with the stricter threshold drops it.
         * Both decisions derive from the same explicit randomness value,
         * which is what makes probability sampling consistent across
         * participants with different thresholds. */
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  probability:
                    ratio: 0.25
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            $makeSpan,
        );

        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $context['flags'] & TraceFlags::SAMPLED);

        /*
         * Negative decision: the randomness value is preserved and no
         * threshold may be written, so the ot entry stays as received.
         */
        self::assertSame('rv:a0000000000000', $context['ot']);

        /* The stricter participant exported nothing. */
        self::assertCount(1, $this->traces);
    }
    #[Group('sampler')]
    public function testRuleBasedSamplerDoesNotConditionThresholdOnRandomness(): void {
        /*
         * "For a conditional sampling stages (e.g. rule-based samplers) to
         * remain consistent, they must not condition the provided threshold on
         * the randomness value or a dependent source of randomness (it can use
         * *independent* randomness)" (specification_trace_tracestate-
         * probability-sampling.md lines 260-263).
         *
         * A rule stage must therefore hand one and the same threshold to every
         * span that matches the same rule, whatever those spans' randomness
         * values are. The configuration routes spans by an attribute only:
         * route=ratio goes to a probability sampler, route=always to a
         * composable always_on. The four fixture trace IDs are chosen so the
         * comparison is not vacuous - 0x1d4c... and 0x2345... are below the
         * thresholds of both ratios, 0x9000... sits between the threshold of a
         * ratio of one quarter and that of a ratio of one half, and 0xd0a8...
         * is above both. The span routed to the always_on rule has randomness
         * below both thresholds as well, and is sampled with threshold 0 in
         * either run: it shows that a span the rule stage sent to the other
         * sampler would be visibly different from one the probability sampler
         * dropped. That the fixture values sit where they do is a sanity check
         * on the test data, not a normative claim.
         */
        $emitFixtureSpans = static function (): void {
            $tracer = Globals::tracerProvider()->getTracer('config-test');

            foreach ([
                ['rule-low', '4193e569320548f7b71d4c5a750d504c', 'ratio'],
                ['rule-middle', '4193e569320548f7b790000000000000', 'ratio'],
                ['rule-high', '4193e569320548f7b7d0a8f5e4d3c2b1', 'ratio'],
                ['rule-other', '0123456789abcdef0123456789abcdef', 'always'],
            ] as [$name, $traceId, $route]) {
                /* A remote parent fixes the trace id of the decision. */
                $parent = SpanContext::createFromRemoteParent(
                    $traceId,
                    '6e0c63258deeeff4',
                    TraceFlags::DEFAULT,
                );

                $span = $tracer
                    ->spanBuilder($name)
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($parent)))
                    ->setAttribute('route', $route)
                    ->startSpan();

                self::emitSpanContext($span->getContext());
                $span->end();
            }
        };

        /*
         * The configuration is identical for every ratio; the ratio this test
         * varies is carried by the environment, so the block below is a
         * document that could be pasted into OTEL_CONFIG_FILE unchanged.
         */
        $ruleBasedConfig = <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  rule_based:
                    rules:
                      - attribute_values:
                          key: route
                          values: [ratio]
                        sampler:
                          probability:
                            ratio: ${env:OTEL_TEST_RULE_PROBABILITY_RATIO}
                      - attribute_values:
                          key: route
                          values: [always]
                        sampler:
                          always_on:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML;

        $fixtures = [
            '4193e569320548f7b71d4c5a750d504c' => 'rule-low',
            '4193e569320548f7b790000000000000' => 'rule-middle',
            '4193e569320548f7b7d0a8f5e4d3c2b1' => 'rule-high',
            '0123456789abcdef0123456789abcdef' => 'rule-other',
        ];

        /*
         * Maps the emitted span contexts by trace id, so that each decision
         * can be compared with the threshold the configured rule provides.
         */
        $collectDecisions = static function (string $output) use ($fixtures): array {
            $lines = array_values(array_filter(explode("\n", trim($output))));

            self::assertCount(4, $lines);

            $decisions = [];

            foreach ($lines as $line) {
                $context = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $entries = self::traceStateEntries($context['ot'] ?? null);

                self::assertArrayHasKey($context['trace_id'], $fixtures);

                $decisions[$fixtures[$context['trace_id']]] = [
                    'sampled' => ($context['flags'] & TraceFlags::SAMPLED) !== 0,
                    'th' => $entries['th'] ?? null,
                ];
            }

            return $decisions;
        };

        /* The lower sampling probability ... */
        $decisions = $collectDecisions($this->runOTelConfig(
            $ruleBasedConfig,
            $emitFixtureSpans,
            'OTEL_TEST_RULE_PROBABILITY_RATIO=0.25',
        ));

        self::assertSame(
            [
                'rule-low' => ['sampled' => false, 'th' => null],
                'rule-middle' => ['sampled' => false, 'th' => null],
                'rule-high' => ['sampled' => true, 'th' => 'c'],
                'rule-other' => ['sampled' => true, 'th' => '0'],
            ],
            $decisions,
        );

        self::assertSpanNames(['rule-high', 'rule-other']);

        /* ...then the higher one, with the same rule stage and the same spans. */
        $decisions = $collectDecisions($this->runOTelConfig(
            $ruleBasedConfig,
            $emitFixtureSpans,
            'OTEL_TEST_RULE_PROBABILITY_RATIO=0.5',
        ));

        self::assertSame(
            [
                'rule-low' => ['sampled' => false, 'th' => null],
                'rule-middle' => ['sampled' => true, 'th' => '8'],
                'rule-high' => ['sampled' => true, 'th' => '8'],
                'rule-other' => ['sampled' => true, 'th' => '0'],
            ],
            $decisions,
        );

        self::assertSpanNames(['rule-high', 'rule-other', 'rule-middle', 'rule-high', 'rule-other']);
    }
    #[Group('sampler')]
    public function testParentThresholdSamplerFollowsSampledRemoteParent(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  parent_threshold:
                    root:
                      always_off:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /* Root span: the root sampler (always_off) applies. */
                $root = $tracer->spanBuilder('pt-root')->startSpan();
                $root->end();

                /* Child of a sampled local parent - SpanContext::create()
                 * builds an in-process span context, not a remote one -
                 * recorded despite the always_off root sampler. */
                $remoteParent = SpanContext::create(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $child = $tracer
                    ->spanBuilder('pt-child')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();
                $child->end();
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['pt-child'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testParentThresholdSamplerInheritsRemoteParentThreshold(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  parent_threshold:
                    root:
                      probability:
                        ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                /*
                 * A consistent sampled remote parent: its threshold (0xc0...)
                 * is satisfied by the trace ID's rightmost 56 bits (0xd0...),
                 * so the child follows the parent and inherits its threshold
                 * instead of the local sampler's.
                 */
                $above = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b7d0a8f5e4d3c2b1',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'th:c'),
                );

                $child = $tracer
                    ->spanBuilder('pt-above')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($above)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();

                /*
                 * An inconsistent parent: sampled, but with a threshold that
                 * its own trace ID could not have satisfied (0xc0... >
                 * 0xa0...). The threshold must be ignored and the decision
                 * fall back to the parent's sampled flag.
                 */
                $mismatch = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b7a0a8f5e4d3c2b1',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'th:c'),
                );

                $child = $tracer
                    ->spanBuilder('pt-mismatch')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($mismatch)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();

                /* A dropped remote parent without a threshold: dropped. */
                $dropped = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b7d0a8f5e4d3c2b1',
                    '6e0c63258deeeff4',
                );

                $child = $tracer
                    ->spanBuilder('pt-parent-dropped')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($dropped)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();
            },
        );

        [$aboveLine, $mismatchLine, $droppedLine] = array_values(array_filter(explode("\n", trim($output))));
        $aboveContext = json_decode($aboveLine, true, 512, JSON_THROW_ON_ERROR);
        $mismatchContext = json_decode($mismatchLine, true, 512, JSON_THROW_ON_ERROR);
        $droppedContext = json_decode($droppedLine, true, 512, JSON_THROW_ON_ERROR);

        /*
         * The consistent parent's threshold is inherited verbatim - the
         * child carries th:c, not the th:8 of the local probability sampler.
         */
        self::assertSame(TraceFlags::SAMPLED, $aboveContext['flags'] & TraceFlags::SAMPLED);
        self::assertSame('th:c', $aboveContext['ot']);

        /*
         * The inconsistent parent's threshold is removed and the child is
         * still sampled because the parent was.
         *
         * Stated honestly, this pair is one interpretation rather than two
         * requirements. ComposableParentThreshold says the sampler "Returns
         * the parent's threshold if available; otherwise, if the parent's
         * *sampled* flag is set, returns threshold=0". Read literally, th:c
         * is available here, and comparing it against this trace ID's
         * randomness (0xa0... < 0xc0...) would drop the span; the child is
         * sampled only because the apparently inconsistent threshold is
         * erased first, which then selects the threshold=0 fallback.
         *
         * That erasure comes from the "Tracestate handling requirements"
         * section of tracestate-probability-sampling.md, which opens by
         * declaring itself "a supplemental guideline" and then says, in
         * lowercase, that sampling stages "should erase the threshold when it
         * is apparently inconsistent" - naming this very parent-based example
         * and repeating it for parent-based samplers. Nothing normative
         * requires an SDK to detect the inconsistency or to report it, so no
         * assertion is made here about a warning or its wording.
         */
        self::assertSame(TraceFlags::SAMPLED, $mismatchContext['flags'] & TraceFlags::SAMPLED);
        self::assertNull($mismatchContext['ot']);

        /* The child of the dropped parent is dropped. */
        self::assertSame(0, $droppedContext['flags'] & TraceFlags::SAMPLED);

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['pt-above', 'pt-mismatch'],
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('sampler')]
    public function testParentThresholdSamplerSampledParentWithoutThresholdOmitsThreshold(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  parent_threshold:
                    root:
                      probability:
                        ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                /*
                 * A sampled remote parent that carries no OpenTelemetry
                 * TraceState at all. Its trace id's rightmost 56 bits
                 * (0x1d4c...) are below the threshold the configured root
                 * sampler would have used.
                 */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b71d4c5a750d504c',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED,
                );

                $child = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('pt-no-parent-th')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();
            },
        );

        /*
         * "If a sampled incoming threshold is absent, ensure there is no
         * outgoing threshold" (specification_trace_tracestate-probability-
         * sampling.md lines 303-304) - the specific case of the general
         * requirement that sampling stages yielding spans with unknown
         * sampling probability, "including parent-based samplers when they
         * encounter a Context with no parent threshold", "must erase the
         * OpenTelemetry threshold value in their output" (lines 265-268).
         *
         * The span is still sampled: ComposableParentThreshold falls back to
         * threshold = 0 when the parent's sampled flag is set
         * (specification_trace_sdk.md line 764), but with the parent's
         * reliability, which is false here because the parent had no threshold
         * (line 765). Neither that fallback threshold nor the root sampler's
         * own th:8 may be written.
         */
        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('4193e569320548f7b71d4c5a750d504c', $context['trace_id']);
        self::assertSame(TraceFlags::SAMPLED, $context['flags'] & TraceFlags::SAMPLED);

        self::assertArrayNotHasKey('th', self::traceStateEntries($context['ot'] ?? null));

        self::assertSpanNames(['pt-no-parent-th']);
    }
    #[Group('sampler')]
    public function testParentThresholdSamplerRequiresRoot(): void {
        /*
         * "Required parameters: root - A delegate for sampling spans without a
         * parent context" (specification_trace_sdk.md lines 768-770), and
         * oc_schema.json:527-529 lists "root" in
         * ExperimentalComposableParentThresholdSampler.required.
         */
        $this->runOTelConfigExpectingInitError(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                composite/development:
                  parent_threshold:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('pt-no-root')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertSame([], $this->traces);
    }
    #[Group('sampler')]
    public function testProbabilitySamplerIgnoresInvalidExplicitRandomness(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              sampler:
                probability/development:
                  ratio: 0.5
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                /*
                 * A remote parent carrying a value that is not an explicit
                 * randomness value at all - 16 hex digits, while values of
                 * `rv` MUST be exactly 14 lower-case hexadecimal digits -
                 * whose trace ID's rightmost 56 bits are above the
                 * threshold. With no usable explicit randomness value, the
                 * decision is made from the trace ID's own bits.
                 */
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4193e569320548f7b7d0a8f5e4d3c2b1',
                    '6e0c63258deeeff4',
                    TraceFlags::SAMPLED | TraceFlags::RANDOM,
                    (new TraceState())->with('ot', 'rv:0123456789abcdef'),
                );

                $child = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('invalid-rv')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();

                self::emitSpanContext($child->getContext());
                $child->end();
            },
        );

        /*
         * Had the invalid value (0x0123...) been used as randomness, the span
         * would have been dropped; it was sampled from the trace ID's own
         * bits instead, with the threshold alongside.
         */
        $context = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(TraceFlags::SAMPLED, $context['flags'] & TraceFlags::SAMPLED);

        $entries = array_flip(explode(';', (string) $context['ot']));

        self::assertArrayHasKey('th:8', $entries);

        /*
         * Deliberately nothing is asserted about the fate of the non-
         * conforming value or about a self-diagnostic for it: neither
         * tracestate-handling.md nor the SDK specification says what an SDK
         * must do with a string that is not a valid `rv` value, and the two
         * SDKs differ in both respects.
         */

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['invalid-rv'],
            $this->spanNames($this->traces[0]),
        );
    }
    /**
     * Splits the OpenTelemetry TraceState `ot` entry into its sub-keys, so
     * that a test can assert the presence, absence or value of one sub-key
     * without freezing the whole entry: an SDK is free to carry its own
     * explicit randomness value alongside a threshold.
     *
     * @return array<string, string>
     */
    private static function traceStateEntries(?string $ot): array {
        $entries = [];

        foreach (explode(';', (string) $ot) as $entry) {
            if ($entry === '') {
                continue;
            }

            [$key, $value] = array_pad(explode(':', $entry, 2), 2, '');

            $entries[$key] = $value;
        }

        return $entries;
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
