<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file')]
final class ConfigBasicTest extends TestCase {
    use OTelEndpointTrait;

    /**
     * Seconds a child process stays alive after the point under test.
     *
     * The parent only resumes once the child has exited, so the age of a
     * captured export request tells the two apart: an export that arrived
     * while the child was still running predates its exit by more than this
     * period, one produced by the shutdown flush does not.
     */
    private const CHILD_LIFETIME_AFTER_TRIGGER = 2;

    /*
     * =========================================================================
     * Basic configuration
     * =========================================================================
     */

    #[Group('traces')]
    public function testConfigFileConfiguresTracerProvider(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: service.name
                  value: config-file-service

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
                    ->spanBuilder('config-file')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        self::assertSame(
            'config-file-service',
            $this->resourceAttribute(
                $this->traces[0],
                'service.name',
            ),
        );

        self::assertSame(
            ['config-file'],
            $this->spanNames($this->traces[0]),
        );
    }

    /*
     * =========================================================================
     * Span export fidelity
     * =========================================================================
     *
     * A tracer provider configured via the config file must export spans with
     * full detail (status, events, kinds, links, typed attributes), like the
     * env-configured pipeline.
     */

    #[Group('traces')]
    public function testSpansExportedWithStatusEventsKindsAndLinks(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        encoding: json
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                $error = $tracer->spanBuilder('status-error')->startSpan();
                $error->setStatus(StatusCode::STATUS_ERROR, 'boom');
                $error->end();

                $span = $tracer->spanBuilder('details-span')
                    ->setSpanKind(SpanKind::KIND_SERVER)
                    ->addLink(SpanContext::create(
                        '11111111111111111111111111111111',
                        '1111111111111111',
                        TraceFlags::SAMPLED,
                    ))
                    ->startSpan();

                $span->setAttribute('int.value', 42);
                $span->addEvent('first-event', ['event.attr' => 'ev']);

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $spans = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].spans[*]',
        );

        $byName = array_column($spans, null, 'name');

        /*
         * OTLP status codes: 2 = error; span kinds: 2 = server.
         */
        self::assertSame(['message' => 'boom', 'code' => 2], $byName['status-error']['status']);
        self::assertSame(2, $byName['details-span']['kind']);

        self::assertSame(
            [['key' => 'int.value', 'value' => ['intValue' => '42']]],
            $byName['details-span']['attributes'],
        );
        self::assertSame(
            [['key' => 'event.attr', 'value' => ['stringValue' => 'ev']]],
            $byName['details-span']['events'][0]['attributes'],
        );
        self::assertSame(
            '11111111111111111111111111111111',
            $byName['details-span']['links'][0]['traceId'],
        );
    }

    #[Group('traces')]
    public function testOtlpHttpExporterHeadersAreSentToCollector(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        headers:
                          - name: auth
                            value: config-token
                          - name: x-custom
                            value: v2
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('config-headers')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The headers configured on the otlp_http exporter are sent with
         * the export request.
         */
        $headers = array_change_key_case($this->requestHeaders[0]);

        self::assertSame(['config-token'], $headers['auth']);
        self::assertSame(['v2'], $headers['x-custom']);
    }

    #[Group('traces')]
    public function testOtlpHttpGzipCompressionIsApplied(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        compression: gzip
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('gzip-span')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The request body is gzip-compressed and marked as such; the fake
         * collector decodes it before parsing.
         */
        $headers = array_change_key_case($this->requestHeaders[0]);
        self::assertSame(['gzip'], $headers['content-encoding']);

        self::assertContains('gzip-span', $this->spanNames($this->traces[0]));
    }

    #[Group('traces')]
    public function testOtlpHttpEncodingJsonIsApplied(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        encoding: json
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('json-encoding')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The default encoding is protobuf; with 'json' the payload is sent
         * as application/json.
         */
        $headers = array_change_key_case($this->requestHeaders[0]);
        self::assertSame(['application/json'], $headers['content-type']);

        self::assertContains('json-encoding', $this->spanNames($this->traces[0]));
    }

    #[Group('traces')]
    public function testOtlpHttpDefaultsToProtobufEncodingWithoutCompression(): void {
        /*
         * Without encoding or compression keys, the spec defaults apply:
         * protobuf payloads sent uncompressed ("if omitted or null, none is
         * used").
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
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('default-wire-format')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $headers = array_change_key_case($this->requestHeaders[0]);

        self::assertSame(['application/x-protobuf'], $headers['content-type']);
        self::assertArrayNotHasKey('content-encoding', $headers);

        self::assertContains('default-wire-format', $this->spanNames($this->traces[0]));
    }

    #[Group('traces'), Group('async')]
    public function testOtlpHttpTimeoutDropsExportWhenCollectorIsSlow(): void {
        /*
         * The timed-out attempt is retryable, so without an upper bound the
         * exporter would keep retrying with exponential backoff for tens of
         * seconds. export_timeout bounds the whole export call (the
         * spec-compliant processor-level limit) so the test stays fast.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    export_timeout: 600
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        timeout: 300
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('slow-collector')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . str_replace(
                '/v1/traces',
                '/v1/slow',
                $this->env['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'],
            ),
        );

        /*
         * The export was attempted...
         */
        self::assertGreaterThanOrEqual(1, $this->slowRequests);

        /*
         * ...but the collector does not answer within the 300 ms timeout:
         * the payload is dropped and the process still shuts down cleanly
         * (runOTelConfig would throw on a non-zero exit code).
         */
        self::assertSame([], $this->traces);
    }

    #[Group('traces'), Group('metrics'), Group('logs')]
    public function testSignalsCanBeConfiguredIndependently(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: service.name
                  value: all-signals

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}

            meter_provider:
              readers:
                - periodic:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('all-signals-span')
                    ->startSpan();

                $span->end();

                Globals::meterProvider()
                    ->getMeter('config-test')
                    ->createCounter('all-signals.counter')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('all-signals-log'));
            },
        );

        self::assertNotEmpty($this->traces);
        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);

        self::assertSame(
            'all-signals',
            $this->resourceAttribute(
                $this->traces[0],
                'service.name',
            ),
        );

        self::assertSame(
            ['all-signals-span'],
            $this->spanNames($this->traces[0]),
        );

        self::assertNotEmpty(
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "all-signals.counter")]',
            ),
        );

        self::assertSame(
            'all-signals-log',
            $this->pathFirst(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
                'a log record body string value',
            ),
        );
    }

    /*
     * =========================================================================
     * SDK disabled
     * =========================================================================
     */

    #[Group('traces'), Group('metrics'), Group('logs')]
    public function testDisabledConfigurationDisablesAllSignals(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            disabled: true

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}

            meter_provider:
              readers:
                - periodic:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('disabled')
                    ->startSpan();

                $span->end();

                Globals::meterProvider()
                    ->getMeter('config-test')
                    ->createCounter('disabled.counter')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('disabled'));
            },
        );

        self::assertSame([], $this->traces);
        self::assertSame([], $this->metrics);
        self::assertSame([], $this->logs);
    }

    #[Group('traces'), Group('metrics'), Group('logs')]
    public function testUnsupportedFileFormatResultsInNoOpSdk(): void {
        $this->runOTelConfigExpectingInitError(
            <<<'YAML'
            file_format: "9.9"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('invalid-format')
                    ->startSpan();

                $span->end();

                Globals::meterProvider()
                    ->getMeter('config-test')
                    ->createCounter('c')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('c'));
            },
        );

        /*
         * The invalid configuration is logged during initialization and the
         * SDK degrades to a no-op: nothing is exported.
         */
        self::assertSame([], $this->traces);
        self::assertSame([], $this->metrics);
        self::assertSame([], $this->logs);
    }

    #[Group('traces')]
    public function testConfigFileNewerMinorFormatIsAcceptedWithWarning(): void {
        /*
         * A far-future minor of the current major version: this stays
         * "newer than implemented" without having to be bumped whenever a
         * new schema minor is released (a major mismatch is covered by
         * testUnsupportedFileFormatResultsInNoOpSdk).
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.99"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('newer-minor-format')
                    ->startSpan();

                $span->end();
            },
        );

        /*
         * A file_format whose minor version is ahead of the implemented one
         * is still processed: the configuration applies and the span is
         * exported. (Per the data model versioning policy, a major mismatch
         * should produce an error; a newer minor should be detected and
         * warned about while remaining usable.)
         */
        self::assertCount(1, $this->traces);
        self::assertSame(
            ['newer-minor-format'],
            $this->spanNames($this->traces[0]),
        );

        /*
         * The SDK reports the version mismatch as a diagnostic mentioning
         * the file_format.
         */
        self::assertStringContainsString(
            'file_format',
            strtolower($this->lastStderr),
        );
    }

    #[Group('traces')]
    public function testOtlpHttpMaxRequestSizeBlocksOversizedExports(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        max_request_size: 1
            YAML, static function (): void {
            Globals::tracerProvider()->getTracer('config-test')
                ->spanBuilder('oversized')
                ->startSpan()
                ->end();
        });

        /*
         * The payload is rejected by the exporter before it reaches the
         * collector; the failure is reported as a warning.
         */
        self::assertSame([], $this->traces);
        self::assertStringContainsString(
            'maximum request size',
            strtolower($this->lastStderr),
        );
    }

    #[Group('traces')]
    public function testLogLevelErrorSuppressesSdkWarnings(): void {
        $failEndpoint = str_replace('/v1/traces', '/v1/fail', $this->baseUrl . '/v1/traces');

        $emitSpan = static function (): void {
            Globals::tracerProvider()->getTracer('config-test')
                ->spanBuilder('log-level')
                ->startSpan()
                ->end();
        };

        /*
         * At the default level (info) the failed export is reported.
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
            YAML, $emitSpan, 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $failEndpoint);

        self::assertStringContainsString('Export failure', $this->lastStderr);

        /*
         * The same run with log_level: error.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"
            log_level: error

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML, $emitSpan, 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $failEndpoint);

        /*
         * At level error only the diagnostics at error severity may remain.
         * Which severity a given diagnostic is logged at is
         * implementation-specific - one SDK reports a failed export as a
         * warning, another as an error - so "no output at all" is not the
         * claim this test can make: it asserts the level, i.e. that nothing
         * below error severity is reported, while error-level output is
         * permitted.
         */
        self::assertDoesNotMatchRegularExpression(
            '/otel\.(?:debug|info|notice|warning):|\[(?:debug|info|notice|warning)\]/i',
            $this->lastStderr,
            'Expected no SDK diagnostics below error severity.',
        );
    }

    public function testLogLevelDefaultsToInfo(): void {
        /*
         * What is under test is the default log level: without a log_level
         * key the spec default (info) applies, so the diagnostic that a span
         * limit dropped attributes/events/links must be reported.
         *
         * Its wording and the severity it is reported at are
         * implementation-specific - one SDK logs "… were discarded due to
         * span limits" at info, another logs "Dropped span attributes, links
         * or events" at warning - so the assertion accepts either idiom, and
         * the suppression half uses a level above both (error) rather than
         * the severity one implementation happens to choose.
         */
        $spanLimitDiagnostic = '/discarded due to span limits|dropped span attributes, links or events/i';

        $emitSpan = static function (): void {
            $span = Globals::tracerProvider()->getTracer('config-test')
                ->spanBuilder('log-level-default')
                ->startSpan();

            $span->addEvent('discarded-event');
            $span->end();
        };

        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              limits:
                event_count_limit: 0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML, $emitSpan);

        self::assertMatchesRegularExpression(
            $spanLimitDiagnostic,
            $this->lastStderr,
            'Expected a span-limit diagnostic at the default log level.',
        );

        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"
            log_level: error

            tracer_provider:
              limits:
                event_count_limit: 0
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML, $emitSpan);

        self::assertDoesNotMatchRegularExpression(
            $spanLimitDiagnostic,
            $this->lastStderr,
            'Expected no span-limit diagnostic at the error log level.',
        );
    }

    #[Group('traces')]
    public function testOtlpHttpMaxResponseSizeRejectsLargeResponses(): void {
        /*
         * Unlike max_request_size, the request is sent; the exporter only
         * rejects the collector's response body once it exceeds the
         * configured limit. (JSON encoding is used so that the empty
         * response body is larger than one byte.)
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
                        encoding: json
                        max_response_size: 1
            YAML, static function (): void {
            Globals::tracerProvider()->getTracer('config-test')
                ->spanBuilder('oversized-response')
                ->startSpan()
                ->end();
        });

        self::assertStringContainsString(
            'buffer length limit',
            strtolower($this->lastStderr),
        );
    }

    #[Group('traces')]
    public function testOtlpFileExporterWritesNewlineDelimitedJson(): void {
        $file = tempnam(sys_get_temp_dir(), 'otlp-file');

        try {
            $this->runOTelConfig(
                <<<'YAML'
                file_format: "1.2"

                tracer_provider:
                  processors:
                    - batch:
                        exporter:
                          otlp_file/development:
                            output_stream: "file://${env:OTEL_TEST_TRACE_FILE_OUTPUT_PATH}"
                YAML, static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('file-export')
                    ->startSpan()
                    ->end();
            },
                'OTEL_TEST_TRACE_FILE_OUTPUT_PATH=' . $file,
            );

            $payloads = array_values(array_filter(
                explode("\n", (string) file_get_contents($file)),
            ));

            self::assertCount(1, $payloads);

            /*
             * Each line is a standalone OTLP/JSON export; json_decode
             * doubles as the well-formedness check.
             */
            json_decode($payloads[0], true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(
                ['file-export'],
                $this->path(
                    $payloads[0],
                    '$.resourceSpans[*].scopeSpans[*].spans[*].name',
                ),
            );
        } finally {
            @unlink($file);
        }
    }

    #[Group('traces')]
    public function testConsoleExporterWritesSpansToStdout(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      console:
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('console-span')
                    ->startSpan()
                    ->end();
            },
        );

        /*
         * The specification leaves the console exporter's output format
         * unspecified ("can vary between implementations"), so we only pin
         * down that the span reaches stdout and does not go to the OTLP
         * HTTP collector.
         */
        self::assertStringContainsString('console-span', $output);
        self::assertSame([], $this->traces);
    }

    #[Group('traces')]
    public function testIdGeneratorRandomProducesSpecConformIds(): void {
        /*
         * The random id generator is the default; configuring it explicitly
         * must produce 128-bit trace ids and 64-bit span ids.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              id_generator:
                random:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('id-generator')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $traceId = $this->normalizeId(
            (string) $this->pathFirst(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "id-generator")].traceId',
                'the trace id of span "id-generator"',
            ),
        );

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $traceId);

        $spanId = $this->normalizeId(
            (string) $this->pathFirst(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "id-generator")].spanId',
                'the span id of span "id-generator"',
            ),
        );

        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $spanId);
    }

    public function testMissingConfigFileFailsInitialization(): void {
        /*
         * A configuration file that does not exist is an initialization
         * error: the SDK reports it and degrades to a no-op.
         */
        $this->runOTelExpectingInitError(
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('missing-config')
                    ->startSpan()
                    ->end();
            },
            'OTEL_CONFIG_FILE=/nonexistent/otel-test-config.yaml',
        );

        self::assertSame([], $this->traces);
    }

    /**
     * When OTEL_CONFIG_FILE is set, all other environment variables besides
     * those referenced in the configuration file for substitution MUST be
     * ignored: a hostile environment (console exporter, always_off sampler,
     * disabled SDK, extra resource attributes) must not change the
     * file-configured behavior.
     */
    public function testConfigFileModeIgnoresOtherEnvironmentVariables(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: service.name
                  value: env-ignore-service

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('env-ignore')
                    ->startSpan();

                $span->end();
            },
            'OTEL_TRACES_EXPORTER=console',
            'OTEL_TRACES_SAMPLER=always_off',
            'OTEL_SDK_DISABLED=true',
            'OTEL_RESOURCE_ATTRIBUTES=env.leak=yes',
        );

        /*
         * The file-configured pipeline still exports: the console exporter,
         * always_off sampler and disabled SDK from the environment had no
         * effect.
         */
        self::assertNotEmpty($this->traces);

        self::assertSame(
            'env-ignore-service',
            $this->resourceAttribute(
                $this->traces[0],
                'service.name',
            ),
        );

        /*
         * OTEL_RESOURCE_ATTRIBUTES from the environment must not leak into
         * the file-configured resource.
         */
        self::assertSame(
            [],
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].resource.attributes[?(@.key == "env.leak")].value.*',
            ),
        );
    }

    /*
     * =========================================================================
     * Trace provider and span processor lifecycle
     * =========================================================================
     *
     * When a batch processor is configured with a schedule delay far beyond
     * the lifetime of the child process, the only exports that can arrive are
     * the ones some other trigger produced: the queue reaching
     * maxExportBatchSize, ForceFlush, or Shutdown. The child additionally
     * stays alive for CHILD_LIFETIME_AFTER_TRIGGER seconds after that point,
     * which separates an export produced while the process was still running
     * from the one its shutdown flush produces at exit.
     */

    #[Group('traces')]
    public function testDefaultMaxExportBatchSizeTriggersExport(): void
    {
        /*
         * "The queue contains maxExportBatchSize or more spans" is one of the
         * triggers a batch processor SHOULD export on (trace/sdk.md:1148-1156),
         * and maxExportBatchSize defaults to 512
         * (configuration/sdk-environment-variables.md:162). Nothing is
         * configured here but a schedule delay far longer than the run, so the
         * only export that can reach the collector before the process exits is
         * the one the queue size triggered.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    schedule_delay: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $tracer = Globals::tracerProvider()->getTracer('config-test');

                for ($i = 1; $i <= 600; ++$i) {
                    $tracer->spanBuilder("batch-{$i}")
                        ->startSpan()
                        ->end();
                }

                \Amp\delay(self::CHILD_LIFETIME_AFTER_TRIGGER);
            },
        );

        $batchSizes = array_map(
            fn (string $payload): int => count($this->spansInExport($payload)),
            $this->traces,
        );

        /*
         * All 600 spans arrived; the queue reached the default batch size of
         * 512, which produced an export of exactly that many spans.
         */
        self::assertSame(600, array_sum($batchSizes));

        $index = array_search(512, $batchSizes, true);

        self::assertNotFalse(
            $index,
            sprintf(
                'Expected an export of exactly the default maxExportBatchSize (512), got batches of %s.',
                implode(', ', $batchSizes),
            ),
        );

        /*
         * That export arrived while the process was still running: the child
         * stayed alive for CHILD_LIFETIME_AFTER_TRIGGER seconds after the
         * queue reached the batch size, so the request must predate the
         * parent's observation by more than half of that.
         */
        self::assertGreaterThan(
            self::CHILD_LIFETIME_AFTER_TRIGGER / 2,
            microtime(true) - $this->requestTimes[$index],
            'The full batch was not exported while the child process was still running.',
        );

        /*
         * The remainder is not exported eagerly; it reaches the collector with
         * the shutdown flush at process exit.
         */
        $remaining = array_values(array_filter(
            $batchSizes,
            static fn (int $size): bool => $size !== 512,
        ));

        self::assertSame([88], $remaining);

        $index = array_search(88, $batchSizes, true);

        self::assertLessThan(
            self::CHILD_LIFETIME_AFTER_TRIGGER / 2,
            microtime(true) - $this->requestTimes[$index],
            'The remaining spans were exported before the child process exited.',
        );
    }

    #[Group('traces')]
    public function testForceFlushExportsQueuedSpansBeforeShutdown(): void
    {
        /*
         * "ForceFlush MUST invoke ForceFlush on all registered
         * SpanProcessors" (trace/sdk.md:191), and a processor's ForceFlush
         * "SHOULD try to call the exporter's Export with all spans for which
         * this was not already done" (trace/sdk.md:1101-1103). With a 60 s
         * schedule delay, an export that arrives while the process is still
         * running can only have been produced by the flush.
         */
        $config = <<<'YAML'
        file_format: "1.2"

        tracer_provider:
          processors:
            - batch:
                schedule_delay: 60000
                exporter:
                  otlp_http:
                    endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
        YAML;

        $this->runOTelConfig(
            $config,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('force-flush')
                    ->startSpan()
                    ->end();

                Globals::tracerProvider()->forceFlush();

                \Amp\delay(self::CHILD_LIFETIME_AFTER_TRIGGER);
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(['force-flush'], $this->spanNames($this->traces[0]));

        self::assertGreaterThan(
            self::CHILD_LIFETIME_AFTER_TRIGGER / 2,
            microtime(true) - $this->requestTimes[0],
            'ForceFlush did not export the queued span while the child process was still running.',
        );

        /*
         * The control: the same run without the flush must export nothing
         * until the process exits. Without it, "the export arrived" would say
         * nothing about ForceFlush.
         */
        $this->runOTelConfig(
            $config,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('force-flush')
                    ->startSpan()
                    ->end();

                \Amp\delay(self::CHILD_LIFETIME_AFTER_TRIGGER);
            },
        );

        self::assertCount(2, $this->traces);
        self::assertSame(['force-flush'], $this->spanNames($this->traces[1]));

        self::assertLessThan(
            self::CHILD_LIFETIME_AFTER_TRIGGER / 2,
            microtime(true) - $this->requestTimes[1],
            'The control run exported before the child process exited.',
        );
    }

    #[Group('traces')]
    public function testShutdownExportsQueuedSpans(): void
    {
        /*
         * "Shutdown MUST include the effects of ForceFlush"
         * (trace/sdk.md:1085), which the provider implements by shutting down
         * its internal processors (trace/sdk.md:174). As with the ForceFlush
         * control above, the 60 s schedule delay rules out any other trigger:
         * the queued span can only reach the collector through the shutdown.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    schedule_delay: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('shutdown-flush')
                    ->startSpan()
                    ->end();

                Globals::tracerProvider()->shutdown();

                \Amp\delay(self::CHILD_LIFETIME_AFTER_TRIGGER);
            },
        );

        self::assertCount(1, $this->traces);
        self::assertSame(['shutdown-flush'], $this->spanNames($this->traces[0]));

        /*
         * The span was exported by the explicit shutdown, not by whatever the
         * process does at exit: the request arrived while the child was still
         * running.
         */
        self::assertGreaterThan(
            self::CHILD_LIFETIME_AFTER_TRIGGER / 2,
            microtime(true) - $this->requestTimes[0],
            'Shutdown did not export the queued span while the child process was still running.',
        );
    }

    #[Group('traces')]
    public function testInstrumentationScopeIdentityIsExported(): void
    {
        /*
         * getTracer() accepts a name, version, schema URL and scope
         * attributes (trace/api.md:135-140), and "the input provided by the
         * user MUST be used to create an InstrumentationScope instance which
         * is stored on the created Tracer" (trace/sdk.md:105-107). The scope
         * identity therefore has to appear in the exported telemetry.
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
                Globals::tracerProvider()
                    ->getTracer(
                        'scope-tracer',
                        '1.2.3',
                        'https://example.test/schema',
                        ['scope.attr' => 'scope-value'],
                    )
                    ->spanBuilder('scope-span')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertCount(1, $this->traces);

        $scope = $this->pathFirst(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].scope',
            'the instrumentation scope of the exported span',
        );

        self::assertSame('scope-tracer', $scope['name'] ?? null);
        self::assertSame('1.2.3', $scope['version'] ?? null);

        self::assertSame(
            'https://example.test/schema',
            $this->pathFirst(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].schemaUrl',
                'the instrumentation scope schema URL',
            ),
        );

        self::assertSame(
            ['scope-value'],
            $this->path(
                $this->traces[0],
                '$.resourceSpans[*].scopeSpans[*].scope.attributes[?(@.key == "scope.attr")].value.stringValue',
            ),
        );

        self::assertSame(['scope-span'], $this->spanNames($this->traces[0]));
    }

    #[Group('traces')]
    public function testChildSpanInheritsParentTraceState(): void
    {
        /*
         * "the child span MUST inherit all TraceState values of its parent by
         * default" (trace/api.md:421-422). A two-member tracestate is injected
         * with a remote parent; both members must reach the exported child
         * span.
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
                $remoteParent = SpanContext::createFromRemoteParent(
                    '4d7e1c1f9b2a4c3d8e6f0a1b2c3d4e5f',
                    '1234567890abcdef',
                    TraceFlags::SAMPLED,
                    new TraceState('first=one,second=two'),
                );

                $tracer = Globals::tracerProvider()->getTracer('config-test');

                $parent = $tracer
                    ->spanBuilder('tracestate-parent')
                    ->setParent(Context::getCurrent()->withContextValue(Span::wrap($remoteParent)))
                    ->startSpan();

                $child = $tracer
                    ->spanBuilder('tracestate-child')
                    ->setParent($parent->storeInContext(Context::getCurrent()))
                    ->startSpan();

                $child->end();
                $parent->end();
            },
        );

        $traceState = (string) $this->pathFirst(
            $this->combinedTracePayload(),
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "tracestate-child")].traceState',
            'the tracestate of the child span',
        );

        $members = [];
        foreach (explode(',', $traceState) as $member) {
            [$key, $value] = explode('=', $member, 2);
            $members[$key] = $value;
        }

        self::assertSame(
            ['first' => 'one', 'second' => 'two'],
            $members,
            'The child span did not inherit the tracestate of its parent.',
        );
    }

    #[Group('traces')]
    public function testOtlpFileExporterDefaultsToStdout(): void
    {
        /*
         * The file exporter's output stream defaults to stdout
         * (protocol/file-exporter.md:52-54, "Configure output stream ... Default:
         * stdout"). Without an output_stream key, the newline-delimited JSON
         * record must appear on the child's stdout.
         */
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_file/development:
            YAML,
            static function (): void {
                Globals::tracerProvider()->getTracer('config-test')
                    ->spanBuilder('file-stdout')
                    ->startSpan()
                    ->end();
            },
        );

        $lines = array_values(array_filter(
            explode("\n", $output),
            static fn (string $line): bool => trim($line) !== '',
        ));

        self::assertNotEmpty(
            $lines,
            'The file exporter wrote nothing to the child process stdout.',
        );

        $spanNames = [];

        foreach ($lines as $line) {
            /*
             * Each line is a standalone JSON record (jsonlines); json_decode
             * doubles as the well-formedness check.
             */
            json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            $spanNames = [
                ...$spanNames,
                ...$this->path($line, '$.resourceSpans[*].scopeSpans[*].spans[*].name'),
            ];
        }

        self::assertContains('file-stdout', $spanNames);

        /*
         * Nothing went to the OTLP HTTP collector: the configured exporter is
         * the file exporter.
         */
        self::assertSame([], $this->traces);
    }
}
