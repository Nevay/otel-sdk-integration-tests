<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('spec')]
#[Group('config-file'), Group('logs')]
final class ConfigLogRecordTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Log record content
     * =========================================================================
     *
     * A logger provider configured via the config file must export log
     * records with full content (severity, typed bodies), like the
     * env-configured pipeline.
     */

    public function testLogRecordsExportedWithSeverityAndTypedBodies(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        encoding: json
            YAML,
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('config-test');

                $logger->emit((new LogRecord('warn-message'))
                    ->setSeverityNumber(13)
                    ->setSeverityText('Warning'));
                $logger->emit(new LogRecord(['nested' => ['key' => 'value'], 'count' => 2]));
            },
        );

        self::assertNotEmpty($this->logs);

        $records = $this->path(
            $this->logs[0],
            '$.resourceLogs[*].scopeLogs[*].logRecords',
        );

        self::assertSame(13, $records[0][0]['severityNumber']);
        self::assertSame('Warning', $records[0][0]['severityText']);

        /*
         * Map bodies are exported as OTLP kvlist values, including nested
         * maps; int64 values are encoded as strings in JSON.
         */
        self::assertSame(
            [
                'kvlistValue' => [
                    'values' => [
                        [
                            'key' => 'nested',
                            'value' => [
                                'kvlistValue' => [
                                    'values' => [
                                        ['key' => 'key', 'value' => ['stringValue' => 'value']],
                                    ],
                                ],
                            ],
                        ],
                        ['key' => 'count', 'value' => ['intValue' => '2']],
                    ],
                ],
            ],
            $records[0][1]['body'],
        );
    }

    /*
     * =========================================================================
     * Exception attributes
     * =========================================================================
     */

    /**
     * "If an exception is recorded, the log record SHOULD contain the
     * exception's attributes as defined in the common attribute dictionary …
     * If a user provided value for any of these attributes exists it SHOULD be
     * preferred."
     *
     * The record carries an exception and, at the same time, an explicit value
     * for one of the exception attributes.
     */
    public function testLogRecordExceptionAttributesAreExportedAndUserSuppliedValuesWin(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->logRecordBuilder()
                    ->setBody('exception-log')
                    ->setSeverityNumber(17)
                    ->setException(new \RuntimeException('sdk exception message'))
                    ->setAttribute('exception.message', 'user supplied')
                    ->setAttribute('user.attribute', 'kept')
                    ->emit();
            },
        );

        $values = [];
        foreach ($this->path(
            $this->logs[0],
            '$.resourceLogs[*].scopeLogs[*].logRecords[?(@.body.stringValue == "exception-log")].attributes[*]',
        ) as $attribute) {
            $values[$attribute['key']] = $this->attributeValue($attribute['value'] ?? []);
        }

        /*
         * The exception attributes of the common attribute dictionary are
         * recorded. Only the presence of the stack trace is pinned down: its
         * format is not specified.
         */
        self::assertArrayHasKey('exception.type', $values, 'Expected the exception type to be recorded.');
        self::assertSame('RuntimeException', $values['exception.type']);

        self::assertArrayHasKey('exception.stacktrace', $values, 'Expected the exception stack trace to be recorded.');
        self::assertNotSame('', $values['exception.stacktrace']);

        /* The user-supplied value for an exception attribute is preferred. */
        self::assertArrayHasKey('exception.message', $values, 'Expected the exception message to be recorded.');
        self::assertSame('user supplied', $values['exception.message']);

        self::assertSame('kept', $values['user.attribute'] ?? null, 'Expected an unrelated user attribute to be kept.');
    }

    /*
     * =========================================================================
     * Batch LogRecord Processor
     * =========================================================================
     */

    public function testBatchLogRecordProcessorMaxExportBatchSize(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    schedule_delay: 60000
                    max_queue_size: 10
                    max_export_batch_size: 2
                    export_timeout: 1000
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('config-test');

                for ($i = 1; $i <= 5; ++$i) {
                    $logger->emit(new LogRecord("log-{$i}"));
                }
            },
        );

        self::assertCount(3, $this->logs);

        self::assertCount(
            2,
            $this->logsInExport($this->logs[0]),
        );

        self::assertCount(
            2,
            $this->logsInExport($this->logs[1]),
        );

        self::assertCount(
            1,
            $this->logsInExport($this->logs[2]),
        );
    }

    public function testBatchLogRecordProcessorScheduleDelay(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    schedule_delay: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('scheduled-log'));
            },
        );

        self::assertNotEmpty($this->logs);

        self::assertSame(
            'scheduled-log',
            $this->pathFirst(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
                'a log record body string value',
            ),
        );
    }

    /*
     * =========================================================================
     * ForceFlush
     * =========================================================================
     */

    /**
     * "ForceFlush MUST invoke ForceFlush on all registered
     * LogRecordProcessors", and a processor with an exporter "SHOULD try to
     * call the exporter's Export with all LogRecords for which this was not
     * already done".
     *
     * Two batch processors are registered on two different collectors, both
     * with a schedule delay far beyond the runtime of the child, so an export
     * that arrives before the child reports that its forceFlush() call has
     * returned can only have been caused by that call. The first run is the
     * control: without a flush, neither sink is reached while the process is
     * running.
     */
    #[Group('async')]
    public function testLoggerProviderForceFlushExportsFromEveryRegisteredProcessor(): void {
        /* A second collector, so the two processors export to distinguishable sinks. */
        $server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $router = new Router($server, new NullLogger(), new DefaultErrorHandler());
        $secondSink = [];
        $secondSinkTimes = [];

        $router->addRoute('POST', 'v1/logs', new ClosureRequestHandler(function (Request $request) use (&$secondSink, &$secondSinkTimes): Response {
            $secondSinkTimes[] = microtime(true);

            return self::captureRequestBody($request, $secondSink[], ExportLogsServiceRequest::class, ExportLogsServiceResponse::class);
        }));

        $server->expose(new InternetAddress('127.0.0.1', 0));
        $server->start($router, new DefaultErrorHandler());

        try {
            /** @noinspection HttpUrlsUsage */
            $secondEndpoint = 'http://' . $server->getServers()[0]->getAddress()->toString() . '/v1/logs';

            $config = <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    schedule_delay: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                - batch:
                    schedule_delay: 60000
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_TEST_SECOND_LOGS_ENDPOINT}
            YAML;

            // Run 1: control, no flush.
            $output = $this->runOTelConfig(
                $config,
                static function (): void {
                    $logger = Globals::loggerProvider()->getLogger('config-test');

                    for ($i = 1; $i <= 3; ++$i) {
                        $logger->emit(new LogRecord("flush-log-{$i}"));
                    }

                    /* Stay alive without flushing: no schedule may expire. */
                    \Amp\delay(1);

                    echo 'STILL-RUNNING ' . microtime(true);
                },
                'OTEL_TEST_SECOND_LOGS_ENDPOINT=' . $secondEndpoint,
            );

            self::assertSame(
                1,
                preg_match('/STILL-RUNNING (?<time>[0-9.]+)/', $output, $mark),
                'The child process did not report a time at which it was still running.',
            );
            $beforeShutdown = (float) $mark['time'];

            /*
             * Both sinks are reachable, but only the shutdown flush reaches
             * them: nothing was exported while the process was running.
             */
            self::assertNotEmpty($this->logs, 'Expected the control run to export to the first sink at shutdown.');
            self::assertNotEmpty($secondSink, 'Expected the control run to export to the second sink at shutdown.');
            self::assertGreaterThan(
                $beforeShutdown,
                min($this->requestTimes),
                'Expected the control run to export to the first sink only after the process began to shut down.',
            );
            self::assertGreaterThan(
                $beforeShutdown,
                min($secondSinkTimes),
                'Expected the control run to export to the second sink only after the process began to shut down.',
            );

            $firstSinkOffset = count($this->logs);
            $firstArrivalOffset = count($this->requestTimes);
            $secondSinkOffset = count($secondSink);

            // Run 2: the same records, flushed through the provider.
            $output = $this->runOTelConfig(
                $config,
                static function (): void {
                    $logger = Globals::loggerProvider()->getLogger('config-test');

                    for ($i = 1; $i <= 3; ++$i) {
                        $logger->emit(new LogRecord("flush-log-{$i}"));
                    }

                    Globals::loggerProvider()->forceFlush();

                    echo 'FLUSHED ' . microtime(true);
                },
                'OTEL_TEST_SECOND_LOGS_ENDPOINT=' . $secondEndpoint,
            );

            self::assertSame(
                1,
                preg_match('/FLUSHED (?<time>[0-9.]+)/', $output, $mark),
                'The child process did not report the time its forceFlush() call returned.',
            );
            $flushedAt = (float) $mark['time'];

            $firstSink = array_slice($this->logs, $firstSinkOffset);
            $firstArrivals = array_slice($this->requestTimes, $firstArrivalOffset);
            $secondFlush = array_slice($secondSink, $secondSinkOffset);
            $secondArrivals = array_slice($secondSinkTimes, $secondSinkOffset);

            self::assertCount(1, $firstSink, 'Expected the flush to export to the first registered processor.');
            self::assertCount(1, $secondFlush, 'Expected the flush to export to the second registered processor.');

            /*
             * Both exports arrived while the child was still inside its
             * forceFlush() call, ie they were caused by the flush and not by
             * the shutdown that follows it.
             */
            self::assertLessThan(
                $flushedAt,
                $firstArrivals[0],
                'Expected forceFlush() to export the queued records of the first processor before returning.',
            );
            self::assertLessThan(
                $flushedAt,
                $secondArrivals[0],
                'Expected forceFlush() to export the queued records of the second processor before returning.',
            );

            $bodies = ['flush-log-1', 'flush-log-2', 'flush-log-3'];
            $logRecords = '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue';

            self::assertSame($bodies, $this->path($firstSink[0], $logRecords), 'Expected every queued record of the first processor to be exported.');
            self::assertSame($bodies, $this->path($secondFlush[0], $logRecords), 'Expected every queued record of the second processor to be exported.');
        } finally {
            $server->stop();
        }
    }

    /*
     * =========================================================================
     * LogRecord limits
     * =========================================================================
     */

    public function testLogRecordLimits(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              limits:
                attribute_count_limit: 2
                attribute_value_length_limit: 4

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                $record = new LogRecord('limited-log');

                $record->setAttributes([
                    'a1' => '123456789',
                    'a2' => '123456789',
                    'a3' => '123456789',
                ]);

                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit($record);
            },
        );

        self::assertCount(
            2,
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].attributes[*]',
            ),
        );

        self::assertSame(
            '1234',
            $this->pathFirst(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].attributes[?(@.key == "a1")].value.stringValue',
                'the string value of log record attribute "a1"',
            ),
        );
    }

    public function testLogRecordAttributeValueDepthLimit(): void {
        /*
         * With a depth limit of one, arrays inside attribute values are
         * replaced by empty arrays; scalar entries of the same array are
         * kept.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              limits:
                attribute_value_depth_limit: 1

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                $record = new LogRecord('depth-limit-log');

                $record->setAttributes([
                    'nested' => ['a' => ['b' => 'c'], 's' => 'keep'],
                ]);

                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit($record);
            },
        );

        $base = '$.resourceLogs[*].scopeLogs[*].logRecords[?(@.body.stringValue == "depth-limit-log")].attributes[?(@.key == "nested")].value.kvlistValue.values';

        self::assertSame(
            ['a', 's'],
            $this->path($this->logs[0], $base . '[*].key'),
        );

        self::assertSame(
            [['key' => 'a', 'value' => ['arrayValue' => []]]],
            $this->path($this->logs[0], $base . '[0]'),
        );

        self::assertSame(
            ['keep'],
            $this->path($this->logs[0], $base . '[1].value.stringValue'),
        );
    }

    #[Group('async')]
    public function testSimpleLogRecordProcessorExportsOnEmit(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - simple:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('simple-processor'));

                /*
                 * Stay alive after emitting: a batch processor would only
                 * export during the shutdown flush, so an early arrival
                 * proves the simple processor exported on emit.
                 */
                \Amp\delay(0.5);
            },
        );

        self::assertCount(1, $this->logs);
        self::assertSame(
            ['simple-processor'],
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
            ),
        );

        /*
         * The export request arrived well before the process exited: it was
         * sent when the record was emitted, not by the shutdown flush.
         */
        self::assertGreaterThan(
            0.25,
            microtime(true) - $this->requestTimes[0],
        );
    }

    #[Group('traces')]
    public function testLogRecordWithEventNameIsBridgedToSpanEvent(): void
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

            logger_provider:
              processors:
                - event_to_span_event_bridge/development:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('config-test')
                    ->spanBuilder('bridge-parent')
                    ->startSpan();

                $scope = $span->activate();

                /*
                 * A log record with an event name, emitted while the span is
                 * active in the current context, is bridged to a span event.
                 */
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->logRecordBuilder()
                    ->setBody('a log with an event name')
                    ->setEventName('bridge.event')
                    ->setAttribute('k', 'v')
                    ->emit();

                $scope->detach();
                $span->end();
            },
        );

        /*
         * The span carries the log record as an event, including its
         * attributes.
         */
        $events = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].scopeSpans[*].spans[?(@.name == "bridge-parent")].events[?(@.name == "bridge.event")]',
        );

        self::assertCount(1, $events);
        self::assertSame(
            [['key' => 'k', 'value' => ['stringValue' => 'v']]],
            $events[0]['attributes'],
        );

        /*
         * The bridge is additive: the log record is still exported through
         * the regular log pipeline, carrying its event name.
         */
        $logRecords = $this->logsInExport($this->logs[0]);

        self::assertCount(1, $logRecords);
        self::assertSame('bridge.event', $logRecords[0]['eventName']);
    }

    /*
     * =========================================================================
     * otlp_http exporter options (logs)
     * =========================================================================
     */

    public function testOtlpHttpExporterHeadersAreSentToCollector(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        headers:
                          - name: auth
                            value: config-token
                          - name: x-custom
                            value: v2
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('config-headers'));
            },
        );

        self::assertNotEmpty($this->logs);

        $headers = array_change_key_case($this->requestHeaders[0]);
        self::assertSame(['config-token'], $headers['auth']);
        self::assertSame(['v2'], $headers['x-custom']);
    }

    public function testOtlpHttpGzipCompressionIsApplied(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        compression: gzip
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('config-gzip'));
            },
        );

        self::assertNotEmpty($this->logs);

        $headers = array_change_key_case($this->requestHeaders[0]);
        self::assertSame(['gzip'], $headers['content-encoding']);

        self::assertContains(
            'config-gzip',
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
            ),
        );
    }

    public function testOtlpHttpEncodingJsonIsApplied(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        encoding: json
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('config-json'));
            },
        );

        self::assertNotEmpty($this->logs);

        $headers = array_change_key_case($this->requestHeaders[0]);
        self::assertSame(['application/json'], $headers['content-type']);
    }

    #[Group('async')]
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

            logger_provider:
              processors:
                - batch:
                    export_timeout: 600
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        timeout: 300
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('config-timeout'));
            },
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=' . str_replace(
                '/v1/logs',
                '/v1/slow',
                $this->env['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT'],
            ),
        );

        /*
         * The export was attempted... the slow route delays its response
         * beyond the 300 ms timeout, so the payload is dropped and the
         * process still shuts down cleanly.
         */
        self::assertGreaterThanOrEqual(1, $this->slowRequests);
        self::assertSame([], $this->logs);
    }

    public function testOtlpHttpMaxRequestSizeBlocksOversizedExports(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        max_request_size: 1
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('config-oversized'));
            },
        );

        self::assertSame([], $this->logs);
        self::assertStringContainsString(
            'maximum request size',
            strtolower($this->lastStderr),
        );
    }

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

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        encoding: json
                        max_response_size: 1
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('config-oversized-response'));
            },
        );

        self::assertStringContainsString(
            'buffer length limit',
            strtolower($this->lastStderr),
        );
    }

    public function testConsoleExporterWritesLogsToStdout(): void {
        $output = $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      console:
            YAML,
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('console-log'));
            },
        );

        /*
         * The specification leaves the console exporter's output format
         * unspecified ("can vary between implementations"), so we only pin
         * down that the record reaches stdout and does not go to the OTLP
         * HTTP collector.
         */
        self::assertStringContainsString('console-log', $output);
        self::assertSame([], $this->logs);
    }

    #[Group('logs')]
    public function testOtlpFileExporterWritesLogsToNewlineDelimitedJson(): void {
        $file = tempnam(sys_get_temp_dir(), 'otlp-file-logs');

        try {
            $this->runOTelConfig(
                <<<'YAML'
                file_format: "1.2"

                logger_provider:
                  processors:
                    - batch:
                        exporter:
                          otlp_file/development:
                            output_stream: "file://${env:OTEL_TEST_LOG_FILE_OUTPUT_PATH}"
                YAML, static function (): void {
                Globals::loggerProvider()
                    ->getLogger('config-test')
                    ->emit(new LogRecord('file-log'));
            },
                'OTEL_TEST_LOG_FILE_OUTPUT_PATH=' . $file,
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
                ['file-log'],
                $this->path(
                    $payloads[0],
                    '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
                ),
            );
        } finally {
            @unlink($file);
        }
    }
}
