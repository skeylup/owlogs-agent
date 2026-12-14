# Changelog

All notable changes to `skeylup/owlogs-agent` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Auto-log: form validation failures (HTTP and Livewire) are logged as `validation.failed: <METHOD> <path>` (WARNING) with the failing field names, redacted messages and counters, and are never collapsed by dedup. Flags `auto_log.validation_failed` (false restores `http.rejected`) and `auto_log.validation_messages`, both `true` by default.
- Auto-log: `job.released_after_exception` (WARNING) and `job.timed_out` (ERROR) on Laravel versions that ship these events (`auto_log.job_released_after_exception`, `auto_log.job_timed_out`).
- Transport: a chunk refused with `413 Payload Too Large` is sent again in two halves (down to a single row) instead of being dropped.
- Transport: `Retry-After` (seconds or HTTP date) is honoured on `429` (the circuit re-arms after it, never later than `circuit.cooldown_s`) and on `5xx` retries (capped at 600 s); without it the existing backoff applies.
- Transport: rows the server accepted the batch without (`rejected` in the `202` body) are reported once in the local `single` log.

### Changed

- Transport: on `429`, the circuit reason is the server's `error` code when it sends one (e.g. `volume_rate_limit`), `quota_exhausted` otherwise.

- Boost skills: the `owlogs-agent` skill is split into a short `SKILL.md` and `references/` files (Measure, HasLogContext, per-layer rules), and no longer assumes the host app uses a given tenancy package or auth stack.

### Fixed

- Boost skills: documented `auto_log` defaults now match `config/owlogs.php` (Livewire calls on by default, cache hits / misses off, `OWLOGS_AUTO_EVENT_DISPATCH` instead of a non-existent key); the `owlogs-mcp` skill reads the exhausted status as `whoami` returns it.

## [1.0.25] - 2026-11-24

### Fixed

- Truncate `caller_file` (512), `caller_method` (255) and `route_name` (255) to the API limits so one oversized value no longer gets the whole batch rejected (422).

## [1.0.24] - 2026-09-29

### Fixed
- **`notification.failed` auto-log fataled on channels that report a non-array payload.** `NotificationFailed::$data` is channel-defined and untyped; the listener read it as `$event->data['message'] ?? ...`, so a channel passing a value object (e.g. `NotificationChannels\Expo\ExpoError`), an exception, or a string killed the listener with `Error: Cannot use object of type ... as array` — and, because listeners run inside `SendQueuedNotifications`, failed the queued notification job that was merely reporting a delivery failure. The payload is now unwrapped defensively (Throwable, `Arrayable`, `JsonSerializable`, plain object, string, array); when no usable message can be read, `error` is logged as `null` instead of a made-up value.
- `notification.sent` / `notification.failed` no longer assume the notifiable is an Eloquent model: on-demand notifications (`Notification::route()`) pass an `AnonymousNotifiable`, which has no `getKey()`. `notifiable_id` is now `null` for those instead of throwing.

## [1.0.23] - 2026-07-06

### Fixed
- **Silent buffered-log loss under ship-queue lag.** `transport.buffer.max_age_s` now defaults to `0` (disabled) instead of `60`. The old default was a drain-time guillotine measured from `logged_at`, but the nominal store→ship latency (`ship.debounce_ms` + queue wait + up to the 120s retry backoff) routinely exceeds 60s, so every drain silently discarded the oldest — usually the majority — of the batch whenever the ship queue fell even slightly behind. Storage is still bounded by the FIFO `max_rows` cap; a genuine post-outage backlog is still bounded by `retry_max_age_s` (recovery window only). Set `OWLOGS_BUFFER_MAX_AGE_S` explicitly only if you want a hard nominal cutoff sized above your worst-case ship latency.
- **`ShipBufferedLogsJob` lost the in-flight batch on transient failure.** Rows are drained into a local array and the job carries no payload, yet on a 5xx / timeout / network error the job was released for a retry without putting them back — so the retry re-drained only fresh rows and the failed batch was lost (contradicting the "at-least-once" docblock). The unsent chunks (failing + not-yet-attempted) are now appended back onto the store before release, so the retry reships them (bounded by the FIFO `max_rows` cap).
- Telescope's `ProcessPendingUpdates` (and any `Laravel\Telescope\` job) is now treated as an internal job and never auto-logged. It was dispatched during the agent's own `ShipBufferedLogsJob` terminating phase — after `handle()`'s suppression window had closed — which tagged that span with `job_class=ShipBufferedLogsJob` and mislabelled the whole parent trace (e.g. a scheduled `artisan` command appeared as `ShipBufferedLogsJob`). Apps running Telescope alongside the agent now keep correctly-titled traces.

### Added
- `owlogs.ignored_jobs` config — class-name prefixes whose job lifecycle auto-logs are dropped, extending the built-in internal-job set (`Skeylup\OwlogsAgent\`, `Illuminate\Queue\`, `Laravel\Telescope\`, ...) for third-party infrastructure jobs without patching the package.
- Laravel **8.65 → 13** support, PHP **8.1+**. Monolog 2/3 compatibility via two `RemoteHandler` variants picked at boot by `RemoteLogChannel`. Cross-version `Context` API wrapped in `Compat\ContextShim` (delegates to Laravel 11+ Context, falls back to a per-process polyfill on L8/L9/L10).
- `ContextShim` polyfill for older Laravel — same `addHidden / pushHidden / getHidden / allHidden / hydrated` surface, in-process store when Laravel's native facade is missing.
- `IdShim::ulid()` — `Str::ulid()` on L9+, falls back to `Str::random(26)` on L8.
- `owlogs:install` artisan command — guided installer: validates the workspace API key against the ingest endpoint, writes/updates the `OWLOGS_*` block in `.env` diff-aware, auto-detects the buffer store (redis when reachable, file otherwise), optionally emits test logs and finishes by running `owlogs:doctor`.
- `owlogs:doctor` artisan command — diagnoses every link of the shipping chain in one pass (API key, ingest endpoint, buffer store, cache debounce, queue connection, worker probe, ingest circuit, pending backlog). Exits non-zero only on failed checks, safe to wire into CI. `--reset-circuit` closes a tripped ingest circuit.
- `owlogs.redaction` config — central PII scrubbing for everything the agent captures (request input, log context/extra, Livewire call params, model-change attributes): `key_patterns` (case-insensitive key substrings, whole value masked) and `value_regexes` (PCRE applied to every captured string value), replacing the lists previously hardcoded in `AddLogContext`, `AutoLogger` and `OwlogsLivewireHook`.
- `owlogs.sampling` config — volume dials enforced before buffering: per-level keep probabilities (`OWLOGS_SAMPLE_*`) and per-URI-pattern trace sampling derived deterministically from the `trace_id` (a kept trace keeps all its rows, a dropped trace disappears entirely).
- `owlogs:emit-test-logs` artisan command — emits one log of every captured kind, tagged with a shared `test_run_id`, for sandbox / smoke-test scripts.
- Three new auto-log sources: `OWLOGS_AUTO_ROUTE_MATCHED` (on by default), `OWLOGS_AUTO_DB_TRANSACTION` (off), `OWLOGS_AUTO_LIVEWIRE_CALL` (off).

### Changed
- **Breadcrumb feature retired.** `Skeylup\OwlogsAgent\Breadcrumb` keeps its public API (`add / all / clear`) but every method is now a **no-op** — existing call sites compile without throwing. Auto-log lines tagged with the shared `trace_id` produce the same chronological narrative without the per-record payload duplication, and they cost less quota (one row per event vs. N decorations attached to every downstream row in the trace). Migration is best done call-site by call-site; until then existing `Breadcrumb::add()` lines silently no-op.

### Removed
- `breadcrumbs` is no longer populated on outgoing log rows (DB column is preserved for backwards-compat with the server schema). Server-side AI markdown export, MCP tool descriptions, embedding builders, and the workspace trace-detail UI no longer reference breadcrumbs.

## [1.0.9] - 2026-04-21

### Changed
- `RemoteHandler::buildRow()` no longer falls back to `auth()->id()` per log record. Resolving the guard + user provider on every record accumulated to dozens of redundant resolutions on busy requests. `user_id` is already populated once per request/job by `AddLogContext`, the `CommandStarting` listener, or the queue `Context::hydrated` listener — `buildRow` now reads it from context or emits `null`.

## [1.0.3] - 2026-04-19

### Fixed
- CLI (`CommandStarting`) context now populates `app_name`, `app_env`, `app_url`, `git_sha`, and (when authenticated) `user_id`, mirroring the HTTP middleware. Log rows emitted from artisan commands — and queue jobs chained from them — were previously missing the app identity, which broke per-environment filtering in the viewer.
- Queue `Context::hydrated` listener now defensively fills `app_name`, `app_env`, `app_url`, `git_sha` when absent from the dispatcher-serialized context (covers jobs dispatched from tinker, bare CLI, or external processes).

### Added
- `CommandFinished` listener that records `duration_ms` and a `command` measure, matching the per-request timing captured by `AddLogContext`.
- `AddLogContext::resolveGitSha()` is now a public static helper so the CLI + queue listeners can reuse the cached SHA resolution.

## [1.0.2] - 2026-04-19

### Fixed
- `RemoteHandler` now normalises `logged_at` to UTC before shipping. Apps running in a non-UTC timezone were sending local timestamps, which the server stored verbatim as `timestamp WITHOUT time zone` — the logs ended up offset by the TZ delta and fell outside the UI's default time window.

## [1.0.0] - 2026-04-19

### Added
- Initial public release.
- Automatic log context enrichment (`trace_id`, `span_id`, `origin`, user / tenant / route / timing).
- HTTP middleware, queue `Queue::before/after`, and `CommandStarting` listeners to propagate context across runtimes.
- `RemoteHandler` + `SendLogsJob` for async, buffered shipping to the Owlogs ingest endpoint.
- `Measure` helper and opt-in DB query tracking with N+1 detection.
- `Breadcrumb` helper and `HasLogContext` contract for model enrichment.
- Opt-in auto-logging for auth, job lifecycle, mail, cache, slow queries, migrations, scheduled tasks and model changes.
- Octane-safe flushing via a 1s tick plus shutdown / `Queue::after` fallbacks.
