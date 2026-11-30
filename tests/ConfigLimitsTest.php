<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file'), Group('traces')]
final class ConfigLimitsTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * General attribute limits
     * =========================================================================
     */

    public function testGeneralAttributeLimits(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            attribute_limits:
              attribute_count_limit: 2
              attribute_value_length_limit: 4

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('attribute-limits')
                    ->setAttribute('a1', '123456789')
                    ->setAttribute('a2', '123456789')
                    ->setAttribute('a3', '123456789')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertCount(
            2,
            $this->spanAttributes('attribute-limits'),
        );

        self::assertSame(
            '1234',
            $this->spanAttribute(
                'attribute-limits',
                'a1',
            ),
        );
    }

    public function testDefaultAttributeCountLimitIs128(): void
    {
        /*
         * Without any attribute limits configured, the spec default applies:
         * a span keeps at most 128 attributes.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('default-count-limit');

                for ($i = 0; $i < 130; $i++) {
                    $span->setAttribute(sprintf('attr-%03d', $i), 'v' . $i);
                }

                $span->startSpan()->end();
            },
        );

        self::assertCount(
            128,
            $this->spanAttributes('default-count-limit'),
        );

        self::assertSame(
            'v0',
            $this->spanAttribute('default-count-limit', 'attr-000'),
        );
    }

    public function testDefaultAttributeValueDepthLimitIs64(): void
    {
        /*
         * Without any attribute limits configured, the spec default applies:
         * nested array values are truncated at a depth of 64.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $value = 'leaf';

                /* A chain of 69 nested arrays; the leaf sits at depth 70. */
                for ($i = 0; $i < 69; $i++) {
                    $value = [$value];
                }

                Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('default-depth-limit')
                    ->setAttribute('deep', $value)
                    ->startSpan()
                    ->end();
            },
        );

        $values = $this->path(
            $this->combinedTracePayload(),
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "default-depth-limit")].attributes[?(@.key == "deep")].value.arrayValue',
        );

        self::assertCount(1, $values);

        /*
         * Walk the nested arrays: levels 1 through 64 are intact, and the
         * value at level 65 has been replaced by an empty array.
         */
        $node = $values[0];
        $levels = 0;

        while (is_array($node) && !empty($node['values'])) {
            $levels++;
            /* Elements of `values` are AnyValue objects: the nested
             * ArrayValue sits directly under `arrayValue`. */
            $inner = $node['values'][0] ?? [];
            $node = is_array($inner) ? ($inner['arrayValue'] ?? []) : [];
        }

        self::assertSame(64, $levels);
    }

    public function testAttributeValueDepthLimitTruncatesNestedValues(): void
    {
        /*
         * With a depth limit of one, arrays inside attribute values are
         * replaced by empty arrays; scalar entries of the same array are
         * kept.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            attribute_limits:
              attribute_value_depth_limit: 1

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('depth-limit')
                    ->setAttribute('nested', ['a' => ['b' => 'c'], 's' => 'keep'])
                    ->startSpan()
                    ->end();
            },
        );

        $base = '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "depth-limit")].attributes[?(@.key == "nested")].value.kvlistValue.values';

        self::assertSame(
            ['a', 's'],
            $this->path($this->combinedTracePayload(), $base . '[*].key'),
        );

        /*
         * The nested array is clipped to an empty array value (the entry
         * itself survives, its contents do not).
         */
        self::assertSame(
            [['key' => 'a', 'value' => ['arrayValue' => []]]],
            $this->path($this->combinedTracePayload(), $base . '[0]'),
        );

        self::assertSame(
            ['keep'],
            $this->path($this->combinedTracePayload(), $base . '[1].value.stringValue'),
        );
    }

    public function testTracerProviderAttributeValueDepthLimitTruncatesNestedValues(): void {
        /*
         * The per-signal limit applies to spans, independently of the global
         * attribute limits.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              limits:
                attribute_value_depth_limit: 1

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('tracer-depth-limit')
                    ->setAttribute('nested', ['a' => ['b' => 'c'], 's' => 'keep'])
                    ->startSpan()
                    ->end();
            },
        );

        $base = '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "tracer-depth-limit")].attributes[?(@.key == "nested")].value.kvlistValue.values';

        self::assertSame(
            ['a', 's'],
            $this->path($this->combinedTracePayload(), $base . '[*].key'),
        );

        /*
         * The nested array is clipped to an empty array value (the entry
         * itself survives, its contents do not).
         */
        self::assertSame(
            [['key' => 'a', 'value' => ['arrayValue' => []]]],
            $this->path($this->combinedTracePayload(), $base . '[0]'),
        );

        self::assertSame(
            ['keep'],
            $this->path($this->combinedTracePayload(), $base . '[1].value.stringValue'),
        );
    }

    /*
     * =========================================================================
     * Span limits
     * =========================================================================
     */

    public function testSpanLimits(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              limits:
                attribute_count_limit: 2
                attribute_value_length_limit: 4
                event_count_limit: 2
                link_count_limit: 2
                event_attribute_count_limit: 2
                link_attribute_count_limit: 2

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                $source = $tracer
                    ->spanBuilder('source')
                    ->startSpan();

                $sourceContext = $source->getContext();

                $source->end();

                $span = $tracer
                    ->spanBuilder('limited')
                    ->setAttribute('a1', '123456789')
                    ->setAttribute('a2', '123456789')
                    ->setAttribute('a3', '123456789')
                    ->addLink(
                        $sourceContext,
                        [
                            'a1' => '1',
                            'a2' => '2',
                            'a3' => '3',
                        ],
                    )
                    ->addLink($sourceContext)
                    ->addLink($sourceContext)
                    ->startSpan();

                $span
                    ->addEvent(
                        'event-1',
                        [
                            'a1' => '1',
                            'a2' => '2',
                            'a3' => '3',
                        ],
                    )
                    ->addEvent('event-2')
                    ->addEvent('event-3');

                $span->end();
            },
        );

        self::assertCount(
            2,
            $this->spanAttributes('limited'),
        );

        self::assertSame(
            '1234',
            $this->spanAttribute('limited', 'a1'),
        );

        self::assertCount(
            2,
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "limited")].events[*]',
            ),
        );

        self::assertCount(
            2,
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "limited")].links[*]',
            ),
        );

        self::assertCount(
            2,
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "limited")].events[0].attributes[*]',
            ),
        );

        self::assertCount(
            2,
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "limited")].links[0].attributes[*]',
            ),
        );
    }

    public function testDroppedCountsAreReportedToExporters(): void
    {
        /*
         * "Counts for attributes, events and links dropped due to collection
         * limits MUST be available for exporters to report": a span that
         * exceeds every collection limit at once - its own attributes, its
         * event count, its link count, the attributes of one event and the
         * attributes of one link - must carry every dropped count into the
         * exported span, event and link.
         *
         * The attribute-carrying event and link are added first, so that they
         * are among the items the limits keep rather than among the ones it
         * drops.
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
                $attributes = [];

                for ($i = 0; $i < 130; $i++) {
                    $attributes[sprintf('a%03d', $i)] = 'v';
                }

                $tracer = Globals::tracerProvider()->getTracer('config-test');

                $source = $tracer
                    ->spanBuilder('source')
                    ->startSpan();

                $context = $source->getContext();
                $source->end();

                $builder = $tracer->spanBuilder('dropped-counts');

                $builder->addLink($context, $attributes);

                for ($i = 0; $i < 129; $i++) {
                    $builder->addLink($context);
                }

                foreach ($attributes as $key => $value) {
                    $builder->setAttribute($key, $value);
                }

                $span = $builder->startSpan();

                $span->addEvent('event', $attributes);

                for ($i = 0; $i < 129; $i++) {
                    $span->addEvent(sprintf('event-%03d', $i));
                }

                $span->end();
            },
        );

        $payload = $this->combinedTracePayload();
        $base = '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "dropped-counts")]';

        self::assertContains('dropped-counts', $this->spanNames($payload));

        self::assertSame(
            2,
            $this->pathFirst(
                $payload,
                $base . '.droppedAttributesCount',
                'the count of span attributes dropped due to the collection limit',
            ),
        );

        self::assertSame(
            2,
            $this->pathFirst(
                $payload,
                $base . '.droppedEventsCount',
                'the count of span events dropped due to the collection limit',
            ),
        );

        self::assertSame(
            2,
            $this->pathFirst(
                $payload,
                $base . '.droppedLinksCount',
                'the count of span links dropped due to the collection limit',
            ),
        );

        self::assertCount(
            128,
            $this->path($payload, $base . '.events[0].attributes[*]'),
        );

        self::assertSame(
            2,
            $this->pathFirst(
                $payload,
                $base . '.events[0].droppedAttributesCount',
                'the count of attributes dropped from the exported event',
            ),
        );

        self::assertCount(
            128,
            $this->path($payload, $base . '.links[0].attributes[*]'),
        );

        self::assertSame(
            2,
            $this->pathFirst(
                $payload,
                $base . '.links[0].droppedAttributesCount',
                'the count of attributes dropped from the exported link',
            ),
        );
    }

    public function testSpanLimitDiscardDiagnosticIsPrintedAtMostOncePerSpan(): void
    {
        /*
         * "There SHOULD be a message printed in the SDK's log to indicate to
         * the user that an attribute, event, or link was discarded due to such
         * a limit. To prevent excessive logging, the message MUST be printed at
         * most once per span (i.e., not per discarded attribute, event, or
         * link)."
         *
         * Neither the wording nor the severity of that message is mandated, so
         * the helper below counts the discarded-data diagnostic whatever level
         * the SDK under test prints it at. The control run uses the identical
         * configuration and a span that stays exactly within the default
         * limits: it must export and must not produce the message, which is
         * what makes the count in the triggering runs meaningful.
         */
        $config = <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML;

        $this->runOTelConfig(
            $config,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('within-limits');

                for ($i = 0; $i < 128; $i++) {
                    $span->setAttribute(sprintf('attr-%03d', $i), 'v');
                }

                $span->startSpan()->end();
            },
        );

        self::assertContains('within-limits', $this->spanNames($this->combinedTracePayload()));

        self::assertSame(
            0,
            self::spanLimitDiscardCount($this->lastStderr),
            'A span that stays within the default limits must not produce a discard diagnostic.',
        );

        $this->runOTelConfig(
            $config,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('one-discard');

                /* 130 attributes against the default limit of 128: two are
                 * discarded, but the message is a per-span notice. */
                for ($i = 0; $i < 130; $i++) {
                    $span->setAttribute(sprintf('attr-%03d', $i), 'v');
                }

                $span->startSpan()->end();
            },
        );

        self::assertContains('one-discard', $this->spanNames($this->combinedTracePayload()));

        self::assertSame(
            1,
            self::spanLimitDiscardCount($this->lastStderr),
            'Expected exactly one discard diagnostic for a span that discarded two attributes.',
        );

        $this->runOTelConfig(
            $config,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                foreach (['first-discard', 'second-discard'] as $name) {
                    $span = $tracer->spanBuilder($name);

                    for ($i = 0; $i < 130; $i++) {
                        $span->setAttribute(sprintf('attr-%03d', $i), 'v');
                    }

                    $span->startSpan()->end();
                }
            },
        );

        $names = $this->spanNames($this->combinedTracePayload());

        self::assertContains('first-discard', $names);
        self::assertContains('second-discard', $names);

        $count = self::spanLimitDiscardCount($this->lastStderr);

        self::assertGreaterThanOrEqual(
            1,
            $count,
            'Expected a discard diagnostic for spans that discarded attributes.',
        );

        self::assertLessThanOrEqual(
            2,
            $count,
            'Expected the discard diagnostic at most once per span, not once per discarded attribute.',
        );
    }

    /**
     * Number of self-diagnostic messages about data discarded because of a
     * span limit in the captured stderr of the child process. The two SDKs
     * phrase and level this differently - tbachert/otel-sdk logs through a
     * Monolog channel named "otel" ("otel.INFO: Span attributes, events or
     * links were discarded due to span limits"), open-telemetry/sdk writes
     * through its default log writer ("OpenTelemetry: [warning] Dropped span
     * attributes, links or events") - so only the part of the line that
     * identifies the discarded-data diagnostic is matched. The severity is not
     * part of the pattern because the specification does not mandate one.
     * Counting - rather than merely detecting - lets a test compare a
     * triggering run against a control run of the identical configuration that
     * must not produce the message.
     */
    private static function spanLimitDiscardCount(string $stderr): int {
        return (int) preg_match_all(
            '/discarded due to span limits|Dropped span attributes, links or events/i',
            $stderr,
        );
    }
}
