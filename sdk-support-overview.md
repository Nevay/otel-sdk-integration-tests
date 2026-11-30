# SDK support overview

Feature-by-feature pass/fail status of the suite's shared `spec` group — every
test that verifies specification-defined behavior — against the two SDKs under
`sdks/`. Generated from full suite runs (JUnit logs); regenerate with
`make test-all`, which writes `.junit-<sdk>.xml` for both SDKs.

- **tbachert run:** 493 tests executed, **493 passing / 0 failing** (`spec` +
  `tbachert` groups): the whole shared `spec` group passes, as do the 4
  vendor-specific tests.
- **official run:** 495 tests executed, **391 passing / 104 failing**
  (`spec` + `official` groups). All 104 failures are shared spec tests: 26 in
  environment-variable mode, 78 in configuration-file mode. As the JUnit log
  splits them: **12 errors, 92 assertion failures**. All 12 errors are the
  Prometheus exporter tests (11 configuration-file, 1 environment-variable),
  which fail before the SDK is built; every other failure is an assertion about
  exported data or emitted output.

The matrix covers the 489 shared `spec` tests (178 environment-variable mode,
311 configuration-file mode per SDK); vendor-specific tests
(`TbachertSpecificTest`, `OfficialSpecificTest`) are documented in the README
and are not part of this overview. A test that verifies specification-defined
behavior is kept and reported when an SDK fails it, rather than relaxed or
reclassified. Sections follow the specification's structure (context propagation,
then the signals in spec order: traces, metrics, logs); rows within a section are
organized by tested behavior.
Since the configuration file must support at least every option available via
environment variables, each env-based row has a config-file counterpart; rows
missing one side cover either data-model nodes without an environment
equivalent (config-only) or environment-value parsing semantics that have no
config-file equivalent (env-only).

Legend: ✅ all passing · 🟨 only `async`-group tests failing (passing once the
`async` tests are excluded) · ⚠️ partially passing · ❌ fully failing · – no tests
for that mode. Each spec test is counted in exactly one cell; the "Upstream
tracking" table at the bottom accounts for all 104 official failures by root
cause.

Accounting is machine-checkable: `matrix-map.json` assigns every spec test to
exactly one row, and `python3 check-matrix.py` verifies that assignment against
the JUnit logs (row membership, per-cell pass/fail counts, column totals).
The collapsed list under each table repeats the same tests individually with
per-SDK markers.
Footnotes are collected below the tables.

## Context propagation

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| Propagators: tracecontext, baggage, b3 (injection & extraction) | ✅ 22/22 | ✅ 12/12 | ✅ 22/22 | ✅ 12/12 |
| Cross-signal correlation: logs & metrics carry the active span context | ✅ 4/4 | ✅ 1/1 | ✅ 4/4 | ❌ 0/1¹ |

<details>
<summary>Propagators: tracecontext, baggage, b3 (injection & extraction) — 34 tests (22 env · 12 config)</summary>

- `ConfigPropagatorTest::testConfigFileCanConfigureOnlyTraceContextPropagator` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFileCompositeListConfiguresPropagators` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFilePropagatorB3CompositeInjectsSingleHeader` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFilePropagatorB3MultiCompositeInjectsHeaders` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFilePropagatorFieldsListExactlyTheHeadersTheyInject` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFilePropagatorsAreUsedForInjection` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFilePropagatorsConfigureTraceContextAndBaggage` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFileTraceContextPropagatorIgnoresInvalidTraceParent` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFileTraceContextPropagatorMatchesTraceParentKeyCaseInsensitively` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFileTraceContextPropagatorParsesHigherTraceParentVersionBestEffort` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFileTraceContextPropagatorPropagatesTraceStateUnchanged` — tbachert ✅ · official ✅
- `ConfigPropagatorTest::testConfigFileWithoutPropagatorInjectsNothing` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testB3MultiPropagatorExtractsParentContext` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testB3MultiPropagatorInjectsHeaders` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testB3NotSampledRemoteParentIsDropped` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testB3PropagatorExtractsParentContext` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testB3PropagatorInjectsSingleHeader` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testBaggagePropagator` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testBaggagePropagatorDecodesPercentEncodedValuesOnExtract` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testDefaultPropagatorInjectsTraceParent` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testDefaultPropagatorsInjectBaggageWithoutConfiguration` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testEmptyPropagatorsEnvironmentVariableFallsBackToDefaults` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testMultiplePropagators` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testNonePropagator` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testPropagatorFieldsListExactlyTheHeadersItInjects` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testPropagatorsEnvironmentVariableAreUsedForInjection` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testPropagatorsEnvironmentVariableCanConfigureOnlyTraceContextPropagator` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testPropagatorsEnvironmentVariableConfiguresTraceContextAndBaggage` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testPropagatorsEnvironmentVariableIsCaseInsensitive` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testTraceContextPropagator` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testTraceContextPropagatorIgnoresInvalidTraceParent` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testTraceContextPropagatorMatchesTraceParentKeyCaseInsensitively` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testTraceContextPropagatorParsesHigherTraceParentVersionBestEffort` — tbachert ✅ · official ✅
- `EnvPropagatorTest::testTraceContextPropagatorPropagatesTraceStateUnchanged` — tbachert ✅ · official ✅

</details>

<details>
<summary>Cross-signal correlation: logs & metrics carry the active span context — 5 tests (4 env · 1 config)</summary>

- `ConfigLogRecordTest::testLogRecordWithEventNameIsBridgedToSpanEvent` — tbachert ✅ · official ❌
- `EnvCorrelationTest::testAllSignalsCorrelateWithinOneTrace` — tbachert ✅ · official ✅
- `EnvCorrelationTest::testLogRecordEmittedInSpanCarriesTraceContext` — tbachert ✅ · official ✅
- `EnvCorrelationTest::testLogRecordInNestedSpanReferencesInnerSpan` — tbachert ✅ · official ✅
- `EnvCorrelationTest::testMetricsExemplarCarriesActiveSpanContext` — tbachert ✅ · official ✅

</details>

## Traces

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| End-to-end span export & cross-service context propagation (incl. mixed env/config-file services) | ✅ 1/1 | ✅ 2/2 | ✅ 1/1 | ✅ 2/2 |
| Sampling: always_on/off, trace-id ratio, parent-based (simple samplers) | ✅ 11/11 | ✅ 15/15 | ⚠️ 10/11² | ✅ 15/15 |
| Composite samplers in configuration mode: `rule_based` routing, `probability` and `parent_threshold` trace-state behaviour | – | ✅ 32/32 | – | ⚠️ 31/32³ ⁴ |
| `always_record` sampler (node that exists only in data model 1.2) | – | ✅ 2/2 | – | ❌ 0/2⁵ |
| `jaeger_remote` sampler (remote dial, strategies, initial sampler) | ✅ 5/5 | ✅ 3/3 | ❌ 0/5⁶ | ❌ 0/3⁶ |
| Span & attribute limits (count, value length, depth) | ✅ 15/15 | ✅ 8/8 | ⚠️ 14/15² | ⚠️ 5/8⁷ |
| Batch & simple span processors | ✅ 5/5 | ✅ 8/8 | ⚠️ 4/5⁸ | ✅ 8/8 |
| Span details: status, events, kinds, links, attribute value types, instrumentation scope, trace state | ✅ 5/5 | ✅ 3/3 | ✅ 5/5 | ✅ 3/3 |

<details>
<summary>End-to-end span export & cross-service context propagation (incl. mixed env/config-file services) — 3 tests (1 env · 2 config)</summary>

- `ConfigBasicTest::testConfigFileConfiguresTracerProvider` — tbachert ✅ · official ✅
- `EnvEndToEndTest::testTraceContextPropagatesAcrossServices` — tbachert ✅ · official ✅
- `EnvEndToEndTest::testTraceContextPropagatesBetweenEnvAndConfigFileModes` — tbachert ✅ · official ✅

</details>

<details>
<summary>Sampling: always_on/off, trace-id ratio, parent-based (simple samplers) — 26 tests (11 env · 15 config)</summary>

- `ConfigSamplingTest::testAlwaysOffSampler` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testAlwaysOnSampler` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testConfigModeDefaultSamplerIsParentBasedAlwaysOn` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testParentBasedSampler` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testParentBasedSamplerDefaultsToAlwaysOnForSampledParents` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testParentBasedSamplerHonorsPerParentOriginSamplers` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testParentBasedSamplerRootAlwaysOff` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testParentBasedSamplerRootRatioZeroStillSamplesRemoteChild` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testParentBasedSamplerWithoutRootDefaultsToAlwaysOn` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testTraceIdRatioBasedSampler` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testTraceIdRatioBasedSamplerIgnoresParentSampledFlag` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testTraceIdRatioBasedSamplerMonotonicAcrossRatios` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testTraceIdRatioBasedSamplerSamplesOnlyAFractionOfSpans` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testTraceIdRatioBasedSamplerWarnsWhenUsedAsChildSampler` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testTraceIdRatioBasedSamplerZero` — tbachert ✅ · official ✅
- `EnvSamplingTest::testAlwaysOffSampler` — tbachert ✅ · official ✅
- `EnvSamplingTest::testAlwaysOnSampler` — tbachert ✅ · official ✅
- `EnvSamplingTest::testEmptySamplerEnvironmentVariableFallsBackToDefault` — tbachert ✅ · official ✅
- `EnvSamplingTest::testInvalidSamplerArgumentFallsBackToDefaultSampling` — tbachert ✅ · official ❌
- `EnvSamplingTest::testParentBasedAlwaysOffSampler` — tbachert ✅ · official ✅
- `EnvSamplingTest::testParentBasedAlwaysOnSampler` — tbachert ✅ · official ✅
- `EnvSamplingTest::testParentBasedTraceIdRatioSampler` — tbachert ✅ · official ✅
- `EnvSamplingTest::testParentBasedTraceIdRatioZeroDropsRootButKeepsSampledRemoteChild` — tbachert ✅ · official ✅
- `EnvSamplingTest::testSamplerEnvironmentVariableIsCaseInsensitive` — tbachert ✅ · official ✅
- `EnvSamplingTest::testTraceIdRatioSamplerOne` — tbachert ✅ · official ✅
- `EnvSamplingTest::testTraceIdRatioSamplerZero` — tbachert ✅ · official ✅

</details>

<details>
<summary>Composite samplers in configuration mode: `rule_based` routing, `probability` and `parent_threshold` trace-state behaviour — 32 tests (0 env · 32 config)</summary>

- `ConfigProbabilitySamplerTest::testComposableProbabilitySampler` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testComposableProbabilitySamplerConsistentAcrossThresholds` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testComposableProbabilitySamplerDefaultsToRatioOne` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testComposableProbabilitySamplerUsesPropagatedExplicitRandomness` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testComposableProbabilitySamplerWritesThresholdTraceState` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testCompositeAlwaysOnWritesZeroThreshold` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testParentThresholdSamplerFollowsSampledRemoteParent` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testParentThresholdSamplerInheritsRemoteParentThreshold` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testParentThresholdSamplerRequiresRoot` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testParentThresholdSamplerSampledParentWithoutThresholdOmitsThreshold` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testProbabilitySamplerDecidesFromExplicitRandomnessAndKeepsItOnDrop` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testProbabilitySamplerIgnoresInvalidExplicitRandomness` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testProbabilitySamplerPreservesPropagatedExplicitRandomness` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testProbabilitySamplerThresholdMatchesSamplingDecisions` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testProbabilitySamplerTraceStatePropagatesToChildSpans` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testProbabilitySamplerWritesThresholdTraceState` — tbachert ✅ · official ✅
- `ConfigProbabilitySamplerTest::testRuleBasedSamplerDoesNotConditionThresholdOnRandomness` — tbachert ✅ · official ✅
- `ConfigProbabilityThresholdPrecisionTest::testProbabilitySamplerThresholdAtMaximumThresholdGridBoundary` — tbachert ✅ · official ✅
- `ConfigProbabilityThresholdPrecisionTest::testProbabilitySamplerThresholdAtMinimumValidProbability` — tbachert ✅ · official ✅
- `ConfigProbabilityThresholdPrecisionTest::testProbabilitySamplerThresholdOmitsTrailingZeros` — tbachert ✅ · official ✅
- `ConfigProbabilityThresholdPrecisionTest::testProbabilitySamplerThresholdPrecisionAppliesToSignificantDigits` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testCompositeAlwaysOffDropsAllSpans` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testCompositeAlwaysOnSamplesAllSpans` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testProbabilitySamplerWarnsWhenTraceRandomFlagIsNotSet` — tbachert ✅ · official ❌
- `ConfigSamplingTest::testRuleBasedSamplerExcludedAttributePatterns` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerMatchesAttributePatterns` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerMatchesLocalParentOrigin` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerMatchesParentOrigin` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerRejectsExplicitEmptyRules` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerRoutesByRemainingSpanKinds` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerRoutesBySpanKindAndAttributes` — tbachert ✅ · official ✅
- `ConfigSamplingTest::testRuleBasedSamplerWithoutRulesDropsAllSpans` — tbachert ✅ · official ✅

</details>

<details>
<summary>`always_record` sampler (node that exists only in data model 1.2) — 2 tests (0 env · 2 config)</summary>

- `ConfigSamplingTest::testAlwaysRecordSamplerRecordsWithoutReporting` — tbachert ✅ · official ❌
- `ConfigSamplingTest::testAlwaysRecordSamplerRequiresRoot` — tbachert ✅ · official ❌

</details>

<details>
<summary>`jaeger_remote` sampler (remote dial, strategies, initial sampler) — 8 tests (5 env · 3 config)</summary>

- `ConfigSamplingTest::testJaegerRemoteInitialSamplerAppliesWhileBackendUnreachable` — tbachert ✅ · official ❌
- `ConfigSamplingTest::testJaegerRemoteSamplerDialsPlaintextEndpoint` — tbachert ✅ · official ❌
- `ConfigSamplingTest::testJaegerRemoteSamplerInitializesWithoutExplicitInterval` — tbachert ✅ · official ❌
- `EnvSamplingTest::testJaegerRemoteInitialSamplerAppliesWhileBackendUnreachable` — tbachert ✅ · official ❌
- `EnvSamplingTest::testJaegerRemotePerOperationStrategyMatchesSpanNames` — tbachert ✅ · official ❌
- `EnvSamplingTest::testJaegerRemoteProbabilityStrategyIsApplied` — tbachert ✅ · official ❌
- `EnvSamplingTest::testJaegerRemoteRateLimitingStrategyLimitsSpans` — tbachert ✅ · official ❌
- `EnvSamplingTest::testJaegerRemoteSamplerDialsPlaintextEndpoint` — tbachert ✅ · official ❌

</details>

<details>
<summary>Span & attribute limits (count, value length, depth) — 23 tests (15 env · 8 config)</summary>

- `ConfigLimitsTest::testAttributeValueDepthLimitTruncatesNestedValues` — tbachert ✅ · official ❌
- `ConfigLimitsTest::testDefaultAttributeCountLimitIs128` — tbachert ✅ · official ✅
- `ConfigLimitsTest::testDefaultAttributeValueDepthLimitIs64` — tbachert ✅ · official ❌
- `ConfigLimitsTest::testDroppedCountsAreReportedToExporters` — tbachert ✅ · official ✅
- `ConfigLimitsTest::testGeneralAttributeLimits` — tbachert ✅ · official ✅
- `ConfigLimitsTest::testSpanLimitDiscardDiagnosticIsPrintedAtMostOncePerSpan` — tbachert ✅ · official ✅
- `ConfigLimitsTest::testSpanLimits` — tbachert ✅ · official ✅
- `ConfigLimitsTest::testTracerProviderAttributeValueDepthLimitTruncatesNestedValues` — tbachert ✅ · official ❌
- `EnvSpanLimitsTest::testAttributeCountLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testAttributeValueLengthLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testDefaultEventAttributeCountLimitIs128` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testDefaultEventCountLimitIs128` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testDefaultLinkAttributeCountLimitIs128` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testDefaultLinkCountLimitIs128` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testEventAttributeCountLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testLinkAttributeCountLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testSpanAttributeCountLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testSpanAttributeValueLengthLimitOverridesGlobalLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testSpanEventCountLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testSpanLinkCountLimit` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testUnparseableAttributeCountLimitFallsBackToDefault` — tbachert ✅ · official ❌
- `EnvSpanLimitsTest::testZeroEventCountLimitDropsAllEvents` — tbachert ✅ · official ✅
- `EnvSpanLimitsTest::testZeroLinkCountLimitDropsAllLinks` — tbachert ✅ · official ✅

</details>

<details>
<summary>Batch & simple span processors — 13 tests (5 env · 8 config)</summary>

- `ConfigBasicTest::testDefaultMaxExportBatchSizeTriggersExport` — tbachert ✅ · official ✅
- `ConfigBasicTest::testForceFlushExportsQueuedSpansBeforeShutdown` — tbachert ✅ · official ✅
- `ConfigBasicTest::testShutdownExportsQueuedSpans` — tbachert ✅ · official ✅
- `ConfigBatchSpanProcessorTest::testBatchSpanProcessorExportTimeoutIsAccepted` — tbachert ✅ · official ✅
- `ConfigBatchSpanProcessorTest::testBatchSpanProcessorMaxExportBatchSize` — tbachert ✅ · official ✅
- `ConfigBatchSpanProcessorTest::testBatchSpanProcessorScheduleDelay` — tbachert ✅ · official ✅
- `ConfigBatchSpanProcessorTest::testMultipleProcessorsExportEachSpanToAllConfiguredExporters` — tbachert ✅ · official ✅
- `ConfigBatchSpanProcessorTest::testSimpleSpanProcessorExportsOnSpanEnd` — tbachert ✅ · official ✅
- `EnvBatchSpanProcessorTest::testBspDropsSpansWhenQueueIsFull` — tbachert ✅ · official ❌
- `EnvBatchSpanProcessorTest::testBspExportTimeout` — tbachert ✅ · official ✅
- `EnvBatchSpanProcessorTest::testBspMaxExportBatchSize` — tbachert ✅ · official ✅
- `EnvBatchSpanProcessorTest::testBspMaxQueueSize` — tbachert ✅ · official ✅
- `EnvBatchSpanProcessorTest::testBspScheduleDelayDoesNotLoseSpansAfterFlush` — tbachert ✅ · official ✅

</details>

<details>
<summary>Span details: status, events, kinds, links, attribute value types, instrumentation scope, trace state — 8 tests (5 env · 3 config)</summary>

- `ConfigBasicTest::testChildSpanInheritsParentTraceState` — tbachert ✅ · official ✅
- `ConfigBasicTest::testInstrumentationScopeIdentityIsExported` — tbachert ✅ · official ✅
- `ConfigBasicTest::testSpansExportedWithStatusEventsKindsAndLinks` — tbachert ✅ · official ✅
- `EnvSpanDetailsTest::testSpanAttributesPreserveValueTypes` — tbachert ✅ · official ✅
- `EnvSpanDetailsTest::testSpanEventsAreExportedWithAttributes` — tbachert ✅ · official ✅
- `EnvSpanDetailsTest::testSpanKindsAreExported` — tbachert ✅ · official ✅
- `EnvSpanDetailsTest::testSpanLinksAreExportedWithAttributes` — tbachert ✅ · official ✅
- `EnvSpanDetailsTest::testSpanStatusIsExported` — tbachert ✅ · official ✅

</details>

## Metrics

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| Metric pipeline: instruments, series separation, gauge/counter semantics | – | ✅ 9/9 | – | 🟨 3/9⁹ ¹⁰ |
| Exemplar filter (always_on/off, trace_based, invalid fallback) | ✅ 4/4 | ✅ 4/4 | ⚠️ 3/4¹¹ | ⚠️ 1/4¹¹ |
| Temporality preference (cumulative/delta/lowmemory) | ✅ 2/2 | ✅ 6/6 | 🟨 1/2⁹ ¹⁰ | 🟨 2/6⁹ ¹⁰ |
| Default histogram aggregation (exponential buckets, spec boundaries) | ✅ 1/1 | ✅ 4/4 | ❌ 0/1¹² | ⚠️ 1/4¹² |
| Collection interval & periodic reader (batch size) | ✅ 2/2 | ✅ 4/4 | ❌ 0/2⁹ ¹⁰ ¹³ | ⚠️ 2/4¹⁴ |
| Views: instrument & meter selection (incl. wildcards) | – | ✅ 14/14 | – | ✅ 14/14 |
| Views: attribute key filtering (include/exclude, precedence) | – | ✅ 4/4 | – | ✅ 4/4 |
| Views: aggregation overrides (histogram buckets, drop, sum/last-value) | – | ✅ 8/8 | – | ⚠️ 6/8¹⁵ |
| Views: metric renaming & description | – | ✅ 4/4 | – | ✅ 4/4 |
| Views: matching behavior (no-match, multiple streams, ordering) | – | ✅ 5/5 | – | ✅ 5/5 |
| Composable views (same-name merging, unnamed join, application order) | – | ✅ 6/6 | – | ❌ 0/6¹⁶ |
| Cardinality limits (overflow series) | – | ✅ 10/10 | – | ⚠️ 1/10¹⁷ |

<details>
<summary>Metric pipeline: instruments, series separation, gauge/counter semantics — 9 tests (0 env · 9 config)</summary>

- `ConfigMetricPipelineTest::testCrossCollectionPersistenceDiffersBetweenSynchronousAndAsynchronousPoints` — tbachert ✅ · official ✅
- `ConfigMetricPipelineTest::testMetricsGaugeExportsLastValuePerCollection` — tbachert ✅ · official ❌
- `ConfigMetricPipelineTest::testMetricsPipelineExportsHistogramAggregationAcrossCollections` — tbachert ✅ · official ❌
- `ConfigMetricPipelineTest::testMetricsPipelineExportsMultipleInstrumentsAcrossMultipleCollectionCycles` — tbachert ✅ · official ❌
- `ConfigMetricPipelineTest::testMetricsPipelineKeepsMetricSeriesSeparateByAttributes` — tbachert ✅ · official ❌
- `ConfigMetricPipelineTest::testMultipleMetersProduceSeparateScopesInOneExport` — tbachert ✅ · official ✅
- `ConfigMetricPipelineTest::testObservableCounterExportsCumulativeObservedValue` — tbachert ✅ · official ❌
- `ConfigMetricPipelineTest::testObservableGaugeExportsObservedValue` — tbachert ✅ · official ❌
- `ConfigMetricPipelineTest::testUpDownCounterExportsNonMonotonicSum` — tbachert ✅ · official ✅

</details>

<details>
<summary>Exemplar filter (always_on/off, trace_based, invalid fallback) — 8 tests (4 env · 4 config)</summary>

- `ConfigMetricReaderTest::testMetricsExemplarFilterAlwaysOff` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testMetricsExemplarFilterAlwaysOn` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testMetricsExemplarFilterDefaultsToTraceBased` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testMetricsExemplarFilterTraceBasedCapturesOnlyUnderSampledSpans` — tbachert ✅ · official ❌
- `EnvMetricsTest::testInvalidExemplarFilterFallsBackToTraceBased` — tbachert ✅ · official ❌
- `EnvMetricsTest::testMetricsExemplarFilterAlwaysOff` — tbachert ✅ · official ✅
- `EnvMetricsTest::testMetricsExemplarFilterAlwaysOnCapturesWithoutSpan` — tbachert ✅ · official ✅
- `EnvMetricsTest::testMetricsExemplarFilterTraceBasedOnlyCapturesInSampledSpans` — tbachert ✅ · official ✅

</details>

<details>
<summary>Temporality preference (cumulative/delta/lowmemory) — 8 tests (2 env · 6 config)</summary>

- `ConfigMetricReaderTest::testAsyncCounterUnderDeltaTemporalityExportsChainedDeltas` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testMetricsCumulativeTemporalityPreservesStartTimestamp` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testMetricsExporterUsesCumulativeTemporality` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testMetricsExporterUsesDeltaTemporality` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testMetricsExporterUsesLowMemoryTemporality` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpFileMetricExporterDefaultsToCumulativeTemporality` — tbachert ✅ · official ❌
- `EnvMetricsTest::testMetricsTemporalityPreferenceEnvVarUsesDelta` — tbachert ✅ · official ❌
- `EnvMetricsTest::testMetricsTemporalityPreferenceEnvVarUsesLowMemory` — tbachert ✅ · official ✅

</details>

<details>
<summary>Default histogram aggregation (exponential buckets, spec boundaries) — 5 tests (1 env · 4 config)</summary>

- `ConfigMetricPipelineTest::testDefaultHistogramUsesSpecBoundaries` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testBase2ExponentialBucketHistogramDefaultsToSpecMaxScaleAndSize` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testExporterDefaultBase2ExponentialHistogramAggregation` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testOtlpFileMetricExporterDefaultsToExplicitBucketHistogramAggregation` — tbachert ✅ · official ✅
- `EnvMetricsTest::testDefaultHistogramAggregationEnvVarUsesExponentialBuckets` — tbachert ✅ · official ❌

</details>

<details>
<summary>Collection interval & periodic reader (batch size) — 6 tests (2 env · 4 config)</summary>

- `ConfigMetricReaderTest::testMeterProviderForceFlushExportsThroughRegisteredReaders` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testPeriodicMetricReader` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testPeriodicReaderMaxExportBatchSizeCountsDataPointsNotMetrics` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testPeriodicReaderMaxExportBatchSizeSplitsExports` — tbachert ✅ · official ❌
- `EnvMetricsTest::testMetricExportIntervalEnvVarControlsCollectionFrequency` — tbachert ✅ · official ❌
- `EnvMetricsTest::testMetricExportMaxBatchSizeLimitsDataPointsPerExport` — tbachert ✅ · official ❌

</details>

<details>
<summary>Views: instrument & meter selection (incl. wildcards) — 14 tests (0 env · 14 config)</summary>

- `ConfigViewsTest::testViewInstrumentNameSupportsWildcardPatterns` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectorMatchesAllSpecifiedInstrumentAndMeterCriteria` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectorRequiresAllSpecifiedCriteriaToMatch` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsByInstrumentTypeAndUnit` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsByMeterName` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsByMeterNameVersionAndSchemaUrl` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsByMeterSchemaUrl` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsByMeterVersion` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsGaugeByInstrumentType` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsObservableCounterByInstrumentType` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsObservableGaugeByInstrumentType` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsObservableUpDownCounterByInstrumentType` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewSelectsUpDownCounterByInstrumentType` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewWithEmptySelectorMatchesEveryInstrument` — tbachert ✅ · official ✅

</details>

<details>
<summary>Views: attribute key filtering (include/exclude, precedence) — 4 tests (0 env · 4 config)</summary>

- `ConfigViewsTest::testMetricsViewCanFilterAttributes` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewAttributeKeysSupportIncludeAndExcludePatterns` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewExcludedAttributesTakePrecedenceOverIncludedAttributes` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewFiltersAttributeKeys` — tbachert ✅ · official ✅

</details>

<details>
<summary>Views: aggregation overrides (histogram buckets, drop, sum/last-value) — 8 tests (0 env · 8 config)</summary>

- `ConfigMetricPipelineTest::testAdvisoryExplicitBucketBoundariesAreUsedUnlessAViewSpecifiesTheAggregation` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewAggregationPreservesInstrumentAttributes` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewCanDropAnInstrument` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewExplicitDefaultAggregationUsesInstrumentKind` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewIgnoresAggregationIncompatibleWithInstrumentKind` — tbachert ✅ · official ❌
- `ConfigViewsTest::testViewSupportsSumAndLastValueAggregations` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewUsesBase2ExponentialBucketHistogramAggregation` — tbachert ✅ · official ❌
- `ConfigViewsTest::testViewUsesExplicitBucketHistogramAggregation` — tbachert ✅ · official ✅

</details>

<details>
<summary>Views: metric renaming & description — 4 tests (0 env · 4 config)</summary>

- `ConfigViewsTest::testViewCanOverrideDescriptionWhilePreservingOriginalName` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewCanOverrideNameWhilePreservingOriginalDescription` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewPreservesOriginalNameAndDescriptionWhenOmitted` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewRenamesMetricAndChangesDescription` — tbachert ✅ · official ✅

</details>

<details>
<summary>Views: matching behavior (no-match, multiple streams, ordering) — 5 tests (0 env · 5 config)</summary>

- `ConfigViewsTest::testInstrumentWithoutMatchingViewRemainsUnchanged` — tbachert ✅ · official ✅
- `ConfigViewsTest::testMatchAllDropViewCanBeUsedAsDefaultWithSpecificView` — tbachert ✅ · official ✅
- `ConfigViewsTest::testMultipleMatchingViewsApplyTheirConfigurationsIndependently` — tbachert ✅ · official ✅
- `ConfigViewsTest::testMultipleMatchingViewsProduceMultipleStreams` — tbachert ✅ · official ✅
- `ConfigViewsTest::testViewIsAppliedBeforeMultipleMetricReadersExport` — tbachert ✅ · official ✅

</details>

<details>
<summary>Composable views (same-name merging, unnamed join, application order) — 6 tests (0 env · 6 config)</summary>

- `ConfigComposableViewsTest::testComposableUnnamedViewJoinsNamedStreamGroup` — tbachert ✅ · official ❌
- `ConfigComposableViewsTest::testComposableViewsApplyMatchingViewsInOrder` — tbachert ✅ · official ❌
- `ConfigComposableViewsTest::testComposableViewsMergeAttributeKeysUsingIntersection` — tbachert ✅ · official ❌
- `ConfigComposableViewsTest::testComposableViewsUseLastMatchingStreamConfiguration` — tbachert ✅ · official ❌
- `ConfigComposableViewsTest::testComposableViewsWithDifferentNamesProduceSeparateStreams` — tbachert ✅ · official ❌
- `ConfigComposableViewsTest::testComposableViewsWithSameNameProduceOneComposedStream` — tbachert ✅ · official ❌

</details>

<details>
<summary>Cardinality limits (overflow series) — 10 tests (0 env · 10 config)</summary>

- `ConfigMetricReaderTest::testReaderCardinalityLimitAppliesToGauge` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitAppliesToHistogram` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitAppliesToObservableCounter` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitAppliesToObservableGauge` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitAppliesToObservableUpDownCounter` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitAppliesToUpDownCounter` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitBucketsOverflowSeries` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testReaderCardinalityLimitsApplyPerInstrumentType` — tbachert ✅ · official ❌
- `ConfigViewsTest::testViewAggregationCardinalityLimitUsesOverflowSeries` — tbachert ✅ · official ❌
- `ConfigViewsTest::testViewAttributeFilteringOccursBeforeCardinalityLimit` — tbachert ✅ · official ✅

</details>

## Logs

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| Log record content: severity, non-string & nested body types, exception attributes, observed timestamp | ✅ 4/4 | ✅ 2/2 | ✅ 4/4 | ✅ 2/2 |
| Log record limits (attribute count & value length) | ✅ 3/3 | ✅ 2/2 | ✅ 3/3 | ❌ 0/2⁷ |
| Batch & simple log record processors | ✅ 6/6 | ✅ 4/4 | ⚠️ 5/6⁸ | ✅ 4/4 |
| Log severity threshold & trace-based filtering | – | ✅ 7/7 | – | ⚠️ 1/7¹⁸ |

<details>
<summary>Log record content: severity, non-string & nested body types, exception attributes, observed timestamp — 6 tests (4 env · 2 config)</summary>

- `ConfigLogRecordTest::testLogRecordExceptionAttributesAreExportedAndUserSuppliedValuesWin` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testLogRecordsExportedWithSeverityAndTypedBodies` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testLogBodySupportsNestedMaps` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testLogBodySupportsNonStringTypes` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testLogSeverityNumberAndTextAreExported` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testObservedTimestampIsSetByTheSdkWhenUnspecified` — tbachert ✅ · official ✅

</details>

<details>
<summary>Log record limits (attribute count & value length) — 5 tests (3 env · 2 config)</summary>

- `ConfigLogRecordTest::testLogRecordAttributeValueDepthLimit` — tbachert ✅ · official ❌
- `ConfigLogRecordTest::testLogRecordLimits` — tbachert ✅ · official ❌
- `EnvLogRecordTest::testLogRecordAttributeCountLimit` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testLogRecordAttributeValueLengthLimit` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testZeroAttributeCountLimitDropsAllAttributes` — tbachert ✅ · official ✅

</details>

<details>
<summary>Batch & simple log record processors — 10 tests (6 env · 4 config)</summary>

- `ConfigLogRecordTest::testBatchLogRecordProcessorMaxExportBatchSize` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testBatchLogRecordProcessorScheduleDelay` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testLoggerProviderForceFlushExportsFromEveryRegisteredProcessor` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testSimpleLogRecordProcessorExportsOnEmit` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testBlrpDefaultMaxExportBatchSizeExportsAFullBatchBeforeShutdown` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testBlrpDropsLogRecordsWhenQueueIsFull` — tbachert ✅ · official ❌
- `EnvLogRecordTest::testBlrpExportTimeout` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testBlrpMaxExportBatchSize` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testBlrpMaxQueueSize` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testBlrpScheduleDelayDoesNotLoseLogsAfterFlush` — tbachert ✅ · official ✅

</details>

<details>
<summary>Log severity threshold & trace-based filtering — 7 tests (0 env · 7 config)</summary>

- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorDefaultConfigAppliesMinimumSeverityAndTraceBased` — tbachert ✅ · official ❌
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorMinimumSeverity` — tbachert ✅ · official ❌
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorMinimumSeverityFiltersBelowThreshold` — tbachert ✅ · official ❌
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorMinimumSeverityInfoThreshold` — tbachert ✅ · official ❌
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorTraceBasedDropsLogsFromUnsampledTraces` — tbachert ✅ · official ❌
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorTraceBasedFalseDoesNotFilterUnsampledTraces` — tbachert ✅ · official ✅
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorTraceBasedFiltersUnsampledTraceRecords` — tbachert ✅ · official ❌

</details>

## Resource & entities

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| Resource attributes & service.name | ✅ 8/8 | ✅ 8/8 | ✅ 8/8 | ✅ 8/8 |
| Entities (`OTEL_ENTITIES`, env detector) | ✅ 7/7 | ✅ 1/1 | ❌ 0/7¹⁹ | ❌ 0/1¹⁹ |
| Resource detectors & attribute include/exclude (config file) | – | ✅ 13/13 | – | ⚠️ 10/13²⁰ |
| Unrecognized resource detector name (warn & skip) | – | ✅ 2/2 | – | ✅ 2/2 |

<details>
<summary>Resource attributes & service.name — 16 tests (8 env · 8 config)</summary>

- `ConfigResourceTest::testExplicitResourceAttributesOverrideAttributesList` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributes` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributesAreExemptFromAttributeValueLengthLimit` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributesList` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributesSupportArrayValues` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributesSupportNonStringValues` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributesWithDuplicateKeyAreExportedOnce` — tbachert ✅ · official ✅
- `ConfigResourceTest::testServiceNameFallsBackToSpecDefaultWhenUnset` — tbachert ✅ · official ✅
- `EnvResourceTest::testDefaultResourceAttributesIdentifySdkAndComposerPackage` — tbachert ✅ · official ✅
- `EnvResourceTest::testEmptyServiceNameEnvironmentVariableFallsBackToDefault` — tbachert ✅ · official ✅
- `EnvResourceTest::testResourceAttributes` — tbachert ✅ · official ✅
- `EnvResourceTest::testResourceAttributesDecodeValuesButNotKeys` — tbachert ✅ · official ✅
- `EnvResourceTest::testResourceAttributesEnvironmentValuesAreStrings` — tbachert ✅ · official ✅
- `EnvResourceTest::testResourceAttributesEnvironmentVariableParsesWhitespace` — tbachert ✅ · official ✅
- `EnvResourceTest::testServiceName` — tbachert ✅ · official ✅
- `EnvResourceTest::testServiceNameTakesPrecedenceOverResourceAttribute` — tbachert ✅ · official ✅

</details>

<details>
<summary>Entities (`OTEL_ENTITIES`, env detector) — 8 tests (7 env · 1 config)</summary>

- `ConfigResourceTest::testEnvDetectorParsesEntitiesFromEnvironmentVariable` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntitiesFromEnvironmentVariable` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntityAttributeValuesArePercentDecoded` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntityConflictingIdentityPreservesOnlyLast` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntityDuplicateUsesLastOccurrence` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntityInvalidSchemaUrlIsIgnored` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntityMalformedDefinitionIsSkipped` — tbachert ✅ · official ❌
- `EnvResourceTest::testEntityWithoutSchemaUrlIsExported` — tbachert ✅ · official ❌

</details>

<details>
<summary>Resource detectors & attribute include/exclude (config file) — 13 tests (0 env · 13 config)</summary>

- `ConfigResourceTest::testConfiguredResourceAttributesOverrideDetectorAttributes` — tbachert ✅ · official ✅
- `ConfigResourceTest::testContainerDetectorReportsContainerId` — tbachert ✅ · official ❌
- `ConfigResourceTest::testHostDetectorPopulatesHostAndOsAttributes` — tbachert ✅ · official ✅
- `ConfigResourceTest::testMultipleResourceDetectorsAreCombined` — tbachert ✅ · official ✅
- `ConfigResourceTest::testProcessDetectorReportsProcessAttributes` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceAttributeMergePicksUpdatingValueEvenWhenEmpty` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceDetectionIsDisabledWithoutDetectionNode` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceDetectorExcludesSelectedAttributes` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceDetectorExclusionTakesPrecedenceOverInclusion` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceDetectorIncludesOnlySelectedAttributes` — tbachert ✅ · official ✅
- `ConfigResourceTest::testResourceSchemaUrlConflictingWithDetectedResourcesIsDropped` — tbachert ✅ · official ❌
- `ConfigResourceTest::testResourceSchemaUrlMatchingDetectedResourcesIsExported` — tbachert ✅ · official ✅
- `ConfigResourceTest::testServiceDetectorReadsServiceNameFromEnvironmentVariable` — tbachert ✅ · official ❌

</details>

<details>
<summary>Unrecognized resource detector name (warn & skip) — 2 tests (0 env · 2 config)</summary>

- `ConfigResourceTest::testUnrecognizedResourceDetectorDoesNotPreventOtherDetectors` — tbachert ✅ · official ✅
- `ConfigResourceTest::testUnrecognizedResourceDetectorIsIgnoredWithWarning` — tbachert ✅ · official ✅

</details>

## Exporters & transport

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| OTLP HTTP exporter options: protocol, headers, compression, endpoints, timeouts, size limits, retries | ✅ 29/29 | ✅ 23/23 | ⚠️ 28/29² | ⚠️ 17/23²¹ |
| OTLP gRPC exporter (all signals) | ✅ 13/13 | ✅ 4/4 | ✅ 13/13 | ✅ 4/4 |
| OTLP file exporter (newline-delimited JSON on disk) | – | ✅ 4/4 | – | ✅ 4/4 |
| TLS: CA trust & client certificates (all signals, both protocols) | ✅ 11/11 | ✅ 6/6 | ✅ 11/11 | ✅ 6/6 |
| Console exporter (stdout) | ✅ 3/3 | ✅ 3/3 | ✅ 3/3 | ✅ 3/3 |
| Prometheus exporter (pull, translation & escaping) | ✅ 1/1 | ✅ 11/11 | ❌ 0/1²² | ❌ 0/11²² |

<details>
<summary>OTLP HTTP exporter options: protocol, headers, compression, endpoints, timeouts, size limits, retries — 52 tests (29 env · 23 config)</summary>

- `ConfigBasicTest::testOtlpHttpDefaultsToProtobufEncodingWithoutCompression` — tbachert ✅ · official ✅
- `ConfigBasicTest::testOtlpHttpEncodingJsonIsApplied` — tbachert ✅ · official ✅
- `ConfigBasicTest::testOtlpHttpExporterHeadersAreSentToCollector` — tbachert ✅ · official ✅
- `ConfigBasicTest::testOtlpHttpGzipCompressionIsApplied` — tbachert ✅ · official ✅
- `ConfigBasicTest::testOtlpHttpMaxRequestSizeBlocksOversizedExports` — tbachert ✅ · official ❌
- `ConfigBasicTest::testOtlpHttpMaxResponseSizeRejectsLargeResponses` — tbachert ✅ · official ❌
- `ConfigBasicTest::testOtlpHttpTimeoutDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testOtlpHttpEncodingJsonIsApplied` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testOtlpHttpExporterHeadersAreSentToCollector` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testOtlpHttpGzipCompressionIsApplied` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testOtlpHttpMaxRequestSizeBlocksOversizedExports` — tbachert ✅ · official ❌
- `ConfigLogRecordTest::testOtlpHttpMaxResponseSizeRejectsLargeResponses` — tbachert ✅ · official ❌
- `ConfigLogRecordTest::testOtlpHttpTimeoutDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpCompressionNoneSendsUncompressedExport` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpEncodingJsonIsApplied` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpExporterHeadersAreSentToCollector` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpGzipCompressionIsApplied` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpHeaderWithNullValueIsIgnored` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpHeadersListIsSentToCollector` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpHeadersTakePrecedenceOverHeadersList` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpHttpMaxRequestSizeBlocksOversizedExports` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testOtlpHttpMaxResponseSizeRejectsLargeResponses` — tbachert ✅ · official ❌
- `ConfigMetricReaderTest::testOtlpHttpTimeoutDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `OtlpExporterTest::testCollectorRejectingExportDoesNotBreakShutdown` — tbachert ✅ · official ✅
- `OtlpExporterTest::testExporterHeadersDecodePercentEncodedValues` — tbachert ✅ · official ✅
- `OtlpExporterTest::testGenericOtlpCompressionAppliesToAllSignals` — tbachert ✅ · official ✅
- `OtlpExporterTest::testGenericOtlpEndpointIsUsedWithAppendedSignalPaths` — tbachert ✅ · official ✅
- `OtlpExporterTest::testGenericOtlpHeadersApplyToAllSignals` — tbachert ✅ · official ✅
- `OtlpExporterTest::testGenericOtlpProtocolAppliesToAllSignals` — tbachert ✅ · official ✅
- `OtlpExporterTest::testGenericOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `OtlpExporterTest::testLogsOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `OtlpExporterTest::testMetricExportTimeoutEnvVarDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `OtlpExporterTest::testMetricsOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpEndpointWithTrailingSlashAppendsSignalPath` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpHttpAcceptsResponseWithinSizeLimitAfterDecompression` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpHttpDiscardsResponseExceedingSizeLimitAfterDecompression` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpHttpHonorsThrottlingResponse` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpHttpProtobufProtocolExportsAllSignals` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpHttpRetriesRetryableStatusCodes` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpJsonEncodesIdsAsHexEnumsAsIntegersAndInt64AsStrings` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpProtocolEnvironmentVariableIsCaseInsensitive` — tbachert ✅ · official ✅
- `OtlpExporterTest::testOtlpUserAgentHeaderIdentifiesExporterLanguageAndVersion` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalEndpointWithoutPathSendsToRoot` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalOtlpCompressionAppliesToLogs` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalOtlpCompressionAppliesToMetrics` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalOtlpHeadersApplyToLogs` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalOtlpHeadersApplyToMetrics` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalOtlpHeadersReplaceGenericHeaders` — tbachert ✅ · official ✅
- `OtlpExporterTest::testPerSignalOtlpProtocolOverridesGenericProtocol` — tbachert ✅ · official ✅
- `OtlpExporterTest::testSignalSpecificOtlpEndpointTakesPrecedenceOverGeneric` — tbachert ✅ · official ✅
- `OtlpExporterTest::testTracesOtlpTimeoutEnvVarDropsExportWhenCollectorIsSlow` — tbachert ✅ · official ✅
- `OtlpExporterTest::testUnrecognizedProtocolFallsBackToDefault` — tbachert ✅ · official ❌

</details>

<details>
<summary>OTLP gRPC exporter (all signals) — 17 tests (13 env · 4 config)</summary>

- `GrpcTest::testConfigFileGrpcExporterExportsLogs` — tbachert ✅ · official ✅
- `GrpcTest::testConfigFileGrpcExporterExportsMetrics` — tbachert ✅ · official ✅
- `GrpcTest::testConfigFileGrpcExporterExportsSpans` — tbachert ✅ · official ✅
- `GrpcTest::testConfigFileInsecureGrpcExporter` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcGzipCompressionIsApplied` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcHttpsSchemeTakesPrecedenceOverInsecureEnvVar` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcInsecureEnvVarDialsPlaintext` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcProtocolExportsSpans` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcProtocolSendsConfiguredHeadersAsMetadata` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcSchemelessEndpointIsSecureByDefault` — tbachert ✅ · official ✅
- `GrpcTest::testEnvGrpcWithoutTls` — tbachert ✅ · official ✅
- `GrpcTest::testGenericGrpcInsecureEnvVarDialsPlaintext` — tbachert ✅ · official ✅
- `GrpcTest::testGenericGrpcProtocolAppliesToAllSignals` — tbachert ✅ · official ✅
- `GrpcTest::testGrpcErrorStatusIsReportedWithoutRetry` — tbachert ✅ · official ✅
- `GrpcTest::testLogsInsecureEnvVarDialsPlaintext` — tbachert ✅ · official ✅
- `GrpcTest::testMetricsInsecureEnvVarDialsPlaintext` — tbachert ✅ · official ✅
- `GrpcTest::testPerSignalGrpcInsecureOverridesGeneric` — tbachert ✅ · official ✅

</details>

<details>
<summary>OTLP file exporter (newline-delimited JSON on disk) — 4 tests (0 env · 4 config)</summary>

- `ConfigBasicTest::testOtlpFileExporterDefaultsToStdout` — tbachert ✅ · official ✅
- `ConfigBasicTest::testOtlpFileExporterWritesNewlineDelimitedJson` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testOtlpFileExporterWritesLogsToNewlineDelimitedJson` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testOtlpFileMetricExporterWritesNewlineDelimitedJson` — tbachert ✅ · official ✅

</details>

<details>
<summary>TLS: CA trust & client certificates (all signals, both protocols) — 17 tests (11 env · 6 config)</summary>

- `GrpcTest::testGrpcClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `GrpcTest::testGrpcLogsClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `GrpcTest::testGrpcMetricsClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `TlsTest::testConfigFileCaFileTrustsSelfSignedCollector` — tbachert ✅ · official ✅
- `TlsTest::testConfigFileCaFileTrustsSelfSignedLogsCollector` — tbachert ✅ · official ✅
- `TlsTest::testConfigFileCaFileTrustsSelfSignedMetricsCollector` — tbachert ✅ · official ✅
- `TlsTest::testConfigFileClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `TlsTest::testEnvCertificateTrustsSelfSignedCollector` — tbachert ✅ · official ✅
- `TlsTest::testEnvClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `TlsTest::testGenericCertificateTrustsSelfSignedCollector` — tbachert ✅ · official ✅
- `TlsTest::testGenericClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `TlsTest::testLogsCertificateEnvVarTrustsSelfSignedCollector` — tbachert ✅ · official ✅
- `TlsTest::testLogsClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `TlsTest::testMetricsCertificateEnvVarTrustsSelfSignedCollector` — tbachert ✅ · official ✅
- `TlsTest::testMetricsClientCertificateIsPresentedAndVerified` — tbachert ✅ · official ✅
- `TlsTest::testMissingClientCertificateIsRejected` — tbachert ✅ · official ✅
- `TlsTest::testUnknownCaIsRejectedByDefaultVerification` — tbachert ✅ · official ✅

</details>

<details>
<summary>Console exporter (stdout) — 6 tests (3 env · 3 config)</summary>

- `ConfigBasicTest::testConsoleExporterWritesSpansToStdout` — tbachert ✅ · official ✅
- `ConfigLogRecordTest::testConsoleExporterWritesLogsToStdout` — tbachert ✅ · official ✅
- `ConfigMetricReaderTest::testConsoleExporterWritesMetricsToStdout` — tbachert ✅ · official ✅
- `EnvLogRecordTest::testLogsConsoleExporterWritesToStdout` — tbachert ✅ · official ✅
- `EnvMetricsTest::testMetricsConsoleExporterWritesToStdout` — tbachert ✅ · official ✅
- `EnvSdkTest::testConsoleExporterWritesSpansToStdout` — tbachert ✅ · official ✅

</details>

<details>
<summary>Prometheus exporter (pull, translation & escaping) — 12 tests (1 env · 11 config)</summary>

- `ConfigPrometheusExporterTest::testPrometheusEscapingAllowUtf8PreservesValidUtf8Names` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusEscapingDotsSchemeEscapesDotsAndUnderscores` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusEscapingUnderscoresReplacesNonLegacyCharacters` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusEscapingValuesSchemeEncodesCodePoints` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusReaderInfoMetricsCanBeDisabled` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusReaderServesMetricsOnConfiguredPort` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusResourceConstantLabelsAreExcluded` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusResourceConstantLabelsAreIncluded` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusTranslationStrategyNoUtf8EscapingWithSuffixes` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusTranslationStrategyUnderscoreEscapingWithoutSuffixes` — tbachert ✅ · official ❌
- `ConfigPrometheusExporterTest::testPrometheusTranslationStrategyWithoutSuffixes` — tbachert ✅ · official ❌
- `EnvMetricsTest::testPrometheusExporterServesMetricsOnConfiguredPort` — tbachert ✅ · official ❌

</details>

## SDK-level & cross-cutting

| Behavior | tbachert env | tbachert config | official env | official config |
|---|---|---|---|---|
| SDK enablement & per-signal exporter selection (`OTEL_SDK_DISABLED`, `*_EXPORTER`) | ✅ 10/10 | ✅ 1/1 | ✅ 10/10 | ✅ 1/1 |
| Provider configurators: scope filtering (wildcards, case sensitivity, isolation) | – | ✅ 18/18 | – | ✅ 18/18 |
| Env value parsing & leniency: empty values, invalid sampler/propagator, malformed attributes (env-only semantics) | ✅ 5/5 | – | ⚠️ 2/5² | – |
| `OTEL_LOG_LEVEL` (self-diagnostic output) | ✅ 1/1 | ✅ 2/2 | ✅ 1/1 | ⚠️ 1/2²³ |
| Config file basics: no-op SDK, format versioning, missing file, independent signals | – | ✅ 4/4 | – | ✅ 4/4 |
| Component lists in configuration mode: provider `processors`/`readers` required and non-null; a null is not a valid value for an `array`-typed property | – | ✅ 11/11 | – | ⚠️ 10/11²⁴ |
| ID generation (random) | – | ✅ 1/1 | – | ❌ 0/1²⁵ |
| Variable substitution: `${}`, defaults, escaping, type coercion | – | ✅ 14/14 | – | ⚠️ 13/14²¹ |
| Environment variable precedence & ignore rules in config-file mode | – | ✅ 5/5 | – | ✅ 5/5 |
| SDK self-observability disabled by default | – | ✅ 1/1 | – | ✅ 1/1 |

<details>
<summary>SDK enablement & per-signal exporter selection (`OTEL_SDK_DISABLED`, `*_EXPORTER`) — 11 tests (10 env · 1 config)</summary>

- `ConfigBasicTest::testDisabledConfigurationDisablesAllSignals` — tbachert ✅ · official ✅
- `EnvSdkTest::testDisabledSdkDoesNotDisablePropagators` — tbachert ✅ · official ✅
- `EnvSdkTest::testLogsExporterNoneDisablesOnlyLogExport` — tbachert ✅ · official ✅
- `EnvSdkTest::testMetricsExporterNoneDisablesOnlyMetricExport` — tbachert ✅ · official ✅
- `EnvSdkTest::testSdkDisabled` — tbachert ✅ · official ✅
- `EnvSdkTest::testSdkDisabledAcceptsCaseInsensitiveTrue` — tbachert ✅ · official ✅
- `EnvSdkTest::testSdkDisabledDoesNotAcceptOneAsTrue` — tbachert ✅ · official ✅
- `EnvSdkTest::testSdkEnabled` — tbachert ✅ · official ✅
- `EnvSdkTest::testTracesExporterNoneDisablesOnlyTraceExport` — tbachert ✅ · official ✅
- `OtlpExporterTest::testEmptyTracesExporterEnvironmentVariableFallsBackToOtlp` — tbachert ✅ · official ✅
- `OtlpExporterTest::testTracesExporterEnvironmentVariableIsCaseInsensitive` — tbachert ✅ · official ✅

</details>

<details>
<summary>Provider configurators: scope filtering (wildcards, case sensitivity, isolation) — 18 tests (0 env · 18 config)</summary>

- `ConfigConfiguratorsTest::testConfiguratorConfigurationIsIsolatedBetweenSignals` — tbachert ✅ · official ✅
- `ConfigConfiguratorsTest::testConfiguratorDefaultsAreEnabledWhenDefaultConfigIsOmitted` — tbachert ✅ · official ✅
- `ConfigConfiguratorsTest::testConfiguratorsSupportAsteriskWildcard` — tbachert ✅ · official ✅
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorCanDisableDefaultLoggersAndEnableMatchingLogger` — tbachert ✅ · official ✅
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorCanDisableMatchingLoggerWithDefaultEnabled` — tbachert ✅ · official ✅
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorMatchingIsCaseSensitive` — tbachert ✅ · official ✅
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorQuestionMarkWildcard` — tbachert ✅ · official ✅
- `ConfigLoggerConfiguratorTest::testLoggerConfiguratorSupportsWildcardMatching` — tbachert ✅ · official ✅
- `ConfigMeterConfiguratorTest::testMeterConfiguratorCanDisableDefaultMetersAndEnableMatchingMeter` — tbachert ✅ · official ✅
- `ConfigMeterConfiguratorTest::testMeterConfiguratorCanDisableMatchingMeterWithDefaultEnabled` — tbachert ✅ · official ✅
- `ConfigMeterConfiguratorTest::testMeterConfiguratorMatchingIsCaseSensitive` — tbachert ✅ · official ✅
- `ConfigMeterConfiguratorTest::testMeterConfiguratorQuestionMarkWildcard` — tbachert ✅ · official ✅
- `ConfigMeterConfiguratorTest::testMeterConfiguratorSupportsWildcardMatching` — tbachert ✅ · official ✅
- `ConfigTracerConfiguratorTest::testTracerConfiguratorCanDisableDefaultTracersAndEnableMatchingTracer` — tbachert ✅ · official ✅
- `ConfigTracerConfiguratorTest::testTracerConfiguratorCanDisableMatchingTracer` — tbachert ✅ · official ✅
- `ConfigTracerConfiguratorTest::testTracerConfiguratorMatchingIsCaseSensitive` — tbachert ✅ · official ✅
- `ConfigTracerConfiguratorTest::testTracerConfiguratorQuestionMarkWildcard` — tbachert ✅ · official ✅
- `ConfigTracerConfiguratorTest::testTracerConfiguratorSupportsWildcardMatching` — tbachert ✅ · official ✅

</details>

<details>
<summary>Env value parsing & leniency: empty values, invalid sampler/propagator, malformed attributes (env-only semantics) — 5 tests (5 env · 0 config)</summary>

- `EnvEdgeCasesTest::testEmptyEnvironmentVariableBehavesAsUnset` — tbachert ✅ · official ✅
- `EnvEdgeCasesTest::testInvalidSamplerArgumentDoesNotPreventSdkStartup` — tbachert ✅ · official ❌
- `EnvEdgeCasesTest::testInvalidSamplerDoesNotPreventSdkStartup` — tbachert ✅ · official ❌
- `EnvEdgeCasesTest::testMalformedResourceAttributesAreIgnored` — tbachert ✅ · official ❌
- `EnvEdgeCasesTest::testUnknownPropagatorDisablesPropagationWithoutBreakingStartup` — tbachert ✅ · official ✅

</details>

<details>
<summary>`OTEL_LOG_LEVEL` (self-diagnostic output) — 3 tests (1 env · 2 config)</summary>

- `ConfigBasicTest::testLogLevelDefaultsToInfo` — tbachert ✅ · official ❌
- `ConfigBasicTest::testLogLevelErrorSuppressesSdkWarnings` — tbachert ✅ · official ✅
- `EnvSdkTest::testLogLevelNoneSuppressesSelfDiagnostics` — tbachert ✅ · official ✅

</details>

<details>
<summary>Config file basics: no-op SDK, format versioning, missing file, independent signals — 4 tests (0 env · 4 config)</summary>

- `ConfigBasicTest::testConfigFileNewerMinorFormatIsAcceptedWithWarning` — tbachert ✅ · official ✅
- `ConfigBasicTest::testMissingConfigFileFailsInitialization` — tbachert ✅ · official ✅
- `ConfigBasicTest::testSignalsCanBeConfiguredIndependently` — tbachert ✅ · official ✅
- `ConfigBasicTest::testUnsupportedFileFormatResultsInNoOpSdk` — tbachert ✅ · official ✅

</details>

<details>
<summary>Component lists in configuration mode: provider `processors`/`readers` required and non-null; a null is not a valid value for an `array`-typed property — 11 tests (0 env · 11 config)</summary>

- `ConfigComponentListsTest::testLoggerProviderWithEmptyProcessorsFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testLoggerProviderWithNullProcessorsFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testLoggerProviderWithoutProcessorsKeyFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testMeterProviderWithEmptyReadersFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testMeterProviderWithEmptyViewsFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testMeterProviderWithNullReadersFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testMeterProviderWithNullViewsIsRejected` — tbachert ✅ · official ❌
- `ConfigComponentListsTest::testMeterProviderWithoutReadersKeyFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testTracerProviderWithEmptyProcessorsFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testTracerProviderWithNullProcessorsFailsInitialization` — tbachert ✅ · official ✅
- `ConfigComponentListsTest::testTracerProviderWithoutProcessorsKeyFailsInitialization` — tbachert ✅ · official ✅

</details>

<details>
<summary>ID generation (random) — 1 tests (0 env · 1 config)</summary>

- `ConfigBasicTest::testIdGeneratorRandomProducesSpecConformIds` — tbachert ✅ · official ❌

</details>

<details>
<summary>Variable substitution: `${}`, defaults, escaping, type coercion — 14 tests (0 env · 14 config)</summary>

- `ConfigSubstitutionTest::testDefaultValueIsUsedOnlyWhenVariableIsUnset` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testDefaultValueIsUsedWhenVariableIsEmpty` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testDoubleDollarEscapesSubstitution` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testEnvironmentValueCannotInjectYamlStructure` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testEscapedSubstitutionReferencesResolveToTheSpecTableOutputs` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testInvalidSubstitutionFailsInitialization` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testInvalidSubstitutionYieldsNoPartialResults` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testMultipleReferencesInOneString` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testPlainAndEnvPrefixedReferencesResolveToTheSameValue` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testSubstitutedBooleanIsCoercedForTypedNode` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testSubstitutedHexIntegerIsCoercedForTypedNode` — tbachert ✅ · official ❌
- `ConfigSubstitutionTest::testSubstitutionIsNotAppliedToMappingKeys` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testSubstitutionIsNotRecursive` — tbachert ✅ · official ✅
- `ConfigSubstitutionTest::testUndefinedVariableResolvesToEmptyValueAndNodeFallsBackToDefault` — tbachert ✅ · official ✅

</details>

<details>
<summary>Environment variable precedence & ignore rules in config-file mode — 5 tests (0 env · 5 config)</summary>

- `ConfigBasicTest::testConfigFileModeIgnoresOtherEnvironmentVariables` — tbachert ✅ · official ✅
- `ConfigPrecedenceTest::testConfigFileIgnoresSdkDisabledEnvVar` — tbachert ✅ · official ✅
- `ConfigPrecedenceTest::testConfigFileIgnoresTracesSamplerEnvVar` — tbachert ✅ · official ✅
- `ConfigPrecedenceTest::testConfigFileResourceAttributesTakePrecedenceOverEnvironment` — tbachert ✅ · official ✅
- `ConfigPrecedenceTest::testConfigModeDefaultPropagatorIsNone` — tbachert ✅ · official ✅

</details>

<details>
<summary>SDK self-observability disabled by default — 1 tests (0 env · 1 config)</summary>

- `ConfigSelfObservabilityTest::testSelfObservabilityIsDisabledByDefault` — tbachert ✅ · official ✅

</details>

## Footnotes

¹ **No log-record-to-span-event bridge in configuration mode (1 test).** The
`event_to_span_event_bridge/development` processor node is absent from the
v1.0.0 `logger_provider` schema and appears there only from data model 1.1, so
the configuration is rejected before the SDK is built: `component
"opentelemetry\sdk\logs\logrecordprocessorinterface" uses unknown provider
"event_to_span_event_bridge/development", available providers are "batch",
"simple"`. `open-telemetry/sdk` implements `file_format: "1.0"`, as its own
runtime warning states, so rejecting a configuration that installs the bridge is
what the 1.0 model implies — it is not evidence of a missing 1.0
implementation. Counted with the newer-data-model row of the tracking table.  
² **Invalid environment values are not tolerated (6 tests).** Five of them
abort SDK initialization instead of logging a warning and falling back to the
default: an unrecognized sampler identifier (`unknown sampler: not-a-sampler`),
an unrecognized protocol (`unknown protocol: carrier-pigeon`), and three
unparseable numeric values — an invalid `OTEL_TRACES_SAMPLER_ARG` in two
settings (`value "bogus" contains non-numeric value`, `value "not-a-number"
contains non-numeric value`) and an unparseable attribute count limit
(`value has invalid type "string"`). The remaining one drops a value without
aborting initialization: a malformed `OTEL_RESOURCE_ATTRIBUTES` list loses the
valid entry as well (`Resource attribute "good.key" was not found.`). The
specification requires the fallback.
Reported upstream: the unrecognized enum values as
[#2137](https://github.com/open-telemetry/opentelemetry-php/issues/2137), open
with no fix in progress; the unparseable numeric values as
[#2136](https://github.com/open-telemetry/opentelemetry-php/issues/2136), open,
with [PR #2144](https://github.com/open-telemetry/opentelemetry-php/pull/2144)
open against it; the `OTEL_RESOURCE_ATTRIBUTES` list handling is untracked.

Differently-cased enum values are no longer part of this group. They were
reported as
[#2138](https://github.com/open-telemetry/opentelemetry-php/issues/2138), closed
by the merged [PR #2142](https://github.com/open-telemetry/opentelemetry-php/pull/2142),
which lowercases enum values before they reach the component registry. That fix
is in the `open-telemetry/sdk` release this suite now runs, and the mixed-case
`OTEL_PROPAGATORS`, `OTEL_TRACES_SAMPLER`, `OTEL_EXPORTER_OTLP_PROTOCOL` and
`OTEL_TRACES_EXPORTER` values it covers pass in this run.  
³ **Composite samplers in configuration mode: the `rv` and parent-threshold
coverage in this cell is SHOULD-level or supplemental-guidance coverage, and the
cross-SDK difference it measured is an implementation-defined warning (no failing
test).** `ConfigProbabilitySamplerTest` passes in full on both SDKs in this run.
Its valid-`rv` propagation assertions are SHOULD-level coverage that both SDKs
satisfy (`trace/tracestate-handling.md:170-171`, "Explicit randomness values …
SHOULD NOT be erased"). Its parent-threshold assertions follow the supplemental
guidance that section declares at `trace/tracestate-probability-sampling.md:237-241`,
not a normative requirement. What the two SDKs show in that area is a difference in the self-diagnostic, not
in the decision: for a parent whose
threshold is apparently inconsistent with its sampled flag, both SDKs erase the
threshold and keep the parent's sampled decision — official by comparing
`isSampled()` against the threshold and falling through
(`Trace/Sampler/Consistent/ComposableParentThreshold.php`, "An apparently
inconsistent `th` is erased, that is treated as absent"), tbachert by inheriting
the parent threshold unconditionally with the check in
`CompositeSampler.php:70-72`. tbachert additionally emits a warning no
specification requires (`otel.WARNING: Mismatch between sampling threshold and
sampled flag detected. Ignoring sampling threshold.`), while official logs
nothing: its whole `Trace/Sampler/Consistent/` package contains no logger call.
The two therefore do not behave identically there, and neither side's behavior
in that spot is a conformance gap. The failure in this cell is footnote ⁴, for
`open-telemetry/sdk`; it is not caused by what this footnote describes.  
⁴ **Sampler compatibility warnings: both are asserted presence-only, and
official omits one of them (1 test).** `ConfigSamplingTest` covers the two
warnings the specification requires: `trace/sdk.md:528-530`, a
`TraceIdRatioBased` sampler queried with a non-empty parent span context
(`testTraceIdRatioBasedSamplerWarnsWhenUsedAsChildSampler`, passing on both
SDKs), and `trace/sdk.md:594-598`, a probability sampler presuming TraceID
randomness while the Trace random flag is unset
(`testProbabilitySamplerWarnsWhenTraceRandomFlagIsNotSet`, the failing test).
Both spec statements are explicitly illustrative — "SHOULD emit a warning **such
as**" and "As an **example** of this compatibility warning" — so each test
asserts only that a diagnostic appears, never its wording and never a number of
occurrences. tbachert emits both: `otel.WARNING: The TraceIdRatioBased sampler is
operating as a child sampler; the behavior is subject to change. Please upgrade
this SDK configuration to use ProbabilitySampler.` and `otel.WARNING: The sampler
is presuming TraceIDs are random and expects the Trace random flag to be set in
confirmation. Please upgrade your caller(s) to use W3C Trace Context Level 2.`
official emits the first one — the same two wordings, chosen by whether the
parent trace-state carries a valid `th` or `rv` — from
`Trace/Sampler/TraceIdRatioBasedSampler.php`, guarded by a `warnedAsChild`
flag so it appears once per sampler instance — and has no ProbabilitySampler/TraceID-randomness
warning anywhere: no such string occurs in its vendor tree, and the
`Consistent/CompositeSampler` that `probability/development` builds has no logger
at all. That single absence is the only gap these two tests add. tbachert's
second warning differs from the spec's example wording (it says "The sampler is
presuming" for a node configured as `probability/development`, where the example
names the `ProbabilitySampler`); the wording is illustrative, so that is not a
conformance gap, and the message is not especially actionable either — it states
an internal presumption instead of naming the configuration a user would change.

Test design, not a defect: official logs `file_format "1.2" is newer than the
1.0 implemented by this SDK; configuration it introduces may be ignored` on every
configuration-file run. A literal "no warning in the control run" assertion would
therefore fail on official, and a bare "at least one warning in the trigger run"
assertion would pass there vacuously, so each test runs a control first under one
identical configuration and asserts that the trigger run emits more warnings than
that baseline. The notice is only a log statement — the `FILE_FORMAT_MAJOR` /
`FILE_FORMAT_MINOR` gate in
`Configuration/Internal/ComponentProvider/OpenTelemetrySdk.php`, commented "Warned
here rather than during validation", filters no configuration node — and it is not
why the node under test had an effect: probes on official show
`probability/development` genuinely governed the child span, whose context carried
the `ot=th:…` tracestate entry that `always_on` in the same position did not
write, and the same node with `ratio: 0.0` dropped a child of a sampled remote
parent that a default parent-based sampler would have kept.  
⁵ **`always_record` (2 tests).** The sampler node exists only in data model 1.2
(`AlwaysRecordSampler` appears in the v1.2.0 and main configuration schemas, not
in v1.0.0 or v1.1.0), so the configuration is rejected before the SDK is built:
`component "opentelemetry\sdk\trace\samplerinterface" uses unknown provider
"always_record", available providers are "always_off", "always_on",
"composite/development", "parent_based", "probability/development",
"trace_id_ratio_based"`. Same missing newer data model as the data-model row of
the tracking table. The second test configures `always_record` without its
required `root` child and asserts that the rejection diagnostic names that
missing child; official's diagnostic names the unknown provider instead, so the
test fails on an assertion about the diagnostic rather than on a missing
initialisation error — the `always_record` part of the assertion passes and the
`root` part is what fails. tbachert has the node and passes both tests.  
⁶ **`jaeger_remote` is not implemented (8 tests: 5 env, 3 configuration).**
`OTEL_TRACES_SAMPLER=jaeger_remote` aborts initialization with
`unknown sampler: jaeger_remote` (4 env tests), and the
`jaeger_remote/development` sampler node — which *is* part of data model 1.0 —
has no provider, so two configuration-file initializations fail with `component
"opentelemetry\sdk\trace\samplerinterface" uses unknown provider
"jaeger_remote/development", available providers are …`. The two remote-dial
tests (1 env, 1 configuration) show the same gap one step earlier:
because no jaeger sampler is created, nothing dials the suite's sampling server,
and they fail as `The gRPC client did not dial the endpoint within 15 seconds
(Amp\TimeoutException: Operation timed out)`. All eight tests carry
`#[Group('async'), Group('jaeger')]`, so these cells are **not** 🟨:
`--exclude-group async` removes every test in them, which empties the cell
instead of turning it green. Untracked upstream.  
⁷ **Attribute and log-record limits in configuration mode (5 tests).** Three of
them are rejections of `attribute_value_depth_limit`, which exists only in data
model 1.2 (see the data-model row of the tracking table):
`unrecognized option "attribute_value_depth_limit" under
"open_telemetry.attribute_limits"`, the same under
`"open_telemetry.tracer_provider.limits"` and under
`"open_telemetry.logger_provider.limits"`. The other two are limits that no
configuration is needed to observe and that are not enforced: nested attribute
values are dropped entirely instead of being truncated at the default value-depth
limit (`Failed asserting that actual size 0 matches expected size 1.`), and log
record attribute count/length limits are ignored (`Failed asserting that actual
size 3 matches expected size 2.`). The value-depth default the test asserts (64)
is itself specified only in data model 1.2, so that test measures the missing
newer model as much as an unenforced limit; it is counted with the unenforced
limits here, and moving it to the data-model row is a classification decision
that has not been made. Untracked upstream.  
⁸ **Queue-full behavior cannot be observed (2 tests).** The batch span processor
and the batch log record processor flush synchronously when the queue is full,
so the queue never overflows and nothing is dropped. Untracked upstream.  
⁹ **The periodic exporting `MetricReader` does not repeat collections (12
tests).** The export interval is not used by the reader, so only a single
collection happens at shutdown: multi-collection pipeline behavior (series
separation, gauge/observable instruments across collections), delta temporality,
cumulative start timestamps and interval-controlled collection all become
unobservable. Issue
[#1884](https://github.com/open-telemetry/opentelemetry-php/issues/1884)
("Periodic exporting MetricReader not working", open).  
¹⁰ **Timing-dependent failures and cells marked 🟨:** a cell is marked 🟨 when
every failing test in it belongs to the `async` group; such a cell turns green
when those tests are excluded (`--exclude-group async`). A cell that contains
both timing-dependent failures and a genuine implementation failure carries the
ordinary marker instead, and the caveat still applies to its `async` tests.
These failures occur in the official columns only — the tbachert run passes the
same tests — and they are counted in the run totals like any other failure.
Their cause is footnote ⁹.  
¹¹ **Exemplars are not captured (4 tests).** The filter *values* are accepted
since [PR #2057](https://github.com/open-telemetry/opentelemetry-php/pull/2057)
(closed issue
[#2054](https://github.com/open-telemetry/opentelemetry-php/issues/2054)), but
no exemplars are exported for `always_on` or
`trace_based`, and an invalid filter value falls back to no exemplars instead of
the default `trace_based`. The invalid-value fallback is reported upstream as
[#2137](https://github.com/open-telemetry/opentelemetry-php/issues/2137) — an
unrecognized enum value must be ignored in favour of the default, and that issue
is still open with no fix in progress. Nothing in this row fails for
enum-value casing: the case-insensitive reading reported as
[#2138](https://github.com/open-telemetry/opentelemetry-php/issues/2138) is
closed by the merged [PR #2142](https://github.com/open-telemetry/opentelemetry-php/pull/2142),
which lowercases the value `getEnum()` returns (covering `always_On` in
`OTEL_METRICS_EXEMPLAR_FILTER`), and is in the release this suite now runs. The
missing exemplar capture is untracked.  
¹² **Default histogram aggregation is not applied (4 tests).**
`OTEL_EXPORTER_OTLP_METRICS_DEFAULT_HISTOGRAM_AGGREGATION` is ignored, and the
`default_histogram_aggregation` node "parses but is not applied yet" per the
configuration package's changelog; `base2_exponential_bucket_histogram` parses, then
falls back to the reader default, so the spec's default boundaries and scales
are never produced. Untracked upstream.  
¹³ **`OTEL_METRIC_EXPORT_MAX_BATCH_SIZE` is not read (1 test).** The variable is
defined by `configuration/sdk-environment-variables.md` ("Periodic exporting
MetricReader") as the maximum number of metric data points provided to a single
export, default no limit, positive integers. `open-telemetry/sdk` has no entry
for it in `Common/Configuration/Variables.php` and ignores it silently: with the
limit set to 2, all five data points still arrive in one export. Not the
data-model gap of footnote ¹⁴. Not reported upstream.  
¹⁴ **`max_export_batch_size` on a periodic reader (2 tests).** Only the metric
placement of this node is newer than the implemented model: the node is part of
data model 1.0's batch log record and batch span processors — those tests pass
on both SDKs — while 1.0's `meter_provider` has no `max_export_batch_size`
under `readers` and gains it only from data model 1.1. Both metric
configurations are therefore rejected before the reader is built (`unrecognized
option "max_export_batch_size/development" under "periodic"`). Counted with the
newer-data-model row of the tracking table.  
¹⁵ **View aggregation overrides are not honored (2 tests).** A view selecting a
base2 exponential histogram does not produce the expected metric stream, and an
aggregation incompatible with the instrument kind is not ignored. Untracked
upstream.  
¹⁶ **Composable views (6 tests).** `view_matching_mode/development` exists only
in data model 1.2, so every configuration using composable views is rejected at
initialization.  
¹⁷ **Cardinality limits are not applied (9 tests).** Per the configuration
package's changelog,
"Cardinality limits are not applied yet": reader and view cardinality limits
produce no overflow series and are not enforced per instrument type. Untracked
upstream.  
¹⁸ **`logger_configurator` severity and trace filters are inert (6 tests).**
`minimum_severity` and `trace_based` are parsed but, per the configuration
package's changelog,
"not applied yet": logs below the threshold and records from unsampled traces
are exported. Untracked upstream.  
¹⁹ **`OTEL_ENTITIES` is not implemented (8 tests).** The environment entity
detector does not read `OTEL_ENTITIES` — not for the plain form, duplicates,
conflicting identities, malformed definitions, schema-url handling or percent
decoding — and the configuration-file env detector reports no entities either.
Untracked upstream.  
²⁰ **Resource detectors in configuration mode (3 tests).** The container detector
reports no container id (`Resource attribute "container.id" was not found.`);
the service detector does read `service.name` from `OTEL_SERVICE_NAME` — that
assertion passed — and what is missing is the instance id it also specifies
(`Resource attribute "service.instance.id" was not found.`); and a resource
`schema_url` conflicting with detected resources is not dropped
(`Failed asserting that two arrays are identical.`, with the conflicting
`https://example.com/schemas/custom-1.0` still present). Untracked upstream.  
²¹ **OTLP request/response size limits (7 tests).** `max_request_size` and
`max_response_size` on exporter configuration nodes exist only in data model
1.2, so the six configurations (traces, logs, metrics) are rejected
(`unrecognized option "max_request_size" under "otlp_http". available options
are "compression", "encoding", "endpoint", "headers", "headers_list",
"timeout", "tls"`). The seventh test is the one that substitutes a hexadecimal
value into such a node; it fails on that same unknown node
(`invalid configuration for path "batch.exporter": unrecognized option
"max_request_size" under "otlp_http"`), not on coercing the substituted value.

The same row's two environment-mode response-size tests show the other half of
that node, and they show it passing on both SDKs: the limit the OTLP/HTTP
section requires — "The client MUST limit the size of the response body when
parsing it, including after decompression … If the limit is exceeded, the client
MUST treat the response as a non-retryable error and SHOULD record the fact that
the response was discarded" — is enforced by both, each against the
specification's **RECOMMENDED** default of 4 MiB. tbachert bounds the decoded
stream (`Amp\ByteStream\BufferException: Buffer length limit of 4194304 bytes
exceeded`); official discards the body with `OTLP/HTTP response body discarded,
it exceeds the size limit` and fails the export with `Response body exceeds the
limit of 4194304 bytes`, the failing frame being the gzip decode step
(`PsrUtils::decodeWithLimit()` against the `PsrTransport` constructor default
`DEFAULT_MAX_RESPONSE_BODY_SIZE`). In both runs the collector observed exactly
one request, so neither retried; the response is gzip-encoded and far smaller on
the wire than its 5 MiB decoded size, which is what makes that pair a test of
the bound applied after decompression rather than of the compressed size. What
those two tests measure is the default each SDK reports, not a constant the
specification mandates: 4 MiB appears there only as a recommended default, paired
with "Implementations SHOULD allow this limit to be configured".

Configurability is where the two SDKs differ, and it is the same gap as the
seven rejections above, not a second one: `open-telemetry/sdk` exposes no
configuration surface for the limit at all — that constant is only its transport
constructor default, with no configuration node and no `OTEL_EXPORTER_OTLP_*`
variable for it — while `tbachert/otel-sdk` accepts `max_response_size` in
configuration-file mode (`integerNode('max_response_size')->min(1)
->defaultValue(4194304)`), which is why the request- and response-size
configuration tests of this row are green on it and rejected on official.
Neither SDK reads an environment variable for the limit, and the specification
defines none for it, so nothing is missing on that side; no test in this suite
asserts configurability, so this is a difference between the two SDKs measured
against a `SHOULD`, not a spec violation the suite demonstrates. It is the same
absent 1.2 node the seven failures above measure, so it adds no row of its own
to the tracking table.  
²² **Prometheus exporter is not available (12 tests).** In configuration mode
the pull-type meter reader itself has no provider: `Component
"OpenTelemetry\SDK\Metrics\MetricReaderInterface" uses unknown provider "pull",
available providers are "periodic"` (11 tests). In environment mode the exporter
selection fails with "Metric exporter factory not registered for protocol:
prometheus" (1 test). A pull exporter additionally needs an async runtime to
serve the reader. Not reported upstream (by decision).  
²³ **`OTEL_LOG_LEVEL` diagnostics in configuration mode (1 test).** Only one of
the two tests in this row fails, and neither failure is caused by the
`file_format "1.2" is newer than 1.0` notice. What the run shows is that a
configured `log_level` re-levels only the diagnostics the configuration path
emits while it creates components: `Configuration/Internal/ComponentProvider/OpenTelemetrySdk.php`
resolves `log_level`, calls `SdkBuilder::setLogLevel()` and installs
`withLogger(new ConfiguredLogger($logLevel))` on the component-creation context,
whereas the SDK-wide `Logging::setLogLevel()` is only applied by
`SdkBuilder::buildAndRegisterGlobal()` — and the file-based autoloader
(`SDK/SdkAutoloader::fileBasedInitializer()`) builds the SDK with
`SdkBuilder::build()` instead. Diagnostics that SDK internals emit through the
API's own logger therefore keep the environment default (`info`): at
`log_level: error` the `file_format` notice *is* suppressed, while the span-limit
warning from `SDK/Trace/Span.php(405)` survives
(`Expected no span-limit diagnostic at the error log level. Failed asserting
that 'OpenTelemetry: [warning] Dropped span attributes, links or events in
/php/sdks/official/vendor/open-telemetry/sdk/Trace/Span.php(405)' does not
match …`). The companion test, which asserts that nothing below error severity
is reported at `log_level: error`, passes. Reported upstream as
[#2132](https://github.com/open-telemetry/opentelemetry-php/issues/2132), open:
inject a logger into the SDK components instead of routing them through the
static internal logger, which is the same split between the two paths this test
measures. [PR #2145](https://github.com/open-telemetry/opentelemetry-php/pull/2145)
is open against the metrics part of that request and is not merged.  
²⁴ **An explicit `meter_provider.views: null` is accepted by official; the
suite asserts rejection (1 test).** Two readings of the configuration model
exist for a present-but-null `views` and the suite pins the strict one, so this
cell measures a data-model interpretation rather than a confirmed implementation
defect.

The strict reading: in the configuration model (v1.0.0, v1.1.0, v1.2.0 and main
alike) `TracerProvider.processors`, `MeterProvider.readers` and
`LoggerProvider.processors` are `type: array` with `minItems: 1` and *are*
listed in their type's `required` array, each described as "Property is required
and must be non-null", with no default or null behaviour defined. `views` is
`type: array` with `minItems: 1` too, but it is *not* in `MeterProvider`'s
`required` array. Nullability in this model is spelled out in the type union:
`ExemplarFilter` in the same schema file is `type: ["string", "null"]` and
every genuinely nullable property does the same, while `"null"` is not part of
`views`' union. `opentelemetry-configuration`'s CONTRIBUTING.md states the
negative case for sibling nodes directly — "Setting `exporter` to `null` or any
non-object value is invalid", "Setting `limits` to `null` is invalid"
(<https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.2.0/CONTRIBUTING.md#L123-L126>).
A present `views` must therefore hold a value of its declared type, and `null`
is rejected like the too-short list `views: []`, which both SDKs reject; that
both reject `views: []` shows the shared rule is the declared type and its
`minItems: 1`. Nulls are not hypothetical input: substituting an undefined
environment variable produces one (`configuration/data-model.md`), which is why
the env-substitutable properties declare the union.

The permissive reading, from the specification's SDK configuration document at
its newest release (v1.62.0): "Parse MUST differentiate between properties that
are missing and properties that are present but null"
(<https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/sdk.md#L212-L213>),
"If a property is present and the value is null, Create MUST use the
`nullBehavior`, or `defaultBehavior` if `nullBehavior` is not set" (same file,
[#L270-L271](https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/sdk.md#L270-L271)).
`views` declares `defaultBehavior: no views are registered`
(<https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.2.0/schema/meter_provider.yaml#L10-L18>),
which the compiled JSON encodes in the node description as "If omitted, no views
are registered", and it defines no `nullBehavior` — under this reading `views: ~`
is an omitted key. The third MUST, "If a property is required, and not present,
Create MUST return an error."
([#L272](https://github.com/open-telemetry/opentelemetry-specification/blob/v1.62.0/specification/configuration/sdk.md#L272)),
covers the required provider lists only, which both SDKs enforce.

What the fresh run shows: official implements the permissive reading. With a
valid `readers` list it emits no diagnostic at all for `views: ~`, initialization
succeeds and the counter is exported under its original name and value; its
output is identical to the same fixture with the key omitted. tbachert treats a
present null as a list that violates the node's `minItems: 1` and fails
initialization:
`[timestamp] otel.ERROR: Error during OpenTelemetry initialization: …
InvalidConfigurationException: The path "open_telemetry\0.meter_provider\0.views"
should have at least 1 element(s) defined.` (the path separators are NUL bytes)
— byte-identical to its message for `views: []`, while the fixture with the key
omitted builds the provider with no diagnostic, so the error is attributable to
the present null. That message states a minimum length for a value that is not a
list at all, which is not a helpful way to report a present-but-null property;
it is wording, and it is not treated here as a conformance gap.

`ConfigComponentListsTest::testMeterProviderWithNullViewsIsRejected` asserts
rejection (initialization fails, nothing exported). Whether a present null on a
non-required `array`-typed node must be rejected, or may fall back to its
`defaultBehavior`, is an interpretation of the data model's nullability encoding;
it is worth raising upstream as a question rather than as a bug report against
either SDK, and it is listed in the tracking table as such. The ten other tests
of the row pass on both SDKs.  
²⁵ **`id_generator` (1 test).** The node is not 1.2-only: it is absent from data
model 1.0's `tracer_provider` and appears there from 1.1. The configuration is
therefore rejected before the SDK is built (`unrecognized option
"id_generator" under "open_telemetry.tracer_provider"`). Counted with the
newer-data-model row of the tracking table.  

## Upstream tracking (official SDK failures, by root cause)

### `open-telemetry/sdk` — 104 failing spec tests

Grouped by the defect they measure. Of these, 12 are
errors raised before the SDK was built (all Prometheus) and 92 are assertion
failures.

| Failing group | Tests | Tracking |
|---|---:|---|
| Periodic `MetricReader` never repeats a collection: interval ignored, delta temporality and cumulative start timestamps unobservable, multi-collection pipeline behavior unobservable (12 `async`-group tests) | 12 | [#1884](https://github.com/open-telemetry/opentelemetry-php/issues/1884) (open) |
| Prometheus exporter: no provider for the `pull` meter-reader type (11 configuration tests), no env exporter factory for `prometheus` (1 env test) | 12 | not reported upstream (by decision) |
| Invalid environment values are not tolerated: an unrecognized sampler and an unrecognized protocol identifier abort initialization (2 tests), as do unparseable numeric values — an invalid `OTEL_TRACES_SAMPLER_ARG` in two settings and `OTEL_ATTRIBUTE_COUNT_LIMIT` (3 tests); a malformed entry in `OTEL_RESOURCE_ATTRIBUTES` discards the valid entries in the same list (1 test) | 6 | unrecognized enum values: [#2137](https://github.com/open-telemetry/opentelemetry-php/issues/2137) (open, no fix in progress); unparseable numeric values: [#2136](https://github.com/open-telemetry/opentelemetry-php/issues/2136) (open), with [PR #2144](https://github.com/open-telemetry/opentelemetry-php/pull/2144) open against it; the `OTEL_RESOURCE_ATTRIBUTES` list handling untracked |
| Configuration nodes absent from the implemented data model 1.0 are rejected by its schema — 1.2-only: `view_matching_mode/development` (6), `max_request_size`/`max_response_size` (7), `attribute_value_depth_limit` (3), `always_record` (2); where the 1.0 schema has no such node and data model 1.1 introduces it: `max_export_batch_size` under a periodic metric reader (2), `id_generator` (1), `event_to_span_event_bridge/development` (1). Only the metric placement of `max_export_batch_size` is newer: it is a 1.0 node of the batch log record and batch span processors, and those tests pass on both SDKs | 22 | newer data model targeted by [PR #2050](https://github.com/open-telemetry/opentelemetry-php/pull/2050) (draft, partially superseded by the merged [PR #2068](https://github.com/open-telemetry/opentelemetry-php/pull/2068)); the individual nodes untracked (including `max_response_size`; see footnote ²¹ for what its configurability difference does and does not amount to) |
| Cardinality limits parsed but not applied: no overflow series, no per-instrument-type limits | 9 | untracked |
| `jaeger_remote` sampler not implemented (5 env, 3 configuration) | 8 | untracked |
| `OTEL_ENTITIES` env detector not implemented (7 env, 1 configuration) | 8 | untracked |
| `logger_configurator` `minimum_severity` and `trace_based` parsed but not applied | 6 | untracked |
| Exemplars not captured; an invalid filter value falls back to no exemplars instead of `trace_based` | 4 | values fixed by the merged [PR #2057](https://github.com/open-telemetry/opentelemetry-php/pull/2057); the invalid `OTEL_METRICS_EXEMPLAR_FILTER` value not falling back to the default is reported as [#2137](https://github.com/open-telemetry/opentelemetry-php/issues/2137) (open); capturing exemplars is untracked |
| Default histogram aggregation not applied (env var ignored, `default_histogram_aggregation` inert, base2 defaults not produced) | 4 | untracked |
| `OTEL_METRIC_EXPORT_MAX_BATCH_SIZE` is not read at all: no entry for the variable, so the periodic metric reader exports every data point of a collection in one request (1 environment test, footnote ¹³) | 1 | not reported upstream |
| `ProbabilitySampler` emits no TraceID-randomness compatibility warning when the Trace random flag is unset, although the `TraceIdRatioBased`-as-child warning is emitted (1 configuration test, footnote ⁴) | 1 | untracked |
| Resource detectors in configuration mode: container detector, `service.instance.id` from the service detector, conflicting `schema_url` | 3 | untracked |
| View aggregation overrides ignored (base2 histogram from a view, incompatible aggregation not dropped) | 2 | untracked |
| Batch span / batch log record processors flush synchronously, so a full queue and its drop cannot be observed | 2 | untracked |
| `OTEL_LOG_LEVEL` in configuration mode: the configured level applies to component-creation diagnostics only, so an SDK-internal span-limit diagnostic survives `log_level: error` | 1 | [#2132](https://github.com/open-telemetry/opentelemetry-php/issues/2132) (open) for the static internal logger; [PR #2145](https://github.com/open-telemetry/opentelemetry-php/pull/2145) open against the metrics part of it |
| Accepted but unenforced limits: log record attribute count/length limits, and the default attribute value-depth limit (whose asserted value, 64, is itself specified only in data model 1.2) | 2 | untracked |
| An explicit `meter_provider.views: null` is accepted where the suite asserts rejection; the suite pins the strict reading of the model's nullability encoding (1 configuration test, footnote ²⁴) | 1 | no confirmed defect; to be raised upstream as a question about `null` on a non-required `array`-typed node, not reported upstream |
| **Total** | **104** | |

Caveats:

- 22 of the failures measure the *missing newer data model*, not a broken
  feature: those nodes are not part of the 1.0 schema the SDK implements, so the
  configuration is rejected before the feature can run. They are counted as
  failures because the suite describes the current configuration surface; they
  can flip to passing without any other SDK change once the newer model is
  implemented.
- 12 failures come from a single upstream defect (#1884) and land in several
  rows of the matrix (metric pipeline, temporality, collection interval). Each
  test is counted in exactly one cell.
- 1 failure measures a *reading* of the configuration model rather than a defect
  (footnote ²⁴): a present-but-null `views` has support in both the type-union
  encoding and the `defaultBehavior` MUST, so that row is listed as an open
  question about the data model and not as a gap attributed to either SDK.
- 🟨 cells are counted as failing in the run totals. They occur in the official
  columns only, and `--exclude-group async` turns them green because every test
  failing in them is an `async`-group test; what they measure is the official
  SDK's periodic reader (footnote ⁹), not a scheduling artifact. The marker is
  maintained by hand from the JUnit failure list plus the tests'
  `#[Group('async')]` attributes: `check-matrix.py` verifies per-cell pass/fail
  counts and env/config-file membership, not the marker.
- The `file_format "1.2" is newer than 1.0` notice is emitted by every
  configuration-file run. It is not the cause of the `OTEL_LOG_LEVEL` failure
  (footnote ²³): at `log_level: error` that notice is suppressed. It appears
  inside one captured failure message only as the *only* diagnostic in it, i.e.
  as evidence that no other warning was emitted. It is also the baseline the
  sampler-warning tests cancel with a same-configuration control (footnote ⁴),
  and it is only a log statement: it filters no configuration node, which probes
  confirmed for the 1.2 `probability/development` node it accompanies.
- "Untracked" items are genuine spec-scope gaps identified by this suite; they
  are not reported upstream yet.
- Timing-sensitive tests (collection intervals against async delays,
  `Retry-After` windows) flake under concurrent host load. Run one suite at a
  time; a single extra failure that disappears on a clean re-run is a flake, not
  a matrix change.

## Deliberate deviation pins

- `OTEL_RESOURCE_ATTRIBUTES` percent-decodes values but not keys in **both**
  SDKs, although a strict reading of the spec implies decoding both. Cross-SDK
  check (2026-09-17): Go, Java, Python and .NET also decode values only — only
  the JS SDK decodes keys. The suite therefore pins the de facto cross-language
  behavior (`EnvResourceTest::testResourceAttributesDecodeValuesButNotKeys`);
  a single-SDK "fix" would break parity with the other six implementations.
- `ConfigProbabilityThresholdPrecisionTest::testProbabilitySamplerThresholdPrecisionAppliesToSignificantDigits`
  pins a **recommendation**, not a requirement, so it is not a conformance
  claim. `trace/tracestate-probability-sampling.md:435` states that "OpenTelemetry
  SDKs are recommended to use 4 digits of precision by default", and the
  reference conversion whose precision-4 column supplies the asserted thresholds
  sits under the "Converting floating-point probability to threshold value"
  heading (`:375`), which the `Algorithms` preamble immediately above it opens
  with "The following examples are in Python3. They are intended as examples only
  for clarity, and not as a suggested implementation." (`:372-373`). The normative content is the
  rejection-threshold formula `Rejection_Threshold = (1 - Sampling_Probability) *
  2^56` (`:98-100`) and the encoding rules — hexadecimal, no leading `0x`,
  trailing zeros omitted, `th:0` for a zero threshold (`:457-470`) — and those
  are what the class's other three tests assert. Both SDKs here happen to
  implement 4-digit precision, so this test measures adherence to a
  recommendation: a conforming implementation that rounds the threshold
  differently would not be detected.
- `ConfigSamplingTest::testTraceIdRatioBasedSamplerSamplesOnlyAFractionOfSpans`
  asserts that a `trace_id_ratio_based` sampler configured at `ratio: 0.5`
  exports some but not all of 100 spans. That is an implementation-behaviour
  check, not a conformance assertion: `trace/sdk.md:520-521` says of this
  sampler "**WARNING:** The exact algorithm was never specified. This sampler is
  not defined so as to be compatible with any other SDK, therefore is considered
  unstable." The normative `TraceIdRatioBased` requirements — ignoring the parent
  `SampledFlag` (`trace/sdk.md:490`) and sampling everything a lower probability
  would sample (`:510-511`) — are asserted by
  `testTraceIdRatioBasedSamplerIgnoresParentSampledFlag` and
  `testTraceIdRatioBasedSamplerMonotonicAcrossRatios`. This test is also the
  only non-deterministic assertion in the sampling rows: it draws random
  TraceIDs, so its bounds are probabilistic rather than fixed.
