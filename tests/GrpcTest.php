<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use Amp\Future;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\Http\Server\SocketHttpServer;
use Amp\Http\Server\Trailers;
use Amp\Http\HttpStatus;
use Amp\DeferredFuture;
use Amp\Process\Process;
use Amp\Socket\BindContext;
use Amp\Socket\Certificate;
use Amp\Socket\InternetAddress;
use Amp\Socket\ResourceServerSocketFactory;
use Amp\Socket\ServerTlsContext;
use Amp\TimeoutCancellation;
use Amp\TimeoutException;
use Closure;
use Composer\InstalledVersions;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceResponse;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Path;
use Throwable;
use function Amp\async;

/**
 * Exports over gRPC. The SDK's gRPC exporters do not use the PHP grpc
 * extension; they speak length-prefixed protobuf frames (gRPC over HTTP/2)
 * with the amphp HTTP client, so this class serves them from a TLS capture
 * server with the HTTP/2 driver enabled.
 *
 * Plaintext endpoints (http:// and tls.insecure) use h2c prior knowledge,
 * which no gRPC server in this environment can serve: the amphp HTTP server
 * only speaks HTTP/2 over TLS (ALPN) or via the opt-in h2c UPGRADE
 * mechanism, and a C-core based server (PHP grpc extension) cannot complete
 * an HTTP/2 exchange at all in this environment (it resets every connection
 * right after the preface, regardless of client). The plaintext tests
 * therefore verify the dial itself — that the exporter connects in plaintext
 * and speaks the HTTP/2 preface — against a raw TCP listener. End-to-end
 * plaintext export has been verified manually against a reference collector
 * (opentelemetry-collector).
 */
#[Group('spec')]
final class GrpcTest extends TestCase {
    use OTelEndpointTrait;

    private const CERT = __DIR__ . '/fixtures/tls/cert.pem';
    private const KEY  = __DIR__ . '/fixtures/tls/key.pem';

    /**
     * A second, distinct self-signed pair used as the mTLS client
     * certificate: because it differs from the CA/server fixture, a
     * transport that presents the wrong file (or none) fails the
     * handshake instead of silently passing.
     */
    private const CLIENT_CERT = __DIR__ . '/fixtures/tls/client_cert.pem';
    private const CLIENT_KEY  = __DIR__ . '/fixtures/tls/client_key.pem';

    /** @var list<SocketHttpServer> */
    private array $servers = [];
    private string $grpcBaseUrl = '';

    /** Compression flag of the most recent captured gRPC frame. */
    private int $lastGrpcCompressed = 0;

    protected function setUp(): void {
        parent::setUp();

        [$server, $this->grpcBaseUrl] = $this->createGrpcCaptureServer('0');
    }

    protected function tearDown(): void {
        foreach ($this->servers as $server) {
            $server->stop();
        }

        parent::tearDown();
    }

    /**
     * @return array{SocketHttpServer, string} [server, base URL]
     */
    private function createGrpcCaptureServer(string $grpcStatus, bool $requireClientCertificate = false): array {
        $server = SocketHttpServer::createForDirectAccess(new NullLogger());
        $router = new Router($server, new NullLogger(), new DefaultErrorHandler());

        $router->addRoute('POST', 'opentelemetry.proto.collector.trace.v1.TraceService/Export', new ClosureRequestHandler(function (Request $request) use ($grpcStatus): Response {
            $this->requestHeaders[] = $request->getHeaders();

            return self::captureGrpcBody(
                $request,
                $this->traces[],
                $this->lastGrpcCompressed,
                ExportTraceServiceRequest::class,
                ExportTraceServiceResponse::class,
                $grpcStatus,
            );
        }));

        $router->addRoute('POST', 'opentelemetry.proto.collector.metrics.v1.MetricsService/Export', new ClosureRequestHandler(function (Request $request) use ($grpcStatus): Response {
            return self::captureGrpcBody(
                $request,
                $this->metrics[],
                $this->lastGrpcCompressed,
                ExportMetricsServiceRequest::class,
                ExportMetricsServiceResponse::class,
                $grpcStatus,
            );
        }));

        $router->addRoute('POST', 'opentelemetry.proto.collector.logs.v1.LogsService/Export', new ClosureRequestHandler(function (Request $request) use ($grpcStatus): Response {
            return self::captureGrpcBody(
                $request,
                $this->logs[],
                $this->lastGrpcCompressed,
                ExportLogsServiceRequest::class,
                ExportLogsServiceResponse::class,
                $grpcStatus,
            );
        }));

        $tlsContext = (new ServerTlsContext())
            ->withDefaultCertificate(new Certificate(self::CERT, self::KEY));

        if ($requireClientCertificate) {
            /*
             * Peer name verification must be disabled: with an empty
             * peer_name PHP compares the client certificate's CN against
             * an empty string and fails the handshake.
             */
            $tlsContext = $tlsContext
                ->withPeerVerification()
                ->withoutPeerNameVerification()
                ->withCaFile(self::CLIENT_CERT);
        }

        $server->expose(
            new InternetAddress('127.0.0.1', 0),
            (new BindContext())->withTlsContext($tlsContext),
        );

        $server->start($router, new DefaultErrorHandler());
        $this->servers[] = $server;

        return [$server, 'https://127.0.0.1:' . $server->getServers()[0]->getAddress()->getPort()];
    }

    /**
     * Unpacks a single gRPC frame (5-byte prefix + protobuf payload),
     * captures the message as JSON, and responds with an empty framed
     * response plus the configured grpc-status trailer.
     */
    private static function captureGrpcBody(
        Request $request,
        mixed &$slot,
        int &$compressed,
        string $messageType,
        string $responseType,
        string $grpcStatus,
    ): Response {
        $body = $request->getBody()->buffer();

        $prefix = unpack('Ccompressed/Nlength', substr($body, 0, 5));
        $payload = substr($body, 5);
        $compressed = $prefix['compressed'];

        if ($prefix['compressed']) {
            $payload = \gzdecode($payload) ?? throw new RuntimeException('Failed to gunzip gRPC frame');
        }

        $message = new $messageType();
        // Raised recursion limit so deeply nested attribute values (truncated
        // at the spec's default depth of 64) survive the capture. The limit
        // argument is only accepted by the C extension since protobuf 5.36
        // (https://github.com/protocolbuffers/protobuf/pull/27874); on older
        // versions fall back to the default limit.
        if (($v = phpversion('protobuf')) === false || version_compare($v, '5.36.0', '>=')) {
            $message->mergeFromString($payload, 65535);
        } else {
            $message->mergeFromString($payload);
        }
        $slot = $message->serializeToJsonString(\Google\Protobuf\PrintOptions::ALWAYS_PRINT_ENUMS_AS_INTS);

        $responseBody = (new $responseType())->serializeToString();
        $frame = pack('CN', 0, strlen($responseBody)) . $responseBody;

        return new Response(
            HttpStatus::OK,
            ['content-type' => 'application/grpc+proto'],
            $frame,
            new Trailers(Future::complete(['grpc-status' => $grpcStatus]), ['grpc-status']),
        );
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcProtocolExportsSpans(): void {
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('grpc-test')
                    ->spanBuilder('grpc-span')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE=' . self::CERT,
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['grpc-span'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('config-file'), Group('traces')]
    public function testConfigFileGrpcExporterExportsSpans(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_grpc:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                        tls:
                          ca_file: ${OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE}
            YAML, static function (): void {
            Globals::tracerProvider()->getTracer('grpc-test')
                ->spanBuilder('grpc-config-span')
                ->startSpan()
                ->end();
        },
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE=' . self::CERT,
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['grpc-config-span'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcProtocolSendsConfiguredHeadersAsMetadata(): void {
        /*
         * The OTLP exporter spec applies the configured headers to every
         * export request; in gRPC mode they travel as metadata on the RPC.
         */
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('grpc-test')
                    ->spanBuilder('grpc-headers')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE=' . self::CERT,
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS=x-probe-header=probe-value,auth=grpc-token',
        );

        self::assertCount(1, $this->traces);

        $headers = array_change_key_case($this->requestHeaders[0] ?? []);
        self::assertSame(['probe-value'], $headers['x-probe-header'] ?? null);
        self::assertSame(['grpc-token'], $headers['auth'] ?? null);
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcWithoutTls(): void {
        $this->assertPlaintextGrpcDial(static fn (int $port): array => [
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "http://127.0.0.1:$port",
        ]);
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcInsecureEnvVarDialsPlaintext(): void {
        /*
         * A schemeless gRPC endpoint is secure by default; the per-signal
         * insecure variable switches it to a plaintext (h2c) dial.
         */
        $this->assertPlaintextGrpcDial(static fn (int $port): array => [
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "127.0.0.1:$port",
            'OTEL_EXPORTER_OTLP_TRACES_INSECURE' => 'true',
        ]);
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcSchemelessEndpointIsSecureByDefault(): void {
        $this->assertGrpcDial(
            static fn (int $port): array => [
                'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc',
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "127.0.0.1:$port",
            ],
            "\x16\x03",
        );
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcHttpsSchemeTakesPrecedenceOverInsecureEnvVar(): void {
        /*
         * protocol/exporter.md, "Endpoint (OTLP/gRPC)": "A scheme of `https`
         * indicates a secure connection and takes precedence over the
         * `insecure` configuration setting." The generic insecure variable is
         * set to true, so only the explicit scheme may decide the transport:
         * the first bytes on the connection must be a TLS ClientHello record
         * (0x16 0x03), not the HTTP/2 connection preface of a plaintext dial.
         */
        $this->assertGrpcDial(
            static fn (int $port): array => [
                'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc',
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "https://127.0.0.1:$port",
                'OTEL_EXPORTER_OTLP_INSECURE' => 'true',
            ],
            "\x16\x03",
        );
    }

    #[Group('env'), Group('traces')]
    public function testGenericGrpcInsecureEnvVarDialsPlaintext(): void {
        $this->assertPlaintextGrpcDial(static fn (int $port): array => [
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "127.0.0.1:$port",
            'OTEL_EXPORTER_OTLP_INSECURE' => 'true',
        ]);
    }

    #[Group('env'), Group('traces')]
    public function testPerSignalGrpcInsecureOverridesGeneric(): void {
        /*
         * The per-signal variable takes precedence over the generic one, even
         * when it explicitly disables insecure mode.
         */
        $this->assertGrpcDial(
            static fn (int $port): array => [
                'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc',
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => "127.0.0.1:$port",
                'OTEL_EXPORTER_OTLP_INSECURE' => 'true',
                'OTEL_EXPORTER_OTLP_TRACES_INSECURE' => 'false',
            ],
            "\x16\x03",
        );
    }

    #[Group('env'), Group('metrics')]
    public function testMetricsInsecureEnvVarDialsPlaintext(): void {
        $this->assertPlaintextGrpcDial(
            static fn (int $port): array => [
                'OTEL_EXPORTER_OTLP_METRICS_PROTOCOL' => 'grpc',
                'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT' => "127.0.0.1:$port",
                'OTEL_EXPORTER_OTLP_METRICS_INSECURE' => 'true',
            ],
            static function (): void {
                Globals::meterProvider()->getMeter('grpc-test')
                    ->createCounter('grpc-metric')
                    ->add(1);
            },
        );
    }

    #[Group('env'), Group('logs')]
    public function testLogsInsecureEnvVarDialsPlaintext(): void {
        $this->assertPlaintextGrpcDial(
            static fn (int $port): array => [
                'OTEL_EXPORTER_OTLP_LOGS_PROTOCOL' => 'grpc',
                'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => "127.0.0.1:$port",
                'OTEL_EXPORTER_OTLP_LOGS_INSECURE' => 'true',
            ],
            static function (): void {
                Globals::loggerProvider()->getLogger('grpc-test')
                    ->logRecordBuilder()
                    ->setBody('grpc-log')
                    ->emit();
            },
        );
    }

    #[Group('config-file'), Group('traces')]
    public function testConfigFileInsecureGrpcExporter(): void {
        $configFile = null;

        $this->assertPlaintextGrpcDial(static function (int $port) use (&$configFile): array {
            $configFile = sys_get_temp_dir() . '/otel-test-grpc-insecure-' . uniqid() . '.yaml';
            file_put_contents($configFile,
                <<<'YAML'
                file_format: "1.2"

                tracer_provider:
                  processors:
                    - batch:
                        exporter:
                          otlp_grpc:
                            endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
                            tls:
                              insecure: true
                YAML);

            return [
                'OTEL_CONFIG_FILE' => $configFile,
                'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => '127.0.0.1:' . $port,
            ];
        });

        @unlink($configFile ?? '');
    }

    #[Group('config-file'), Group('metrics')]
    public function testConfigFileGrpcExporterExportsMetrics(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            meter_provider:
              readers:
                - periodic:
                    interval: 60000
                    exporter:
                      otlp_grpc:
                        endpoint: ${OTEL_EXPORTER_OTLP_METRICS_ENDPOINT}
                        tls:
                          ca_file: ${OTEL_EXPORTER_OTLP_METRICS_CERTIFICATE}
            YAML, static function (): void {
            Globals::meterProvider()
                ->getMeter('grpc-test')
                ->createCounter('grpc-config-metric', 'requests')
                ->add(1);
        },
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_METRICS_CERTIFICATE=' . self::CERT,
        );

        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty(
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "grpc-config-metric")]',
            ),
        );
    }

    #[Group('config-file'), Group('logs')]
    public function testConfigFileGrpcExporterExportsLogs(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            logger_provider:
              processors:
                - batch:
                    exporter:
                      otlp_grpc:
                        endpoint: ${OTEL_EXPORTER_OTLP_LOGS_ENDPOINT}
                        tls:
                          ca_file: ${OTEL_EXPORTER_OTLP_LOGS_CERTIFICATE}
            YAML, static function (): void {
            Globals::loggerProvider()
                ->getLogger('grpc-test')
                ->emit(new LogRecord('grpc-config-log'));
        },
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_LOGS_CERTIFICATE=' . self::CERT,
        );

        self::assertNotEmpty($this->logs);
        self::assertContains(
            'grpc-config-log',
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
            ),
        );
    }

    #[Group('env'), Group('traces')]
    public function testEnvGrpcGzipCompressionIsApplied(): void {
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('grpc-test')
                    ->spanBuilder('grpc-gzip-span')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE=' . self::CERT,
            'OTEL_EXPORTER_OTLP_TRACES_COMPRESSION=gzip',
        );

        /*
         * The frame arrives with the compression flag set; after
         * decompression the span is intact.
         */
        self::assertSame(1, $this->lastGrpcCompressed);

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['grpc-gzip-span'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('env'), Group('traces'), Group('metrics'), Group('logs')]
    public function testGenericGrpcProtocolAppliesToAllSignals(): void {
        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('grpc-test')
                    ->spanBuilder('grpc-generic-span')
                    ->startSpan()
                    ->end();

                Globals::meterProvider()
                    ->getMeter('grpc-test')
                    ->createCounter('generic.counter', 'requests', 'a probe counter')
                    ->add(1);

                Globals::loggerProvider()
                    ->getLogger('grpc-test')
                    ->emit(new LogRecord('generic log record'));
            },
            'OTEL_EXPORTER_OTLP_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_ENDPOINT=' . $this->grpcBaseUrl,
            'OTEL_EXPORTER_OTLP_CERTIFICATE=' . self::CERT,
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['grpc-generic-span'],
            $this->spanNames($this->traces[0]),
        );

        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty($this->logs);
    }

    #[Group('env'), Group('traces')]
    public function testGrpcErrorStatusIsReportedWithoutRetry(): void {
        /*
         * The second server answers every export with grpc-status 3
         * (InvalidArgument), which is not retryable: the request is made
         * exactly once and the failure is reported.
         */
        [, $errorBaseUrl] = $this->createGrpcCaptureServer('3');

        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('grpc-test')
                    ->spanBuilder('grpc-error-span')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $errorBaseUrl,
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE=' . self::CERT,
        );

        /*
         * Both SDKs report the failed export on stderr, but they word the
         * gRPC status differently (one names InvalidArgument, the other logs
         * an empty exception message), so only the shared failure phrase is
         * asserted.
         */
        self::assertCount(1, $this->traces);
        self::assertStringContainsString(
            'export failure',
            strtolower($this->lastStderr),
        );
    }

    #[Group('env'), Group('traces')]
    public function testGrpcClientCertificateIsPresentedAndVerified(): void {
        /*
         * The mTLS server trusts only the dedicated client certificate
         * fixture: the handshake completes only if the SDK presents
         * _CLIENT_CERTIFICATE/_CLIENT_KEY over gRPC. A transport that
         * forwards the CA file as the client certificate (or no client
         * certificate at all) fails the handshake and exports nothing.
         */
        [, $mtlsBaseUrl] = $this->createGrpcCaptureServer('0', requireClientCertificate: true);

        $this->runOTel(
            static function (): void {
                Globals::tracerProvider()->getTracer('grpc-test')
                    ->spanBuilder('grpc-mtls-span')
                    ->startSpan()
                    ->end();
            },
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=' . $mtlsBaseUrl,
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE=' . self::CERT,
            'OTEL_EXPORTER_OTLP_TRACES_CLIENT_CERTIFICATE=' . self::CLIENT_CERT,
            'OTEL_EXPORTER_OTLP_TRACES_CLIENT_KEY=' . self::CLIENT_KEY,
        );

        self::assertCount(1, $this->traces);
        self::assertSame(
            ['grpc-mtls-span'],
            $this->spanNames($this->traces[0]),
        );
    }

    #[Group('env'), Group('metrics')]
    public function testGrpcMetricsClientCertificateIsPresentedAndVerified(): void {
        /*
         * Per-signal client certificate variables for metrics: the mTLS
         * server trusts only the dedicated client certificate fixture.
         */
        [, $mtlsBaseUrl] = $this->createGrpcCaptureServer('0', requireClientCertificate: true);

        $this->runOTel(
            static function (): void {
                Globals::meterProvider()
                    ->getMeter('grpc-test')
                    ->createCounter('grpc-mtls-metric', 'requests')
                    ->add(1);
            },
            'OTEL_EXPORTER_OTLP_METRICS_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=' . $mtlsBaseUrl,
            'OTEL_EXPORTER_OTLP_METRICS_CERTIFICATE=' . self::CERT,
            'OTEL_EXPORTER_OTLP_METRICS_CLIENT_CERTIFICATE=' . self::CLIENT_CERT,
            'OTEL_EXPORTER_OTLP_METRICS_CLIENT_KEY=' . self::CLIENT_KEY,
        );

        self::assertNotEmpty($this->metrics);
        self::assertNotEmpty(
            $this->path(
                $this->metrics[0],
                '$.resourceMetrics[*].scopeMetrics[*].metrics[?(@.name == "grpc-mtls-metric")]',
            ),
        );
    }

    #[Group('env'), Group('logs')]
    public function testGrpcLogsClientCertificateIsPresentedAndVerified(): void {
        /*
         * Per-signal client certificate variables for logs: the mTLS
         * server trusts only the dedicated client certificate fixture.
         */
        [, $mtlsBaseUrl] = $this->createGrpcCaptureServer('0', requireClientCertificate: true);

        $this->runOTel(
            static function (): void {
                Globals::loggerProvider()
                    ->getLogger('grpc-test')
                    ->emit(new LogRecord('grpc-mtls-log'));
            },
            'OTEL_EXPORTER_OTLP_LOGS_PROTOCOL=grpc',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT=' . $mtlsBaseUrl,
            'OTEL_EXPORTER_OTLP_LOGS_CERTIFICATE=' . self::CERT,
            'OTEL_EXPORTER_OTLP_LOGS_CLIENT_CERTIFICATE=' . self::CLIENT_CERT,
            'OTEL_EXPORTER_OTLP_LOGS_CLIENT_KEY=' . self::CLIENT_KEY,
        );

        self::assertNotEmpty($this->logs);
        self::assertContains(
            'grpc-mtls-log',
            $this->path(
                $this->logs[0],
                '$.resourceLogs[*].scopeLogs[*].logRecords[*].body.stringValue',
            ),
        );
    }
}
