<?php declare(strict_types=1);
namespace Nevay\OTelTest;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('spec')]
#[Group('config-file'), Group('traces')]
final class ConfigResourceTest extends TestCase {
    use OTelEndpointTrait;

    /*
     * =========================================================================
     * Resource attributes
     * =========================================================================
     */

    public function testResourceAttributes(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: service.name
                  value: config-test
                - name: service.version
                  value: "1.2.3"
                - name: deployment.environment.name
                  value: test
                - name: custom.attribute
                  value: value
                  type: string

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
                    ->spanBuilder('resource-attributes')
                    ->startSpan();

                $span->end();
            },
        );

        $payload = $this->traces[0];

        self::assertSame(
            'config-test',
            $this->resourceAttribute($payload, 'service.name'),
        );

        self::assertSame(
            '1.2.3',
            $this->resourceAttribute($payload, 'service.version'),
        );

        self::assertSame(
            'test',
            $this->resourceAttribute(
                $payload,
                'deployment.environment.name',
            ),
        );

        self::assertSame(
            'value',
            $this->resourceAttribute(
                $payload,
                'custom.attribute',
            ),
        );
    }

    public function testResourceAttributesList(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes_list: "service.name=config-test,service.version=1.2.3"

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
                    ->spanBuilder('resource-attributes-list')
                    ->startSpan();

                $span->end();
            },
        );

        $payload = $this->traces[0];

        self::assertSame(
            'config-test',
            $this->resourceAttribute($payload, 'service.name'),
        );

        self::assertSame(
            '1.2.3',
            $this->resourceAttribute($payload, 'service.version'),
        );
    }

    public function testExplicitResourceAttributesOverrideAttributesList(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes_list: "service.name=from-list,service.version=1.0"
              attributes:
                - name: service.name
                  value: from-attributes
                - name: service.version
                  value: "2.0"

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
                    ->spanBuilder('resource-precedence')
                    ->startSpan();

                $span->end();
            },
        );

        $payload = $this->traces[0];

        self::assertSame(
            'from-attributes',
            $this->resourceAttribute($payload, 'service.name'),
        );

        self::assertSame(
            '2.0',
            $this->resourceAttribute($payload, 'service.version'),
        );
    }

    public function testResourceAttributesSupportNonStringValues(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: service.name
                  value: non-string-test
                - name: limits.concurrency
                  value: 42
                  type: int
                - name: feature.enabled
                  value: true
                  type: bool
                - name: ratio.keepalive
                  value: 0.5
                  type: double

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('non-string-test')
                    ->spanBuilder('non-string-values')
                    ->startSpan();

                $span->end();
            },
        );

        $payload = $this->traces[0];

        /*
         * OTLP JSON encodes int64 values as strings.
         */
        self::assertSame(
            '42',
            $this->resourceAttribute($payload, 'limits.concurrency'),
        );

        self::assertTrue(
            $this->resourceAttribute($payload, 'feature.enabled'),
        );

        self::assertSame(
            0.5,
            $this->resourceAttribute($payload, 'ratio.keepalive'),
        );
    }

    public function testResourceAttributesSupportArrayValues(): void
    {
        /*
         * Attribute values may be homogeneous arrays; the declared .type
         * determines the exported array type. The spec default for an
         * omitted .type is string (a non-string value then fails
         * initialization), but the SDK currently ignores .type and keeps
         * the value's native YAML type, so only explicit types are pinned.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: string.list
                  value: [alpha, beta]
                  type: string_array
                - name: bool.list
                  value: [true, false]
                  type: bool_array
                - name: int.list
                  value: [1, 2]
                  type: int_array
                - name: double.list
                  value: [1.5, 2.5]
                  type: double_array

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
                    ->spanBuilder('resource-array-attributes')
                    ->startSpan()
                    ->end();
            },
        );

        $payload = $this->traces[0];
        $base = '$.resourceSpans[*].resource.attributes[?(@.key == "%s")].value.arrayValue.values[*]';

        self::assertSame(
            ['alpha', 'beta'],
            $this->path($payload, sprintf($base, 'string.list') . '.stringValue'),
        );

        self::assertSame(
            [true, false],
            $this->path($payload, sprintf($base, 'bool.list') . '.boolValue'),
        );

        /*
         * OTLP JSON encodes int64 values as strings.
         */
        self::assertSame(
            ['1', '2'],
            $this->path($payload, sprintf($base, 'int.list') . '.intValue'),
        );

        self::assertSame(
            [1.5, 2.5],
            $this->path($payload, sprintf($base, 'double.list') . '.doubleValue'),
        );
    }

    public function testResourceSchemaUrlMatchingDetectedResourcesIsExported(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              schema_url: https://opentelemetry.io/schemas/1.43.0
              attributes:
                - name: service.name
                  value: schema-url-test

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('schema-url-test')
                    ->spanBuilder('schema-url-match')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The configured schema URL matches the one used by the detected
         * resources, so the merged resource keeps it in the export.
         */
        self::assertSame(
            ['https://opentelemetry.io/schemas/1.43.0'],
            $this->path($this->traces[0], '$.resourceSpans[*].schemaUrl'),
        );
    }

    public function testResourceSchemaUrlConflictingWithDetectedResourcesIsDropped(): void
    {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              schema_url: https://example.com/schemas/custom-1.0
              attributes:
                - name: service.name
                  value: schema-url-test

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                $span = Globals::tracerProvider()
                    ->getTracer('schema-url-test')
                    ->spanBuilder('schema-url-conflict')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The configured schema URL conflicts with the one used by the
         * detected resources; merging resources with different schema
         * URLs drops the schema URL from the export.
         */
        self::assertSame(
            [],
            $this->path($this->traces[0], '$.resourceSpans[*].schemaUrl'),
        );
    }

    #[Group('resource')]
    public function testServiceNameFallsBackToSpecDefaultWhenUnset(): void {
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
                    ->getTracer('test')
                    ->spanBuilder('default-service-name')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * Without an explicit service name, the config-file based resource
         * falls back to the spec default.
         */
        self::assertSame(
            'unknown_service:php',
            $this->resourceAttribute($this->traces[0], 'service.name'),
        );
    }

    #[Group('resource')]
    public function testResourceDetectorExcludesSelectedAttributes(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                attributes:
                  excluded:
                    - process.pid
                detectors:
                  - process:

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
                    ->spanBuilder('detector-exclude')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertNotContains('process.pid', $keys);
        self::assertContains('process.runtime.name', $keys);
    }

    #[Group('resource')]
    public function testResourceDetectorIncludesOnlySelectedAttributes(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                attributes:
                  included:
                    - process.runtime.*
                detectors:
                  - process:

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
                    ->spanBuilder('detector-include')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertNotContains('process.pid', $keys);
        self::assertContains('process.runtime.name', $keys);
    }

    #[Group('resource')]
    public function testResourceDetectorExclusionTakesPrecedenceOverInclusion(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                attributes:
                  included:
                    - process.*
                  excluded:
                    - process.pid
                detectors:
                  - process:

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
                    ->spanBuilder('detector-filter-precedence')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * Per the data model, excluded patterns apply after included ones,
         * i.e. exclusion has higher priority than inclusion.
         */
        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertContains('process.runtime.name', $keys);
        self::assertNotContains('process.pid', $keys);
    }

    #[Group('resource')]
    public function testContainerDetectorReportsContainerId(): void {
        /*
         * The suite runs inside a Docker container, so the container
         * detector finds the 64-character container id in /proc/self/
         * mountinfo.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - container:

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
                    ->spanBuilder('detector-container')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $containerId = $this->resourceAttribute($this->traces[0], 'container.id');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $containerId);
    }

    #[Group('resource')]
    public function testProcessDetectorReportsProcessAttributes(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - process:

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
                    ->spanBuilder('detector-process')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The suite runs under the CLI SAPI; the detector reports the PHP
         * runtime as well as the process identity.
         */
        self::assertSame(
            'cli',
            $this->resourceAttribute($this->traces[0], 'process.runtime.name'),
        );

        self::assertSame(
            PHP_VERSION,
            $this->resourceAttribute($this->traces[0], 'process.runtime.version'),
        );

        self::assertMatchesRegularExpression(
            '/^\d+$/',
            (string) $this->resourceAttribute($this->traces[0], 'process.pid'),
        );
    }

    #[Group('resource')]
    public function testHostDetectorPopulatesHostAndOsAttributes(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - host:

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
                    ->spanBuilder('detector-host')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * The host detector populates host.* and os.* attributes; detectors
         * that are not listed do not run.
         */
        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertContains('host.id', $keys);
        self::assertContains('os.type', $keys);
        self::assertNotContains('process.pid', $keys);
    }

    #[Group('resource')]
    public function testServiceDetectorReadsServiceNameFromEnvironmentVariable(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - service:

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
                    ->spanBuilder('detector-service')
                    ->startSpan();

                $span->end();
            },
            'OTEL_SERVICE_NAME=config-detected-service',
        );

        self::assertNotEmpty($this->traces);

        /*
         * The service detector populates service.name from the environment
         * variable and a unique service.instance.id.
         */
        $payload = $this->traces[0];

        self::assertSame('config-detected-service', $this->resourceAttribute($payload, 'service.name'));
        self::assertNotEmpty($this->resourceAttribute($payload, 'service.instance.id'));
    }

    #[Group('resource')]
    public function testResourceDetectionIsDisabledWithoutDetectionNode(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: custom.attribute
                  value: value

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
                    ->spanBuilder('detector-disabled')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * Per the data model, omitting the detection node disables resource
         * detection: only explicitly configured attributes (plus the SDK's
         * own defaults) are present.
         */
        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertContains('custom.attribute', $keys);
        self::assertNotContains('host.id', $keys);
        self::assertNotContains('process.pid', $keys);
    }

    #[Group('resource')]
    public function testMultipleResourceDetectorsAreCombined(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - host:
                  - process:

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
                    ->spanBuilder('detector-multi')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        /*
         * All listed detectors run and their attributes are merged into the
         * resource.
         */
        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertContains('host.id', $keys);
        self::assertContains('process.pid', $keys);
    }

    #[Group('resource'), Group('entities')]
    public function testEnvDetectorParsesEntitiesFromEnvironmentVariable(): void {
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - env:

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
                    ->spanBuilder('detector-env-entities')
                    ->startSpan();

                $span->end();
            },
            'OTEL_ENTITIES=myapp{custom.id=abc}[custom.desc=v1]@https://opentelemetry.io/schemas/1.21.0',
        );

        self::assertNotEmpty($this->traces);

        $payload = $this->traces[0];

        /*
         * The entity's identifying and descriptive attributes are merged
         * into the resource attributes, and the entity is exported as a
         * reference carrying its own schema URL.
         */
        self::assertSame('abc', $this->resourceAttribute($payload, 'custom.id'));
        self::assertSame('v1', $this->resourceAttribute($payload, 'custom.desc'));

        $refs = array_values(array_filter(
            $this->resourceEntityRefs($payload),
            static fn(array $ref): bool => ($ref['type'] ?? null) === 'myapp',
        ));

        self::assertCount(1, $refs);
        self::assertSame(['custom.id'], $refs[0]['idKeys']);
        self::assertSame(['custom.desc'], $refs[0]['descriptionKeys']);
        self::assertSame('https://opentelemetry.io/schemas/1.21.0', $refs[0]['schemaUrl']);
    }

    #[Group('resource')]
    public function testResourceAttributesWithDuplicateKeyAreExportedOnce(): void {
        /*
         * "Implementation MUST by default enforce that the exported attribute
         * collections contain only unique keys." (common/README.md)
         *
         * The configuration repeats a key; the export must carry the attribute
         * exactly once, not twice.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: custom.attribute
                  value: first
                - name: custom.attribute
                  value: second

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('resource-duplicate-key')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertCount(1, array_filter($keys, static fn(string $key): bool => $key === 'custom.attribute'));

        $values = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[?(@.key == "custom.attribute")].value.stringValue',
        );

        self::assertCount(1, $values);
    }

    #[Group('resource')]
    public function testResourceAttributesAreExemptFromAttributeValueLengthLimit(): void {
        /*
         * "Resource attributes SHOULD be exempt from the limits described
         * above" (common/README.md), i.e. the tracer provider's
         * attribute_value_length_limit does not apply to them. The span
         * attribute in the same run is the control that the limit is in
         * effect.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            tracer_provider:
              limits:
                attribute_value_length_limit: 5

              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}

            resource:
              attributes:
                - name: service.name
                  value: resource-attribute-value-length-limit-exemption-check-0123456789
                - name: custom.long_attribute
                  value: resource-attribute-value-length-limit-exemption-check-0123456789
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('resource-length-limit')
                    ->setAttribute('span.attribute', 'span-attribute-value-length-limit-control-0123456789')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $long = 'resource-attribute-value-length-limit-exemption-check-0123456789';

        self::assertSame(
            $long,
            $this->resourceAttribute($this->traces[0], 'service.name'),
        );

        self::assertSame(
            $long,
            $this->resourceAttribute($this->traces[0], 'custom.long_attribute'),
        );

        /*
         * Control: the same limit truncates the string value of a span
         * attribute to its first 5 characters.
         */
        self::assertSame(
            'span-',
            $this->spanAttribute('resource-length-limit', 'span.attribute'),
        );
    }

    #[Group('resource')]
    public function testConfiguredResourceAttributesOverrideDetectorAttributes(): void {
        /*
         * "The resulting resource MUST have all attributes that are on any of
         * the two input resources. If a key exists on both the old and
         * updating resource, the value of the updating resource MUST be picked
         * (even if the updated value is empty)." (resource/sdk.md)
         *
         * The host detector contributes host.name, the attributes_list
         * contributes an empty value for the same key, and the explicit
         * resource attribute contributes the highest-priority value; the
         * configured attribute is the effective value.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: host.name
                  value: resource
                  type: string
              attributes_list: "host.name="
              detection/development:
                detectors:
                  - host:

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('resource-attribute-precedence')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertNotEmpty($this->traces);

        self::assertSame(
            'resource',
            $this->resourceAttribute($this->traces[0], 'host.name'),
        );
    }

    #[Group('resource')]
    public function testResourceAttributeMergePicksUpdatingValueEvenWhenEmpty(): void {
        /*
         * "If a key exists on both the old and updating resource, the value of
         * the updating resource MUST be picked (even if the updated value is
         * empty)." (resource/sdk.md)
         *
         * The host detector and the attributes_list both contribute a
         * non-empty host.name; the explicit resource attribute — the updating
         * resource — contributes the empty string, and that empty value is the
         * one exported. The second run is the same document with the empty
         * value moved to the attributes_list: the non-empty configured
         * attribute then wins.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: host.name
                  value: ""
                  type: string
              attributes_list: "host.name=host-a"
              detection/development:
                detectors:
                  - host:

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('resource-empty-override')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $values = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[?(@.key == "host.name")].value.stringValue',
        );

        self::assertSame([''], $values);

        $this->traces = [];

        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              attributes:
                - name: host.name
                  value: resource
                  type: string
              attributes_list: "host.name="
              detection/development:
                detectors:
                  - host:

            tracer_provider:
              processors:
                - batch:
                    exporter:
                      otlp_http:
                        endpoint: ${env:OTEL_EXPORTER_OTLP_TRACES_ENDPOINT}
            YAML,
            static function (): void {
                Globals::tracerProvider()
                    ->getTracer('test')
                    ->spanBuilder('resource-non-empty-override')
                    ->startSpan()
                    ->end();
            },
        );

        self::assertNotEmpty($this->traces);

        self::assertSame(
            'resource',
            $this->resourceAttribute($this->traces[0], 'host.name'),
        );
    }

    #[Group('resource')]
    public function testUnrecognizedResourceDetectorIsIgnoredWithWarning(): void {
        /*
         * Detector names are language-specific, so a portable configuration
         * may reference names the SDK does not know. Such an unrecognized
         * name must be skipped with a warning identifying it, not fail SDK
         * construction.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - custom_detector:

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
                    ->spanBuilder('detector-unrecognized')
                    ->startSpan();

                $span->end();
            },
        );

        /*
         * The SDK must still initialize and export: the resource carries the
         * default service.name, proving detection did not abort construction.
         */
        self::assertNotEmpty($this->traces);

        self::assertNotEmpty(
            $this->resourceAttribute($this->traces[0], 'service.name'),
        );

        /*
         * A warning must identify the unrecognized detector name. The
         * level marker differs between SDKs ('otel.WARNING' vs
         * '[warning]'), so only the shared "warn" substring is asserted.
         */
        self::assertStringContainsString(
            'warn',
            strtolower($this->lastStderr),
        );

        self::assertStringContainsString(
            'custom_detector',
            $this->lastStderr,
        );
    }

    #[Group('resource')]
    public function testUnrecognizedResourceDetectorDoesNotPreventOtherDetectors(): void {
        /*
         * Skipping the unrecognized detector must not skip the rest of the
         * list: recognized detectors continue to run and contribute their
         * attributes.
         */
        $this->runOTelConfig(
            <<<'YAML'
            file_format: "1.2"

            resource:
              detection/development:
                detectors:
                  - custom_detector:
                  - host:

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
                    ->spanBuilder('detector-unrecognized-others-run')
                    ->startSpan();

                $span->end();
            },
        );

        self::assertNotEmpty($this->traces);

        $keys = $this->path(
            $this->traces[0],
            '$.resourceSpans[*].resource.attributes[*].key',
        );

        self::assertContains('host.id', $keys);

        /*
         * A warning must identify the unrecognized detector name; see the
         * sibling test for the level-marker caveat.
         */
        self::assertStringContainsString(
            'warn',
            strtolower($this->lastStderr),
        );

        self::assertStringContainsString(
            'custom_detector',
            $this->lastStderr,
        );
    }
}
