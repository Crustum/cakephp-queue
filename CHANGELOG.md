# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0]

### Added

- Circuit breaker for downstream services: `CircuitBreaker` tracks attempts and failures in tumbling time buckets (separate state and counters cache configs, since Cake Cache has no per-key TTL) and trips at the configured failure-rate `threshold` once a window holds `min_requests` attempts; the consume-bus `CircuitBreakerMiddleware` then parks each delivery with a delayed re-push instead of executing it against a dead endpoint, and after `timeout` admits a single probe job (half-open) whose success closes the circuit and whose counted failure reopens it. Direct usage is available outside jobs (`isOpen()` / `isClosed()` / `isHalfOpen()` / `getState()` / `getStats()` / `reset()` / `forceOpen()` / `forceClose()` / `recordSuccess()` / `recordFailure()`), and any service string works without a config block (defaults apply). In sync mode a held job is acknowledged without running.
- Per-job breaker protection through the repeatable `#[UseCircuitBreakerAttribute]` attribute (`release:` / `window:` overrides, several services per job), resolved by a queue-level `CircuitBreakerMiddleware` that must be present on the queue; when an attribute and the queue-level middleware name the same service the job is gated once, and repeated attributes for one service collapse to the first declaration.
- Breaker outcome semantics read from the consume pipeline: `ACK` (or a result object with `ACK` status) records success, a thrown exception goes through the failure classifier and is then rethrown unchanged, `REQUEUE` with a recorded job exception classifies that exception, `REQUEUE` alone counts an attempt only, `REJECT` / already-acknowledged count nothing, and an unrecognized result counts as a failure; with the default strategy a probe ending in `REJECT` frees the probe slot without closing or reopening the circuit.
- Failure classification: `DefaultFailureClassifier` never counts HTTP `429` / `401` / `403` (rate limiting and auth failures are not outages) and counts everything else, reading the status duck-typed from response-carrying exceptions (Cake, Guzzle/PSR-7, Symfony too-many-requests) with the previous-exception chain walked; per-service classifiers plug in through the `failure_classifier` service key (container-resolved when a container is set). `HttpResponseException::throwIfFailed()` / `::fromResponse()` turn Cake Http Client responses into classifier-readable exceptions.
- Peak-hours thresholds: a second failure-rate threshold applies inside an inclusive hour window (`peak_hours_start` / `peak_hours_end`, 0–23, may cross midnight) via `ThresholdCalculator`.
- Recovery strategies: `SingleProbeStrategy` (default) holds the half-open slot in a Cake Lock probe slot with a TTL-emulated acquisition token, so an expired slot is taken over by one contender instead of wedging the circuit; a per-job `timeout` queue config raises the probe lock TTL to `timeout + 5`. `OldestJobProbeStrategy` elects the held job with the oldest dispatch time as the probe and sticks with it until it succeeds or fails for good (the election is dropped when the elected job fails for good, through `ClearFailedProbeCandidateListener`, and exposed as `probe_candidate` in `getStats()` / status output). Custom strategies implement `RecoveryStrategyInterface`, with `JobAwareRecoveryStrategyInterface` (per-job admission) and `ProbeAwareRecoveryStrategyInterface` (split probe finish) variants.
- Park budget and expiry across breaker holds: each park increments a budget seeded from the transport attempts already burned (no declared max attempts = one park, `0` = unlimited parks), and the first known expiry is forwarded as remaining seconds on later parks; past the budget or the deadline the job is rejected through the regular failed path instead of being parked again.
- Unique jobs across parks: `ParkAwareEnqueueClient` (connection name via `url.extensions.breaker_connection`) appends `RestoreParkedUniqueExtension` after unique-lock removal, so a parked unique delivery regains its unique entry for the whole park wait (`cqReleased` / legacy `breakerParked` markers); without the client the duplicate window during a park remains.
- Breaker events on every transition, with the breaker as subject and the service always in the payload: `Crustum/Queue.CircuitBreaker.opened` (typed `CircuitBreakerOpenedEvent` carrying `failure_rate` / `attempts` / `failures`), `.half_open`, and `.closed`, plus `.error` for internal breaker failures; listening, logging, and paging stay with host listeners.
- Console commands `bin/cake circuit_breaker status|check|reset|open|close` (status/check support `--json`): `check` validates the resolved cache and lock configs of every configured service (missing configs, null engines, too-short durations, File/Array counters as warnings) and the numeric service settings, exiting non-zero on error-level problems so it can gate deployments; naming an unconfigured service is an error exit in every command.
- `CircuitBreakerStatusService` read model (per-service stats plus recorded `state_history` — last 20 transitions within 24 hours, tracked by `StateHistoryTracker` — the agreed `enabled` flag, and a server timestamp), reusable from host controllers/dashboards; reading is side-effect free unless `advance` / `recordHistory` opt into poll semantics.
- Breaker configuration under `CrustumQueue.CircuitBreaker` in `config/crustum_queue.php`: `enabled` (env `CRUSTUM_QUEUE_CIRCUIT_BREAKER_ENABLED`), `default_*` values (threshold 50, timeout 60, min_requests 10, release 10, probe_lock_ttl 65, window 60), per-service overrides under `services` (including peak hours, failure classifier, recovery strategy, and per-service cache/counter/lock configs), and `cache.prefix` (env `CRUSTUM_QUEUE_CIRCUIT_BREAKER_CACHE_PREFIX`). The plugin self-registers the `circuit_breaker` state (+24h) and `circuit_breaker_counters` (+1h) File cache configs and the dedicated `crustum_circuit_breaker_lock` File lock config when undefined, never touching Cake's `default` lock; production counters need a shared atomic-increment engine. Cache failures are contained per phase (undecidable admission holds the job — and throws in sync mode — outcome-recording failures are logged and swallowed, an unreadable `enabled` flag falls back to config), and writing `false` to `{cache.prefix}:enabled` in the state store disables protection without a redeploy.
- Bus middleware track: queue-wide policies on the consume bus through the queue `consumeMiddleware` list, with conditions and resolvers over the envelope and job message (DTO class + `getDto()`, arguments, target, tags, metadata, stamps) instead of the job object. No custom `processor` is needed, worker and sync paths share the same list, and the track coexists with the per-job middleware track (configuring the same policy in both applies it twice). Built-ins in `Bus\Middleware`: `SkipMiddleware` (acknowledge without running; sync-safe), `ReleaseMiddleware` (delayed copy, current delivery acknowledged; throws in sync mode), `ActivationMiddleware` (runs a wrapped bus middleware only when its predicate returns strictly `true`), `FailOnExceptionMiddleware` (matching failures jump to the failed path at once through the shared fail-fast mark instead of burning retries), `ThrottlesExceptionsMiddleware` (cross-message failure counting; success clears, delete-fast rejects without a delayed copy, fail-fast goes to the failed path, otherwise the job is released with a backoff given in seconds — unlike the per-job class's minutes), `RateLimitedMiddleware` (per-instance named limit resolvers returning `Limit` / `Unlimited` / lists, with release-or-drop policy and a resolver registry separate from the per-job `RateLimiter` registry), and `WithoutOverlappingMiddleware` (execution-time mutex on Cake Lock, contention releases or drops). Entries run in list order, so ordering decides what spends limiter hits and which policy sees a failure.
- `JobReleaser` as the single delayed re-push core shared by the bus middleware, the circuit breaker, and the per-job `ReleasesJobsTrait`: a released copy preserves method, data, DTO class, tags, metadata, stamps, and remaining expiry, frees the unique entry before re-push, and throws when the released copy is skipped as a duplicate unique job instead of acknowledging a copy that was never accepted.
- `RetryDelayAwareInterface`: exceptions can request their own retry delay in seconds, which wins over configured backoff in both throttle tracks; `HttpResponseException` implements it from the `Retry-After` header (seconds and HTTP-date forms, clamped to 30 days), so rate-limited jobs park with the server delay instead of burning attempts.
- Sync mode rebuilt on the consume bus: `SyncJobRunner` now runs through `BusFactory::consumeBus()` with the same `consumeMiddleware` list and `processor` config as a worker (the configured processor must implement `Interop\Queue\Processor`; instances are refused with a pointer to container registration). Dispatch options (`delay` / `expires` / `priority` / `dtoClass` / `stamps`), the queue config, and a missing `uniqueCache` are validated before `pushed` and before execution — including rejecting a `stamps` key inside metadata — and registered `stampTypes` reach middleware and job in sync mode like async. Unique jobs are claimed with `Cache::add()` under a random owner token before `pushed`; a duplicate returns silently without executing and without a `pushed` event, and the claim is released in `finally` only while the token is still ours. A throwing `pushed` listener prevents sync execution (async the job is already queued), a non-unique job dispatching itself from `execute()` recurses immediately, and `dispatchLater($data, 0)` is sync-eligible like a plain dispatch.
- Sync eligibility is now recorded on the pending event instead of signalled by an exception: `SyncDispatchListener` writes the resolved decision to the event (priority 999) and `DispatchableTrait` acts on it after the pending dispatch completes, so every pending listener runs, a listener mutating the payload/options/`sync` flag cannot change eligibility (the trait's data snapshot is authoritative in both modes), and `stopPropagation()` before the decision listener opts the dispatch out of sync. The listener is also attached lazily on trait dispatch, so enabling sync at runtime after bootstrap takes effect; a direct `QueueManager::push()` after a runtime enable stays async until a trait dispatch attaches it.
- Configured `Queue.listener` classes in sync mode keep the full Cake `implementedEvents()` forms (method-name strings, `callable`/`priority` configs, Closures and array callables, string priorities like `'high'`) and are validated unconditionally against a fresh `EventManager` before `pushed` and execution — even for processors exposing no event manager — with malformed entries rejected as an `InvalidArgumentException` naming the listener (original throwable preserved as previous); handlers observe `sync => true` through floor-priority marking (`SyncMarkingListener` / `SyncConfiguredListener`), nested dispatches on a shared manager reuse the attached listener, and listeners attached during a run are detached afterwards.
- Dispatch metadata now also records `_dispatchedAt` and the job `timeout` (when configured) alongside `_uniqueId`; `_dispatchedAt` feeds the oldest-job probe election, and `JobDispatchEmitters::emitPending()` returns the dispatched pending event (`DefaultJobDispatchEmitter::emitPendingEvent()`).
- DebugBar panel timeline rows: `QueuePanel::timelineEvents()` exposes one waterfall row per job group (started timestamp, duration, callsite source), and the panel records `started` stamps with `running` / `waiting` statuses alongside the existing ones.
- `MiddlewareProcessor` is now a direct `Interop\Queue\Processor` implementation on Cake Queue's `JobExecutionTrait` `runJob()` flow: the job resolves once, `Processor.message.seen` fires before target resolution (listeners may rewrite the payload), unresolvable callables reject, thrown exceptions requeue with the throwable recorded as `jobException`, and `null` / `ACK` succeed while `REJECT` and non-protocol returns reject.
- `CallbackProcessor` is likewise a direct `Interop\Queue\Processor` implementation (no longer a vendor subclass): `seen` fires before target resolution with the parsed body refreshed, an explicit `Result` REJECT is recognised as rejection, logging failures are contained through a safe logger, a throwing `callbackSerializer()` getter is logged and degraded to the default, and malformed packed callbacks are skipped individually instead of failing the job.

### Changed

- `SyncModeResolver` resolution order is now delay → global off → job suppress → allow-list miss → sync, so a throwing `suppressSync()` cannot break async dispatch while sync is toggled off; `syncOnly` also accepts a single class-string and entries match with leading `\` trimmed, a negative `int` delay stays sync-eligible, and a non-`int` delay stays async so downstream validation can reject it.
- `DispatchableTrait` ignores a call-site `sync` override (the trait owns the flag and sets it only for the sync pushed event), ignores an empty/non-string `dtoClass` override instead of recording it, and emits no `pushed` event when the async push result reports a skipped duplicate.
- `JobDispatchEmitters` holds any throwable from the plugin pending/pushed dispatch while the application emitter runs, then rethrows the first one (previously only the sync control-flow exception was held, and only for pending).
- `FailOnException` (per-job and bus) validates exception lists at wiring time: empty lists and non-`Throwable` entries throw `InvalidArgumentException`; callback and mark failures are logged and contained so the original exception outcome is preserved. `FailFastMarker::mark()` is the shared fail-fast mark (attempts jumped to the job max attempts); `FailOnException::failFast()` is gone.
- `ThrottlesExceptions` (per-job) shares its policy (when/report gates, delete-fast/fail-fast predicates, key derivation) with the bus track through `ThrottlesPolicyTrait`, and predicate, reporting, marking, backoff, and success-clear failures can no longer mask the job outcome (a failing counter clear keeps the successful result). The bus variant diverges from legacy where the bus shape requires it: `REJECT` neither clears nor hits the counter, and class-derived keys use the target class-string rather than the resolved instance.
- Deferral in the per-job track goes through `JobReleaser` (see Added), so released copies keep identity, stamps, and remaining expiry instead of a bare `QueueManager::push()` requeue; deferral in sync mode still throws.
- `RateLimiter` clones limits before key mutation so shared limit instances cannot share a key, and duplicate keys receive suffixed fallback keys until distinct.
- `QueuePlugin` enables console by default (registering the `circuit_breaker` commands), captures the application container in its `services()` hook (deterministic regardless of bootstrap order, with the `Application.buildContainer` listener as fallback), registers the circuit-breaker cache/lock configs and the failed-probe listener at bootstrap, and merges only the `CircuitBreaker` defaults when an application config defines `CrustumQueue` without that key — app-defined cache/lock configs keep precedence.
- Existing limiter keys are not migrated on upgrade: `ConcurrencyLimiter` slots move from `$name.$i` to `$name:$i`, and `RateLimited` counter keys become length-prefixed (`md5(strlen(name) . ':' . name . key)`), so in-flight slots and counters reset.

### Removed

- `SyncDispatchHandledException` is deleted: the sync decision travels on the pending event (see Added) and application code never sees a sync control-flow exception.
- `FailOnException::failFast()` (public static) is removed in favour of `Job\FailFastMarker::mark()`; `MiddlewareProcessor` and `CallbackProcessor` no longer extend Cake Queue's vendor `Queue\Processor` — they implement `Interop\Queue\Processor` directly, so code relying on the vendor base type or inherited vendor helpers must migrate.

### Fixed

- `RateLimiter::hit()` refreshes an expired window timer still present in cache (when the cache duration outlives the decay), so fresh hits start a new window instead of inheriting the stale expiry.
- `RateLimited` counter keys are length-prefixed, so name/key splits such as `sendin`+`gemails` vs `sending`+`emails` can no longer collide into one counter.
- `MiddlewareProcessor::processMessage()` maps non-string, non-object job returns to `REJECT` instead of letting them escape as a return-type failure.
- `QueuePlugin` listener de-duplication unwraps closure-bound listeners (`getClosureThis()`) as well as array callables, so first-class-callable subscribers (sync and worker recorder) are no longer registered twice on repeated bootstrap calls.

## [1.4.2]

### Removed

- `CommandMessage` is now a marker interface: `payload()` / `fromPayload()` are gone. Commands are plain DTOs (constructor + readonly props); hydration goes through `DtoManager` / `Message::getDto()`. Existing `payload()` / `fromPayload()` methods on commands are dead code — safe to delete. Optional core hooks still apply when needed: `JsonSerializable` for serialization, static `createFromArray(array, bool)` for hydration.

## [1.4.0]

### Added

- DTO / object dispatch: `DispatchableInterface::dispatch(array|object)` serializes via `Cake\Queue\Dto\DtoManager`, records `dtoClass`; jobs restore with `Message::getDto(Expected::class)`
- Envelope in metadata: tags and `_uniqueId` travel in message `metadata`, never inside job data; generated before produce
- `CommandBus` passes command objects through to the handler job (no array cutting)
- `SyncJobRunner` carries `dtoClass` + `metadata`; event payload is `{id, job, body{class,args}, metadata, dtoClass?}`
- `TaggableInterface::createTags(array|object)`

### Changed

- Requires `cakephp/queue: 3.x-dev` (DTO + metadata body schema)

## [1.3.0]

### Added

- Job middleware pipeline: `Contract\MiddlewareInterface` / `MiddlewareAwareInterface`, shared `MiddlewareRunner` core, `Processor\MiddlewareProcessor` (via the `processor` queue config key) + `RunsMiddlewareTrait`, `Job\MiddlewareJob` base class
- Built-in middleware: `Middleware\Skip`, `Release` (+ `ReleasesJobsTrait`), `FailOnException`, `ThrottlesExceptions`, `WithoutOverlapping` (Cake Lock), `RateLimited`
- `Limiter\RateLimiter` with named limiters (`setLimiter` / `getLimiter` / `hasLimiter`), `Limiter\Limit` / `GlobalLimit` / `Unlimited` definitions, `ConcurrencyLimiter` (+ builder), I18n-backed `Limiter\Time`
- `Processor\CallbackProcessor`: return-is-data lifecycle, `then` / `catch` payload callbacks, duck-typed `failed()` hook; pluggable `Contract\CallbackSerializerInterface` (`HasCallbackSerializer`, `Processor\QueuedCallback`, default `SerializableClosureSerializer`)
- `laravel/serializable-closure` as composer `suggest` (callback packing only)

## [1.2.0]

### Added

- `CommandBus` + `CommandMessage` + `#[Handles]` — dispatch typed command DTOs to handler jobs; `map()` manual registration and `#[Handles]` attribute-driven discovery via `AttributeResolver`


## [1.1.0]

### Added

- Sync mode: `CrustumQueue.sync` / `CRUSTUM_QUEUE_SYNC`, optional `syncOnly` allow-list, `SyncSuppressibleInterface` (no call-site `$overrides['sync']`; listener attached only when sync is on)
- `SyncDispatchListener` + `SyncDispatchHandledException` (internal) + `SyncJobRunner` (Cake Queue `Processor`, DI via `ContainerRegistry`)
- `Event\JobDataMutators` — mutate job data after tags/`_uniqueId` and before pending emit + push (e.g. inject `speculum_uuid`)

## [1.0.0]

Initial release of `crustum/queue` (`Crustum\Queue`).

### Added

- `Job\DispatchableInterface` / `Job\DispatchableTrait`
- `Job\ConfigurableInterface`
- `Job\TaggableInterface`
- `Event\EventDispatcher`, `JobPendingEvent`, `JobPushedEvent`
- `Event\JobDispatchEmitterInterface`, `DefaultJobDispatchEmitter`, `JobDispatchEmitters`
- `QueuePlugin` bootstrap
