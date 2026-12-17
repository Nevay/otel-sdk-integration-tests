<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use Amp\Http\HttpStatus;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\LogRecord;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('spec')]
#[Group('env')]
final class OtlpExporterTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Protocol
     * =========================================================================
     */

    public function testOtlpHttpProtobufProtocolExportsAllSignals(): void {
        /*
         * http/protobuf is the SDK's default wire format; the test harness
         * otherwise forces http/json. All three signals must export over
         * protobuf.
         */
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('proto.span')
                    ->startSpan();

                $span->setAttribute('transport', 'protobuf');
                $span->end();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('proto.counter')
                    ->add(7);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('proto-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/protobuf',
            'OTEL_EXPORTER_OTLP_METRICS_PROTOCOL=http/protobuf',
            'OTEL_EXPORTER_OTLP_LOGS_PROTOCOL=http/protobuf',
        );

        self::assertNotEmpty($this->traces);
        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);

        $span = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "proto.span")]',
        );

        self::assertCount(1, $span);
        self::assertSame(
            ['key' => 'transport', 'value' => ['stringValue' => 'protobuf']],
            $span[0]['attributes'][0],
        );

        /*
         * The collector re-serializes protobuf messages to JSON, so byte
         * fields appear as base64 of the raw 16/8 byte ids.
         */
        self::assertSame(
            16,
            strlen(base64_decode($span[0]['traceId'])),
        );

        self::assertSame(
            8,
            strlen(base64_decode($span[0]['spanId'])),
        );

        self::assertSame(
            ['7'],
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "proto.counter")].sum.dataPoints[*].asInt',
            ),
        );

        self::assertSame(
            ['proto-log'],
            $this->path($this->logs[0], '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue'),
        );
    }

    public function testGenericOtlpProtocolAppliesToAllSignals(): void {
        /*
         * The signal-agnostic protocol variable selects the wire format for
         * every signal at once (the harness default is http/json).
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('generic-proto.span')
                    ->startSpan()
                    ->end();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('generic-proto.counter')
                    ->add(7);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('generic-proto-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf',
        );

        self::assertNotEmpty($this->traces);
        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);

        /*
         * The collector re-serializes protobuf messages to JSON, so byte
         * fields appear as base64 of the raw 16/8 byte ids.
         */
        $span = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "generic-proto.span")]',
        );

        self::assertCount(1, $span);
        self::assertSame(16, strlen(base64_decode($span[0]['traceId'])));
        self::assertSame(8, strlen(base64_decode($span[0]['spanId'])));

        self::assertSame(
            ['7'],
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "generic-proto.counter")].sum.dataPoints[*].asInt',
            ),
        );

        self::assertSame(
            ['generic-proto-log'],
            $this->path($this->logs[0], '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue'),
        );
    }
    public function testPerSignalOtlpProtocolOverridesGenericProtocol(): void {
        /*
         * "Each configuration option MUST be overridable by a signal specific
         * option" and "If a signal-specific variable is defined … then its
         * value MUST be used" (protocol/exporter.md). The generic variable
         * selects http/json for metrics and logs, while the per-signal
         * traces variable switches only the trace export to http/protobuf.
         *
         * The raw capture server records the Content-Type of every request as
         * it arrives on the wire, so the two encodings can be told apart.
         */
        $baseUrl = $this->startRawCaptureServer();

        try {
            $this->runOTel(
                static function (): void {
                    Globals::tracerProvider()
                        ->getTracer('test')
                        ->spanBuilder('mixed-protocol.span')
                        ->startSpan()
                        ->end();

                    Globals::meterProvider()
                        ->getMeter('test')
                        ->createCounter('mixed-protocol.counter')
                        ->add(7);

                    Globals::loggerProvider()
                        ->getLogger('test')
                        ->logRecordBuilder()
                        ->setBody('mixed-protocol-log')
                        ->emit();
                },
                'OTEL_EXPORTER_OTLP_PROTOCOL=http/json',
                'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/protobuf',
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $baseUrl . '/v1/traces',
                'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=' . $baseUrl . '/v1/metrics',
                'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=' . $baseUrl . '/v1/logs',
            );

            self::assertCount(3, $this->rawRequests);

            $requests = [];
            foreach ($this->rawRequests as $request) {
                $requests[$request['target']] = $request;
            }

            self::assertSame(
                ['application/x-protobuf'],
                array_change_key_case($requests['/v1/traces']['headers'])['content-type'],
            );
            self::assertSame(
                ['application/json'],
                array_change_key_case($requests['/v1/metrics']['headers'])['content-type'],
            );
            self::assertSame(
                ['application/json'],
                array_change_key_case($requests['/v1/logs']['headers'])['content-type'],
            );

            /*
             * The declared encoding is the encoding on the wire: the trace
             * body parses as a binary ExportTraceServiceRequest, while the
             * metric and log bodies are JSON documents.
             */
            $traceRequest = new ExportTraceServiceRequest();
            $traceRequest->mergeFromString($requests['/v1/traces']['body']);
            self::assertSame(
                ['mixed-protocol.span'],
                $this->path($traceRequest->serializeToJsonString(), '$.resourceSpans[*].scopeSpans[*].spans[*].name'),
            );

            self::assertSame(
                ['7'],
                $this->path(
                    $requests['/v1/metrics']['body'],
                    '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "mixed-protocol.counter")].sum.dataPoints[*].asInt',
                ),
            );
            self::assertSame(
                ['mixed-protocol-log'],
                $this->path($requests['/v1/logs']['body'], '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue'),
            );
        } finally {
            $this->stopRawCaptureServers();
        }
    }
    public function testOtlpProtocolEnvironmentVariableIsCaseInsensitive(): void {
        /*
         * Enum environment variables SHOULD be interpreted in a
         * case-insensitive manner: an uppercase protocol value must select
         * the same wire format as its lowercase spelling (the harness
         * default is http/json).
         *
         * open-telemetry/sdk currently matches protocol names case-
         * sensitively and fails initialization for unrecognized values.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('upper-proto.span')
                    ->startSpan()
                    ->end();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('upper-proto.counter')
                    ->add(7);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('upper-proto-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_PROTOCOL=HTTP/PROTOBUF',
        );

        self::assertNotEmpty($this->traces);
        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);

        /*
         * The collector re-serializes protobuf messages to JSON, so byte
         * fields appear as base64 of the raw 16/8 byte ids.
         */
        $span = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "upper-proto.span")]',
        );

        self::assertCount(1, $span);
        self::assertSame(16, strlen(base64_decode($span[0]['traceId'])));
        self::assertSame(8, strlen(base64_decode($span[0]['spanId'])));
    }
    /*
     * =========================================================================
     * OTLP/JSON wire encoding
     * =========================================================================
     */
    #[Group('traces')]
    public function testOtlpJsonEncodesIdsAsHexEnumsAsIntegersAndInt64AsStrings(): void {
        /*
         * opentelemetry-proto/docs/specification.md, "JSON Protobuf
         * Encoding": the traceId and spanId byte arrays "are represented as
         * case-insensitive hex-encoded strings … they are not base64-encoded",
         * "Values of enum fields MUST be encoded as integer values … the enum
         * name strings MUST NOT be used", "The keys of JSON objects are field
         * names converted to lowerCamelCase. Original field names are not
         * valid to use as keys", and 64-bit integers "are encoded as decimal
         * strings".
         *
         * The span deliberately carries a non-default kind and status: proto3
         * JSON omits default-valued fields, so a plain internal span would
         * contain neither a "kind" nor a "status" key to check.
         */
        $baseUrl = $this->startRawCaptureServer();

        try {
            $this->runOTel(
                static function (): void {
                    $span = Globals::tracerProvider()
                        ->getTracer('test')
                        ->spanBuilder('json-wire.span')
                        ->setSpanKind(SpanKind::KIND_SERVER)
                        ->startSpan();

                    $span->setStatus(StatusCode::STATUS_ERROR, 'json wire probe');
                    $span->end();
                },
                'OTEL_EXPORTER_OTLP_PROTOCOL=http/json',
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $baseUrl . '/v1/traces',
            );

            self::assertCount(1, $this->rawRequests);
            $request = $this->rawRequests[0];

            self::assertSame(
                ['application/json'],
                array_change_key_case($request['headers'])['content-type'],
            );

            $document = json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR);
            $spans = $this->path($request['body'], '$.resourceSpans[*].scopeSpans[*].spans[*]');

            self::assertCount(1, $spans);
            $span = $spans[0];

            /*
             * Hex, not base64: base64 of the 16/8 raw id bytes is 24/12
             * characters long and carries the alphabet ('+', '/', '=') that a
             * hex string never contains.
             */
            self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $span['traceId']);
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $span['spanId']);

            // Enum values as integers, never as the enum name strings.
            self::assertSame(2, $span['kind']);
            self::assertSame(2, $span['status']['code']);
            self::assertStringNotContainsString('SPAN_KIND_', $request['body']);
            self::assertStringNotContainsString('STATUS_CODE_', $request['body']);

            /*
             * lowerCamelCase keys only: the field names of the protobuf
             * schema (snake_case) must not appear as JSON keys.
             */
            self::assertArrayHasKey('startTimeUnixNano', $span);
            self::assertArrayHasKey('endTimeUnixNano', $span);

            foreach ([...array_keys($document), ...array_keys($span)] as $key) {
                self::assertMatchesRegularExpression('/^[a-z][a-zA-Z0-9]*$/', $key);
            }

            // int64 and fixed64 (including the timestamp fields) as decimal strings.
            self::assertIsString($span['startTimeUnixNano']);
            self::assertIsString($span['endTimeUnixNano']);
            self::assertMatchesRegularExpression('/^\d{1,20}$/', $span['startTimeUnixNano']);
            self::assertMatchesRegularExpression('/^\d{1,20}$/', $span['endTimeUnixNano']);
        } finally {
            $this->stopRawCaptureServers();
        }
    }
    /*
     * =========================================================================
     * Headers
     * =========================================================================
     */

    public function testGenericOtlpHeadersApplyToAllSignals(): void {
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('generic-headers-span')
                    ->startSpan()
                    ->end();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('generic-headers.counter')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('generic-headers-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_HEADERS=auth=secret-token,x-custom=v1',
        );

        self::assertNotEmpty($this->traces);
        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);

        /*
         * The signal-agnostic headers are sent with every export, whatever
         * the signal (exports may arrive in any order, so check them all).
         * Header values are multi-value lists.
         */
        self::assertCount(3, $this->requestHeaders);

        foreach ($this->requestHeaders as $headers) {
            $headers = array_change_key_case($headers);

            self::assertSame(['secret-token'], $headers['auth']);
            self::assertSame(['v1'], $headers['x-custom']);
        }
    }
    #[Group('traces')]
    public function testPerSignalOtlpHeadersReplaceGenericHeaders(): void {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('header-precedence')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_HEADERS=generic=g1',
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS=specific=s1',
        );

        self::assertNotEmpty($this->traces);

        $headers = array_change_key_case($this->requestHeaders[0]);

        /*
         * The per-signal variable takes precedence over the generic one:
         * only the specific header is sent, not both.
         */
        self::assertSame(['s1'], $headers['specific']);
        self::assertArrayNotHasKey('generic', $headers);
    }
    #[Group('metrics')]
    public function testPerSignalOtlpHeadersApplyToMetrics(): void {
        $this->runOTel(
            static function (): void {
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('per-signal-headers.counter')
                    ->add(1);
            },
            'OTEL_EXPORTER_OTLP_METRICS_HEADERS=specific=m1',
        );

        self::assertNotEmpty($this->metrics);

        $headers = array_change_key_case($this->requestHeaders[0]);

        self::assertSame(['m1'], $headers['specific']);
    }
    #[Group('logs')]
    public function testPerSignalOtlpHeadersApplyToLogs(): void {
        $this->runOTel(
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('per-signal-headers-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS=specific=l1',
        );

        self::assertNotEmpty($this->logs);

        /*
         * The auto-instrumentation metrics export (the Revolt adapter
         * ships an observable, so the metrics export is never empty)
         * lands in the shared request list before the logs export; the
         * assertion reads the logs route's own capture.
         */
        $headers = array_change_key_case($this->requestHeadersByRoute['v1/logs'][0]);

        self::assertSame(['l1'], $headers['specific']);
    }
    #[Group('traces')]
    public function testOtlpUserAgentHeaderIdentifiesExporterLanguageAndVersion(): void {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('user-agent-span')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The OTLP exporter specification states that exporters SHOULD
         * emit a User-Agent header identifying at minimum the exporter,
         * the language of its implementation, and the version.
         */
        $headers = array_change_key_case($this->requestHeaders[0]);
        self::assertArrayHasKey('user-agent', $headers);
        self::assertCount(1, $headers['user-agent']);
        /*
         * The version component may be a composer dev identifier (e.g.
         * "dev-main"), so only its presence is asserted.
         */
        self::assertMatchesRegularExpression(
            '/otlp.*php.*\/\S+/i',
            $headers['user-agent'][0],
        );
    }
    /*
     * =========================================================================
     * Compression
     * =========================================================================
     */

    public function testGenericOtlpCompressionAppliesToAllSignals(): void {
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('generic-gzip-span')
                    ->startSpan()
                    ->end();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('generic-gzip.counter')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('generic-gzip-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_COMPRESSION=gzip',
        );

        self::assertNotEmpty($this->traces);
        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);

        /*
         * The signal-agnostic compression is applied to every export, so the
         * fake collector decodes each gzip-compressed body before parsing.
         */
        self::assertCount(3, $this->requestHeaders);

        foreach ($this->requestHeaders as $headers) {
            self::assertSame(
                ['gzip'],
                array_change_key_case($headers)['content-encoding'],
            );
        }
    }
    #[Group('metrics')]
    public function testPerSignalOtlpCompressionAppliesToMetrics(): void {
        $this->runOTel(
            static function (): void {
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('per-signal-gzip.counter')
                    ->add(1);
            },
            'OTEL_EXPORTER_OTLP_METRICS_COMPRESSION=gzip',
        );

        self::assertNotEmpty($this->metrics);

        $headers = array_change_key_case($this->requestHeaders[0]);

        self::assertSame(['gzip'], $headers['content-encoding']);
    }
    #[Group('logs')]
    public function testPerSignalOtlpCompressionAppliesToLogs(): void {
        $this->runOTel(
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('per-signal-gzip-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_LOGS_COMPRESSION=gzip',
        );

        self::assertNotEmpty($this->logs);

        /*
         * The auto-instrumentation metrics export arrives uncompressed in
         * the shared request list before the logs export; the assertion
         * reads the logs route's own capture, where the per-signal gzip
         * header lives.
         */
        $headers = array_change_key_case($this->requestHeadersByRoute['v1/logs'][0]);

        self::assertSame(['gzip'], $headers['content-encoding']);
    }
    /*
     * =========================================================================
     * Endpoint resolution
     * =========================================================================
     */

    public function testGenericOtlpEndpointIsUsedWithAppendedSignalPaths(): void
    {
        /*
         * Blank the per-signal endpoints (empty behaves as unset) so that
         * only the generic OTEL_EXPORTER_OTLP_ENDPOINT applies.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('generic-endpoint')
                    ->startSpan()
                    ->end();

                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('generic.counter', 'requests')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('generic-log')
                    ->emit();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=',
            'OTEL_EXPORTER_OTLP_ENDPOINT=' . $this->baseUrl,
        );

        /*
         * Per the specification, the signal paths are appended to the
         * generic endpoint: all three signals reach the same base URL.
         */
        self::assertContains(
            'generic-endpoint',
            $this->spanNames($this->traces[0]),
        );
        self::assertSame(
            ['1'],
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "generic.counter")].sum.dataPoints[*].asInt',
            ),
        );
        self::assertSame(
            ['generic-log'],
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
            ),
        );
    }
    #[Group('traces')]
    public function testPerSignalEndpointWithoutPathSendsToRoot(): void
    {
        /*
         * Per the OTLP specification, a per-signal endpoint without a path
         * part is used as-is (root path), unlike the generic endpoint which
         * gets /v1/<signal> appended.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('per-signal-root')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->baseUrl,
        );

        self::assertContains(
            'per-signal-root',
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('traces')]
    public function testSignalSpecificOtlpEndpointTakesPrecedenceOverGeneric(): void
    {
        /*
         * The per-signal traces endpoint (set by the harness) must win over
         * the generic one, even though the latter is set to an unroutable
         * address.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('precedence')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:9',
        );

        self::assertContains(
            'precedence',
            $this->spanNames($this->traces[0]),
        );
    }
    #[Group('traces')]
    public function testOtlpEndpointWithTrailingSlashAppendsSignalPath(): void
    {
        /*
         * "An SDK MUST NOT modify the URL in ways other than specified
         * above" (protocol/exporter.md), and the signal paths are appended
         * to the generic base URL. A base that already ends with a slash must
         * therefore yield exactly /v1/<signal>, not a doubled slash.
         *
         * The control run shows the other half of the same rule: a
         * signal-specific endpoint is used as-is, so its trailing slash is
         * kept and nothing is appended.
         */
        $baseUrl = $this->startRawCaptureServer();

        try {
            $this->runOTel(
                static function (): void {
                    Globals::tracerProvider()
                        ->getTracer('test')
                        ->spanBuilder('trailing-slash-base')
                        ->startSpan()
                        ->end();

                    Globals::meterProvider()
                        ->getMeter('test')
                        ->createCounter('trailing-slash.counter')
                        ->add(1);

                    Globals::loggerProvider()
                        ->getLogger('test')
                        ->logRecordBuilder()
                        ->setBody('trailing-slash-log')
                        ->emit();
                },
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=',
                'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=',
                'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=',
                'OTEL_EXPORTER_OTLP_ENDPOINT=' . $baseUrl . '/',
            );

            self::assertCount(3, $this->rawRequests);

            /*
             * The exporter uses a connection pool, so the signals may arrive
             * in any order; key the capture by request target.
             */
            $requests = [];
            foreach ($this->rawRequests as $request) {
                $requests[$request['target']] = $request;
            }

            $targets = array_keys($requests);
            sort($targets);

            self::assertSame(['/v1/logs', '/v1/metrics', '/v1/traces'], $targets);
            self::assertStringContainsString(
                'trailing-slash-base',
                $requests['/v1/traces']['body'],
            );

            /*
             * The capture is not reset between runs of one test method, so
             * clear it before the control run.
             */
            $this->rawRequests = [];

            $this->runOTel(
                static function (): void {
                    Globals::tracerProvider()
                        ->getTracer('test')
                        ->spanBuilder('trailing-slash-specific')
                        ->startSpan()
                        ->end();
                },
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $baseUrl . '/v1/traces/',
            );

            self::assertCount(1, $this->rawRequests);
            self::assertSame('/v1/traces/', $this->rawRequests[0]['target']);
            self::assertStringContainsString('trailing-slash-specific', $this->rawRequests[0]['body']);
        } finally {
            $this->stopRawCaptureServers();
        }
    }
    /*
     * =========================================================================
     * Retry and throttling
     * =========================================================================
     */
    #[Group('traces')]
    public function testCollectorRejectingExportDoesNotBreakShutdown(): void {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('rejected')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . str_replace(
                '/v1/traces',
                '/v1/fail',
                $this->env['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'],
            ),
        );

        /*
         * The collector rejects the export with a non-retryable status. Per
         * the OTLP specification, all 4xx/5xx codes other than 429, 502,
         * 503 and 504 MUST NOT be retried: exactly one request was made.
         */
        self::assertSame(1, $this->failRequests);

        /*
         * The failure is logged and swallowed: the process exits cleanly
         * (runOTel would throw on a non-zero exit code) and nothing was
         * captured by the real endpoint.
         */
        self::assertSame([], $this->traces);
    }

    public function testOtlpHttpRetriesRetryableStatusCodes(): void {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('retried')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . str_replace(
                '/v1/traces',
                '/v1/flaky',
                $this->env['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'],
            ),
        );

        /*
         * The first attempt receives a retryable 503; per the OTLP
         * specification the exporter retries with backoff, and the second
         * attempt delivers the data.
         */
        self::assertSame(2, $this->flakyRequests);
        self::assertCount(1, $this->traces);
        self::assertSame(
            ['retried'],
            $this->spanNames($this->traces[0]),
        );
    }

    public function testOtlpHttpHonorsThrottlingResponse(): void {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('throttled')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . str_replace(
                '/v1/traces',
                '/v1/throttle',
                $this->env['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'],
            ),
        );

        /*
         * The first attempt receives a 429 with a Retry-After header of six
         * seconds; per the OTLP specification the client honours it, so the
         * retry happens well after the maximum backoff delay (five seconds).
         */
        self::assertSame(2, $this->throttleRequests);
        /*
         * The shared requestTimes list also carries the auto-
         * instrumentation metrics export (the Revolt adapter ships an
         * observable), which arrives between the two attempts and would
         * measure the wrong delay; the throttle route's own arrival
         * times are the attempts under test.
         */
        self::assertGreaterThanOrEqual(
            5.5,
            $this->requestTimesByRoute['v1/throttle'][1] - $this->requestTimesByRoute['v1/throttle'][0],
        );

        /*
         * The second attempt delivers the data.
         */
        self::assertCount(1, $this->traces);
        self::assertSame(
            ['throttled'],
            $this->spanNames($this->traces[0]),
        );
    }
    /*
     * =========================================================================
     * Response size limit
     * =========================================================================
     */
    #[Group('traces')]
    public function testOtlpHttpDiscardsResponseExceedingSizeLimitAfterDecompression(): void {
        /*
         * OTLP/HTTP: "The client MUST limit the size of the response body when
         * parsing it, including after decompression. [...] If the limit is
         * exceeded, the client MUST treat the response as a non-retryable error
         * and SHOULD record the fact that the response was discarded." The MUST
         * to enforce a limit and to fail without retrying is what is asserted
         * here; 4194304 is the value both SDKs use by default, which the
         * specification only RECOMMENDS as default ("Implementations SHOULD
         * allow this limit to be configured"), not a mandatory constant. These
         * sentences exist only from OTLP v1.11.0; earlier versions state no
         * numeric bound.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('test')
                    ->spanBuilder('oversized-response')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . str_replace(
                '/v1/traces',
                '/v1/oversized-response',
                $this->env['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'],
            ),
        );

        /*
         * The collector sent far fewer bytes than the limit, so the rejection
         * can only be about the size of the body after decompression.
         */
        self::assertGreaterThanOrEqual(4 * 1024 * 1024, self::OVERSIZED_RESPONSE_SIZE);
        self::assertLessThan(4 * 1024 * 1024, $this->oversizedResponseWireBytes);
        self::assertSame(1, $this->oversizedResponseRequests);

        /*
         * The export failed, and the discarded response was recorded: both
         * implementations report the limit they applied, worded differently
         * ("Response body exceeds the limit of 4194304 bytes" vs "Buffer length
         * limit of 4194304 bytes exceeded"), so only the shared part is
         * asserted.
         */
        self::assertStringContainsString(
            'limit of 4194304 bytes',
            strtolower($this->lastStderr),
        );
    }
    #[Group('traces')]
    public function testOtlpHttpAcceptsResponseWithinSizeLimitAfterDecompression(): void {
        /*
         * Control for the test above: the same gzip-encoded success response,
         * with the same partial-success padding, only below the limit, is
         * accepted - so the rejection there comes from the decoded size and not
         * from the response having been gzip-encoded.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('test')
                    ->spanBuilder('within-limit-response')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . str_replace(
                '/v1/traces',
                '/v1/within-limit-response',
                $this->env['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT'],
            ),
        );

        self::assertSame(1, $this->withinLimitResponseRequests);
        self::assertContains(
            'within-limit-response',
            $this->spanNames($this->traces[0]),
        );

        /*
         * No size-limit diagnostic, and no failed export.
         */
        self::assertStringNotContainsString(
            'limit of 4194304 bytes',
            strtolower($this->lastStderr),
        );
        self::assertStringNotContainsString(
            'export failure',
            strtolower($this->lastStderr),
        );
    }
    /*
     * =========================================================================
     * Timeout
     * =========================================================================
     */

    #[Group('async')]
    public function testGenericOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow(): void {
        /*
         * OTEL_EXPORTER_OTLP_TIMEOUT bounds every OTLP export attempt in
         * milliseconds. The /v1/slow route answers 500 ms after the request,
         * beyond the 100 ms timeout, so the first attempt is cancelled and
         * the span dropped.
         *
         * A timed-out attempt is retryable, so without an upper bound the
         * exporter would keep retrying with exponential backoff for tens of
         * seconds. OTEL_BSP_EXPORT_TIMEOUT bounds the whole export call (the
         * spec-compliant processor-level limit) so the test stays fast.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('test')
                    ->spanBuilder('timeout-generic')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TIMEOUT=100',
            'OTEL_BSP_EXPORT_TIMEOUT=200',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->baseUrl . '/v1/slow',
        );

        /*
         * The export was attempted... the slow route delays its response
         * beyond the 100 ms timeout...
         */
        self::assertGreaterThanOrEqual(1, $this->slowRequests);

        /*
         * ...so the span was never delivered.
         */
        self::assertSame([], $this->traces);
    }

    #[Group('async')]
    public function testTracesOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow(): void {
        /*
         * The per-signal OTEL_EXPORTER_OTLP_TRACES_TIMEOUT bounds each trace
         * export attempt in milliseconds (the signal-agnostic variable is
         * covered above). Same setup, so a collector slower than the bound
         * drops the span; OTEL_BSP_EXPORT_TIMEOUT bounds the retry sequence.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('test')
                    ->spanBuilder('otlp-timeout-traces')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_TIMEOUT=100',
            'OTEL_BSP_EXPORT_TIMEOUT=200',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->baseUrl . '/v1/slow',
        );

        self::assertGreaterThanOrEqual(1, $this->slowRequests);
        self::assertSame([], $this->traces);
    }

    #[Group('async')]
    public function testMetricExportTimeoutEnvVarDropsExportWhenCollectorIsSlow(): void {
        /*
         * OTEL_METRIC_EXPORT_TIMEOUT bounds the entire metrics export call in
         * milliseconds — including any retry backoff after a timed-out
         * attempt — so the process shuts down promptly without any
         * vendor-specific configuration.
         */
        $this->runOTel(
            static function (): void {
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('timeout.counter')
                    ->add(1);
            },
            'OTEL_METRIC_EXPORT_TIMEOUT=100',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=' . str_replace(
                '/v1/metrics',
                '/v1/slow',
                $this->env['OTEL_EXPORTER_OTLP_METRICS_ENDPOINT'],
            ),
        );

        /*
         * The export was attempted... the slow route delays its response
         * beyond the 100 ms export timeout...
         */
        self::assertGreaterThanOrEqual(1, $this->slowRequests);

        /*
         * ...so the data point was never delivered.
         */
        self::assertSame([], $this->metrics);
    }

    #[Group('async')]
    public function testMetricsOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow(): void {
        /*
         * The per-signal OTEL_EXPORTER_OTLP_METRICS_TIMEOUT bounds each
         * metrics export attempt in milliseconds (the signal-agnostic
         * variable is covered by EnvEdgeCasesTest). The /v1/slow route
         * answers 500 ms after the request, beyond the 100 ms timeout, so
         * the first attempt is cancelled and the data point dropped.
         *
         * OTEL_METRIC_EXPORT_TIMEOUT bounds the retry sequence after the
         * timed-out attempt (the spec-compliant reader-level limit) so the
         * test stays fast.
         */
        $this->runOTel(
            static function (): void {
                Globals::meterProvider()
                    ->getMeter('test')
                    ->createCounter('otlp-timeout.counter')
                    ->add(1);
            },
            'OTEL_EXPORTER_OTLP_METRICS_TIMEOUT=100',
            'OTEL_METRIC_EXPORT_TIMEOUT=200',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=' . $this->baseUrl . '/v1/slow',
        );

        self::assertGreaterThanOrEqual(1, $this->slowRequests);
        self::assertSame([], $this->metrics);
    }

    #[Group('async')]
    public function testLogsOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow(): void {
        /*
         * The per-signal OTEL_EXPORTER_OTLP_LOGS_TIMEOUT bounds each log
         * export attempt in milliseconds (the signal-agnostic variable is
         * covered by EnvEdgeCasesTest). Same setup as the BLRP timeout test
         * above, so a collector slower than the bound drops the record;
         * OTEL_BLRP_EXPORT_TIMEOUT bounds the retry sequence.
         */
        $this->runOTel(
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('test')
                    ->emit(new LogRecord('otlp-timeout-log'));
            },
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT=100',
            'OTEL_BLRP_EXPORT_TIMEOUT=200',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=' . $this->baseUrl . '/v1/slow',
        );

        self::assertGreaterThanOrEqual(1, $this->slowRequests);
        self::assertSame([], $this->logs);
    }

    /**
     * An empty OTEL_TRACES_EXPORTER must be treated as unset, so the
     * default (otlp) exporter is used and the span is exported.
     */
    public function testEmptyTracesExporterEnvironmentVariableFallsBackToOtlp(): void
    {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $span->end();
            },
            'OTEL_TRACES_EXPORTER=',
        );

        self::assertNotEmpty($this->traces);
    }

    /**
     * Enum environment variables SHOULD be interpreted in a case-insensitive
     * manner: OTEL_TRACES_EXPORTER=OTLP must select the OTLP exporter, so
     * the span is exported.
     * 
     * open-telemetry/sdk currently matches exporter names case-sensitively
     * and fails initialization for unrecognized values.
     */
    public function testTracesExporterEnvironmentVariableIsCaseInsensitive(): void
    {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $span->end();
            },
            'OTEL_TRACES_EXPORTER=OTLP',
        );

        self::assertNotEmpty($this->traces);
    }

    /**
     * An unrecognized OTEL_EXPORTER_OTLP_PROTOCOL must be warned about and
     * gracefully ignored, so the default transport (http/protobuf) is used.
     *
     * open-telemetry/sdk currently fails initialization instead.
     */
    public function testUnrecognizedProtocolFallsBackToDefault(): void
    {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_PROTOCOL=carrier-pigeon',
        );

        self::assertNotEmpty($this->traces);

        foreach ($this->requestHeaders as $headers) {
            self::assertSame(
                ['application/x-protobuf'],
                array_change_key_case($headers)['content-type'],
            );
        }
    }

    /**
     * OTEL_EXPORTER_OTLP_HEADERS uses the W3C baggage format, so values are
     * percent encoded: x-probe=a%20b must arrive as "a b".
     */
    public function testExporterHeadersDecodePercentEncodedValues(): void
    {
        $this->runOTel(
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('probe')
                    ->spanBuilder('probe')
                    ->startSpan();

                $span->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS=x-probe=a%20b',
        );

        self::assertNotEmpty($this->traces);
        $values = $this->requestHeaders[0]['x-probe'] ?? [];
        if (is_array($values)) {
            $values = $values[0] ?? null;
        }

        self::assertSame('a b', $values);
    }

    /*
     * =========================================================================
     * Raw wire capture
     * =========================================================================
     */

    /** @var list<SocketHttpServer> */
    private array $rawServers = [];

    /**
     * Every request received by a raw capture server, in arrival order.
     *
     * @var list<array{target: string, headers: array<string, string>, body: string}>
     */
    private array $rawRequests = [];

    /**
     * Starts a capture server that records each request exactly as it arrives
     * on the wire - request target, headers and undecoded body - and answers
     * with an empty success response in the encoding the request used. Unlike
     * the collector built by OTelEndpointTrait it never parses or
     * re-serializes the payload, so tests can assert on the OTLP wire format
     * itself instead of on a capture that has been round-tripped through the
     * protobuf library.
     *
     * @return string base URL of the capture server
     */
    private function startRawCaptureServer(): string {
        $server = SocketHttpServer::createForDirectAccess(new NullLogger());

        $handler = new ClosureRequestHandler(function (Request $request): Response {
            $contentType = $request->getHeader('content-type');

            $this->rawRequests[] = [
                'target' => $request->getUri()->getPath(),
                'headers' => $request->getHeaders(),
                'body' => $request->getBody()->buffer(),
            ];

            return new Response(
                HttpStatus::OK,
                $contentType === null ? [] : ['content-type' => $contentType],
                $contentType === 'application/json' ? '{}' : '',
            );
        });

        $server->expose(new InternetAddress('127.0.0.1', 0));
        $server->start($handler, new DefaultErrorHandler());
        $this->rawServers[] = $server;

        /** @noinspection HttpUrlsUsage */
        return 'http://' . $server->getServers()[0]->getAddress()->toString();
    }

    private function stopRawCaptureServers(): void {
        foreach ($this->rawServers as $server) {
            $server->stop();
        }

        $this->rawServers = [];
    }
}
