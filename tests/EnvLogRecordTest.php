<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('env'), Group('logs')]
final class EnvLogRecordTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * LogRecord limits
     * =========================================================================
     */

    public function testLogRecordAttributeCountLimit(): void {
        $this->runOTel(
            static function (): void {
                $record = new LogRecord('log-attributes');

                $record->setAttributes([
                    'a1' => '1',
                    'a2' => '2',
                    'a3' => '3',
                ]);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->emit($record);
            },
            'OTEL_LOGRECORD_ATTRIBUTE_COUNT_LIMIT=2',
        );

        self::assertCount(
            2,
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[0].attributes[*]',
            ),
        );
    }

    public function testLogRecordAttributeValueLengthLimit(): void {
        $this->runOTel(
            static function (): void {
                $record = new LogRecord('log-value');

                $record->setAttributes([
                    'test.attribute' => 'abcdefghij',
                ]);

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->emit($record);
            },
            'OTEL_LOGRECORD_ATTRIBUTE_VALUE_LENGTH_LIMIT=4',
        );

        self::assertSame(
            'abcd',
            $this->pathFirst(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[0].attributes[?(@.key == "test.attribute")].value.stringValue',
                'the string value of log record attribute "test.attribute"',
            ),
        );
    }

    /*
     * =========================================================================
     * Batch LogRecord Processor
     * =========================================================================
     */

    public function testBlrpMaxExportBatchSize(): void {
        $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                for ($i = 1; $i <= 5; ++$i) {
                    $logger->emit(new LogRecord("log-{$i}"));
                }
            },
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE=2',
            'OTEL_BLRP_MAX_QUEUE_SIZE=10',
            'OTEL_BLRP_SCHEDULE_DELAY=60000',
        );

        self::assertCount(3, $this->logs);

        self::assertCount(2, $this->logsInExport($this->logs[0]));
        self::assertCount(2, $this->logsInExport($this->logs[1]));
        self::assertCount(1, $this->logsInExport($this->logs[2]));
    }

    /**
     * "maxExportBatchSize - the maximum batch size of every export. It must
     * be smaller or equal to maxQueueSize. The default value is 512."
     *
     * No batch size is configured here, and OTEL_BLRP_SCHEDULE_DELAY is set
     * far beyond the runtime of the child, so an export that arrives while
     * the process is still running can only have been triggered by a full
     * export batch - which therefore reveals the default batch size. The
     * child marks the moment at which it is still running: an export that
     * arrived before that mark was not the shutdown flush.
     */
    #[Group('async')]
    public function testBlrpDefaultMaxExportBatchSizeExportsAFullBatchBeforeShutdown(): void {
        $output = $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                for ($i = 1; $i <= 600; ++$i) {
                    $logger->emit(new LogRecord("batch-{$i}"));
                }

                /*
                 * Stay alive after emitting: the batch-size-triggered export
                 * is dispatched asynchronously, so give it time to reach the
                 * collector. The mark is taken while the process is still
                 * running, ie before any shutdown flush could have happened.
                 */
                \Amp\delay(2);

                echo 'STILL-RUNNING ' . microtime(true);
            },
            'OTEL_BLRP_SCHEDULE_DELAY=60000',
        );

        self::assertSame(
            1,
            preg_match('/STILL-RUNNING (?<time>[0-9.]+)/', $output, $mark),
            'The child process did not report a time at which it was still running.',
        );
        $stillRunning = (float) $mark['time'];

        self::assertNotEmpty($this->logs, 'Expected an export before the child stopped running.');

        /*
         * The first export arrived while the process was still running, so it
         * was triggered by the export batch becoming full rather than by the
         * shutdown flush.
         */
        self::assertLessThan(
            $stillRunning,
            $this->requestTimes[0],
            'Expected an export that was triggered by the batch size while the process was still running.',
        );

        self::assertCount(
            512,
            $this->logsInExport($this->logs[0]),
            'Expected the batch-size-triggered export to carry the default batch size of 512 log records.',
        );

        /* Nothing is lost: the remainder is exported by the shutdown flush. */
        self::assertSame(
            600,
            array_sum(
                array_map(
                    fn(string $payload): int => count($this->logsInExport($payload)),
                    $this->logs,
                ),
            ),
            'Expected all 600 emitted log records to be exported.',
        );
    }

    public function testBlrpMaxQueueSize(): void {
        $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                for ($i = 1; $i <= 5; ++$i) {
                    $logger->emit(new LogRecord("log-{$i}"));
                }
            },
            'OTEL_BLRP_MAX_QUEUE_SIZE=2',
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE=2',
            'OTEL_BLRP_SCHEDULE_DELAY=60000',
        );

        $exported = array_sum(
            array_map(
                fn(string $payload): int => count($this->logsInExport($payload)),
                $this->logs,
            ),
        );

        self::assertLessThanOrEqual(5, $exported);
        self::assertGreaterThan(0, $exported);
    }

    /*
     * Mirror of EnvBatchSpanProcessorTest::testBspDropsSpansWhenQueueIsFull:
     * log records are dropped once the queue is full, and OnEmit SHOULD NOT
     * block (SDK spec), so a full batch is exported asynchronously while new
     * records can still arrive and fill the queue.
     *
     * tbachert/otel-sdk defers exports to its event loop, which exhibits
     * exactly this behavior. The official SDK instead flushes synchronously
     * after every record (autoFlush hardcoded to true), so in a single-threaded
     * scenario the queue never fills and all records are exported — a
     * deviation from the spec's non-blocking requirement that makes the drop
     * path unobservable there.
     */
    public function testBlrpDropsLogRecordsWhenQueueIsFull(): void {
        $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                /*
                 * Four log records are emitted before the first export; with
                 * a queue size of two, the last two must be dropped.
                 */
                for ($i = 0; $i < 4; $i++) {
                    $logger->emit(new LogRecord("overflow-$i"));
                }
            },
            'OTEL_BLRP_MAX_QUEUE_SIZE=2',
            'OTEL_BLRP_MAX_EXPORT_BATCH_SIZE=1',
        );

        self::assertNotEmpty($this->logs);

        /*
         * Only the first two records fit into the queue; the rest are lost.
         */
        $bodies = [];

        foreach ($this->logs as $payload) {
            $bodies = [...$bodies, ...$this->path(
                $payload,
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
            )];
        }

        self::assertSame(['overflow-0', 'overflow-1'], $bodies);
    }

    public function testBlrpScheduleDelayDoesNotLoseLogsAfterFlush(): void {
        $this->runOTel(
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('test')
                    ->emit(new LogRecord('scheduled-log'));
            },
            'OTEL_BLRP_SCHEDULE_DELAY=60000',
        );

        self::assertNotEmpty($this->logs);
    }

    #[Group('async')]
    public function testBlrpExportTimeout(): void {
        /*
         * OTEL_BLRP_EXPORT_TIMEOUT bounds the entire log export call in
         * milliseconds — including any retry backoff after a timed-out
         * attempt — so the process shuts down promptly without any
         * vendor-specific configuration. The /v1/slow route answers 500 ms
         * after the request, beyond the 100 ms bound, so the export is
         * cancelled and the record dropped.
         */
        $this->runOTel(
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('test')
                    ->emit(new LogRecord('timeout-log'));
            },
            'OTEL_BLRP_EXPORT_TIMEOUT=100',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=' . $this->baseUrl . '/v1/slow',
        );

        /*
         * The export was attempted... the slow route delays its response
         * beyond the 100 ms timeout...
         */
        self::assertGreaterThanOrEqual(1, $this->slowRequests);

        /*
         * ...so the record was never delivered.
         */
        self::assertSame([], $this->logs);
    }


    /*
     * =========================================================================
     * Log details
     * =========================================================================
     */

    /**
     * "If Observed Timestamp is not explicitly set by the component which
     * observes the log record it MUST be set to the current time by the SDK."
     *
     * The record is emitted without a timestamp and without an observed
     * timestamp. The child marks the moment just before the emit, so the
     * observed timestamp the SDK filled in must lie between that mark and the
     * arrival of the export it triggered.
     */
    public function testObservedTimestampIsSetByTheSdkWhenUnspecified(): void {
        $output = $this->runOTel(
            static function (): void {
                echo 'BEFORE-EMIT ' . microtime(true) . "\n";

                Globals::loggerProvider()
                    ->getLogger('test')
                    ->logRecordBuilder()
                    ->setBody('observed-timestamp')
                    ->emit();
            },
        );

        self::assertSame(
            1,
            preg_match('/BEFORE-EMIT (?<time>[0-9.]+)/', $output, $mark),
            'The child process did not report the time before it emitted the log record.',
        );

        self::assertNotEmpty($this->logs, 'Expected the emitted log record to be exported.');

        $record = $this->pathFirst(
            $this->logs[0],
            '$.resourceLogs[*].scopeLogs[*].logRecords[?(@.body.stringValue == "observed-timestamp")]',
            'the log record emitted without a timestamp',
        );

        self::assertArrayHasKey(
            'observedTimeUnixNano',
            $record,
            'Expected the SDK to set the observed timestamp on a record that was emitted without one.',
        );

        $observed = (int) $record['observedTimeUnixNano'];

        self::assertGreaterThanOrEqual(
            (int) ($mark['time'] * 1000000000),
            $observed,
            'Expected the observed timestamp to be the time at which the record was observed, not a time before the emit.',
        );

        self::assertLessThanOrEqual(
            (int) ($this->requestTimes[0] * 1000000000),
            $observed,
            'Expected the observed timestamp to be set when the record was observed, not when it was exported.',
        );

        /*
         * Only the observed timestamp was filled in: the record's own
         * timestamp was never set. (proto3 JSON omits zero-valued scalars,
         * so an unset timestamp is either absent or zero.)
         */
        self::assertSame(0, (int) ($record['timeUnixNano'] ?? 0));
    }

    public function testLogSeverityNumberAndTextAreExported(): void {
        $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                $logger->emit((new LogRecord('debug-message'))->setSeverityNumber(5));
                $logger->emit((new LogRecord('warn-message'))
                    ->setSeverityNumber(13)
                    ->setSeverityText('Warning'));
            },
        );

        self::assertNotEmpty($this->logs);

        $records = $this->path(
            $this->logs[0],
            '$.resourceLogs[*].scopeLogs[*].logRecords',
        );

        $byBody = [];
        foreach ($records[0] as $record) {
            $byBody[$record['body']['stringValue']] = $record;
        }

        self::assertSame(5, $byBody['debug-message']['severityNumber']);
        self::assertArrayNotHasKey('severityText', $byBody['debug-message']);

        /*
         * The severity text is only exported when explicitly set.
         */
        self::assertSame(13, $byBody['warn-message']['severityNumber']);
        self::assertSame('Warning', $byBody['warn-message']['severityText']);
    }

    public function testLogBodySupportsNonStringTypes(): void {
        $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                $logger->emit(new LogRecord(true));
                $logger->emit(new LogRecord(3.5));
                $logger->emit(new LogRecord(1234567890123));
            },
        );

        self::assertNotEmpty($this->logs);

        $bodies = $this->path(
            $this->logs[0],
            '$.resourceLogs[*].scopeLogs[*].logRecords[*].body',
        );

        /*
         * Log bodies are exported as OTLP any values: booleans, doubles,
         * and int64 (encoded as a string in JSON).
         */
        self::assertContains(['boolValue' => true], $bodies);
        self::assertContains(['doubleValue' => 3.5], $bodies);
        self::assertContains(['intValue' => '1234567890123'], $bodies);
    }

    public function testLogBodySupportsNestedMaps(): void {
        $this->runOTel(
            static function (): void {
                $logger = Globals::loggerProvider()->getLogger('test');

                $logger->emit(new LogRecord(['nested' => ['key' => 'value'], 'count' => 2]));
            },
        );

        self::assertNotEmpty($this->logs);

        /*
         * Map bodies are exported as OTLP kvlist values, including nested
         * maps; int64 values are encoded as strings in JSON.
         */
        $body = $this->pathFirst(
            $this->logs[0],
            '$.resourceLogs[*].scopeLogs[*].logRecords[*].body',
            'a log record body',
        );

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
            $body,
        );
    }

    /**
     * A limit of zero means "no items allowed": with
     * OTEL_LOGRECORD_ATTRIBUTE_COUNT_LIMIT=0 no attributes may be exported on
     * the log record.
     */
    public function testZeroAttributeCountLimitDropsAllAttributes(): void
    {
        $this->runOTel(
            static function (): void {
                $record = new LogRecord('zero-attrs');

                $record->setAttributes([
                    'a1' => '1',
                    'a2' => '2',
                ]);

                Globals::loggerProvider()
                    ->getLogger('probe')
                    ->emit($record);
            },
            'OTEL_LOGRECORD_ATTRIBUTE_COUNT_LIMIT=0',
        );

        self::assertCount(
            0,
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[?(@.body.stringValue == "zero-attrs")].attributes[*]',
            ),
        );
    }

    /**
     * OTEL_LOGS_EXPORTER=console must export log records to stdout.
     */
    public function testLogsConsoleExporterWritesToStdout(): void
    {
        $output = $this->runOTel(
            static function (): void {
                $record = new LogRecord('probe-log-body');

                Globals::loggerProvider()
                    ->getLogger('probe')
                    ->emit($record);
            },
            'OTEL_LOGS_EXPORTER=console',
        );

        self::assertStringContainsString('probe-log-body', $output);
    }
}
