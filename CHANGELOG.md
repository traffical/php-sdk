# Changelog

All notable changes to the Traffical PHP SDK are documented here. This project
adheres to [Semantic Versioning](https://semver.org/). Pre-1.0, breaking changes
land in minor releases.

## [0.2.4] - 2027-01-01

### Fixed

- **Exposures of a second experiment in the same layer are no longer dropped as
  duplicates.** Exposure events were deduplicated by unit, layer and allocation
  name. When the next experiment in a layer also had an allocation named
  "Control", for example, its exposures looked like repeats and were not sent for
  up to 30 minutes (`exposureSessionTtlMs`). The key now has the policy instead of
  the layer. This affected clients that live longer than one request, such as
  queue workers. An unchanged allocation is still reported once per session.

## [0.2.3] - 2027-01-01

### Fixed

- **Control-group decisions are no longer dropped as duplicates.** Decision
  events were deduplicated by unit and assigned values. When an experiment
  started under a running client, or a unit became eligible for one, a control
  unit got the values it had before, so its new decision was not sent for up to
  an hour. The key now also contains the policy, allocation and own unit of each
  requested layer. This affected clients that live longer than one request, such
  as queue workers. An unchanged outcome is still reported once per hour.
  Policies that decide with a probability send more decision events than before:
  each new probability or logged context is a decision of its own.
- **Values without a JSON form no longer cost the whole event batch or resolve
  request.** NaN, INF, invalid UTF-8 or an object that fails to serialize is sent
  as `null` or repaired, and the rest is kept. In server mode, contexts with such
  a value shared one cache key, so a unit could get the assignments of another
  one.
- **The API key no longer ends up in the log.** An HTTP library can refuse a key
  with a line break and repeat it in its message. The log now shows `[API key]`.
  If you use Guzzle and your key was read from a file, check your logs for lines
  that contain "is not valid header value".
- **A large dynamic allocation count no longer exhausts the memory.** A count
  above 10,000 skips the policy.

### Changed

- **Malformed config bundles are rejected as a whole**, per the host-safety rules
  of sdk-spec 0.10.0 (S11). Bucket counts and ranges out of bounds used to be
  converted to other numbers, which moves units between allocations. The check
  now also covers `localConfig`, cached bundles and custom config sources. The
  client keeps the last good bundle, or uses your defaults, and logs a warning.
  Valid bundles resolve as before.
- **Errors in the cache, transport, assignment logger or PSR-3 logger no longer
  reach your application.** They are logged. If your code relied on an exception
  from an assignment logger, look for it in the log.
- If the server sends `X-Suggested-Refresh-Ms`, it sets the TTL of the cached
  config, from 1 second to 24 hours.
- A bucket range that ends right before it starts is accepted as empty. A policy
  at 0% rollout is served that way.
- Advances the `tests/sdk-spec` submodule to v0.10.0 and enforces its
  `hostile_bundles` conformance vectors.

## [0.2.2] - 2026-09-12

### Fixed

- **Condition fields resolve the literal key before the dotted path.**
  `condition.field` now matches an own property whose name contains dots
  (`"url.pathname"`) before falling back to nested traversal, per sdk-spec 0.9.0.
  Flat keys injected by plugins previously never matched. The context-logging
  allow-list uses the same lookup, so dotted allowed fields capture nested values.
  Advances the `tests/sdk-spec` submodule to v0.9.0 and enforces its
  `conditions_flat_dotted_key` conformance vector.

## [0.2.1] - 2026-07-27

### Fixed

- **Contextual coefficients resolve by allocation `key`, not display `name`.**
  `BundleContextualModel::$coefficients` is keyed by the stable allocation
  `key` — the value written to the warehouse `allocation_name` column — but
  scoring looked it up by `$alloc->name`. Where the two differ ("Treatment A"
  vs "treatment-a") the lookup missed, that arm scored
  `defaultAllocationScore`, and the trained model silently degraded toward a
  uniform softmax: nothing errored, the policy kept serving, and the model
  still reported as trained. Where *every* allocation's name differed, all arms
  missed equally and the distribution was exactly uniform — an inert bandit
  with no signal anywhere. Resolution is now `key ?? name`, so bundles produced
  before `key` existed are unaffected.

### Changed

- sdk-spec submodule advanced to **v0.8.0**, which declares
  `BundleAllocation.key` / `BundlePolicy.key` and adds the
  `contextual_key_differs` conformance vector this release is verified against.
- The conformance harness skips a listed vector the pinned spec does not carry
  (`Fixtures::has()`), so a vector can be listed before the submodule advances
  instead of erroring on a missing file.

## [0.2.0] - 2026-07-14

Drift-remediation release aligning the PHP SDK with the 0.7.0 Traffical SDK
spec + design contract. **Breaking** — this is a pre-1.0 minor with intentional
API and behavior changes (PHP breaks directly; only JS keeps deprecated
aliases).

### Breaking

- **Teardown:** `Client::destroy()` is replaced by the single verb
  `Client::close()`, which awaits a final event flush.
- **`track()` options bag:** `track(string $event, ?array $properties, ?TrackOptions $options)`
  replaces the positional `$decisionId` / `$unitKey` trailing args.
  `TrackOptions` carries `decisionId`, `unitKey`, `value`, `values`, and
  `eventTimestamp`.
- **Option renames:** `eventBatchSize` → `batchSize`. New canonical `*Ms`
  options: `flushIntervalMs`, `configTimeoutMs`, `eventsTimeoutMs`,
  `resolveTimeoutMs`, plus `deduplicateExposures` / `exposureSessionTtlMs`.

### Behavior (cross-SDK conformance)

- **S1** — an empty/whitespace-only layer `unitKey` override is rejected at parse
  and skips the layer (`bucket -1`, defaults, no exposure, no `unitKey`/
  `unitKeyValue`); never falls back to the project unit key.
- **S2** — numeric unit-key / entity / categorical values are stringified with a
  single canonical ECMAScript `Number::toString` rule so every SDK computes the
  same bucket (replaces the precision-14 cast).
- **S3 / S5** — condition relational operators require a numeric context value
  *and* a numeric threshold (no numeric-string coercion); an omitted threshold
  never matches. Array `.length` is supported in dot-notation lookups.
- **S4** — `trackExposure()` emits exactly one exposure event carrying only
  newly-exposed, non-`attributionOnly` layers with narrowed assignments; session
  dedup is on by default (bounded LRU + TTL).
- **S7** — contextual `modelVersion` sources `generatedAt ?? modelVersion`; the
  `policy.stateVersion` fallback is dropped (omit rather than emit a wrong
  label).
- **S8** — malformed bundles (missing `hashing`, empty `unitKey`, `bucketCount
  < 1`) are rejected at parse and the SDK fails open to the last-good bundle /
  `localConfig` / caller defaults; `decide()` / `getParams()` never crash.

### Events

- Empty `assignments` / `context` / `properties` / `values` serialize as `{}`
  (object), not `[]`.
- `latencyMs` serializes as an integer.
- `id` / `sdkName` / `sdkVersion` are omitted when null.
- Requires a 64-bit PHP build (runtime assertion in the assignment hash).

### Tooling

- Conformance wired against the full 0.7.0 vector set, plus event-payload
  validation against `events.schema.json` (`events_conformance.json`,
  `exposure_shape.json`).
- Added a stale-pin CI gate that fails when the pinned spec is behind the latest
  spec tag.

## [0.1.0]

- Initial PHP SDK: pure-PHP resolution engine, bundle + server evaluation modes,
  BYO warehouse-native assignment logging, plugin system, PSR-18/17/16/3/20
  seams, and conformance against the SDK spec vectors.
