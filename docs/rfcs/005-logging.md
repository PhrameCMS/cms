# PhrameCMS — RFC 005: Structured Operational Logging & Diagnostics (`phramecms/logging`)

> **Historical Record:** This RFC was implemented across `phramecms/logging` (`v0.3.0`), `phramecms/core` (`v0.3.1`), `phramecms/user` (`v0.3.2`), and the `v0.3.1` official module wave, and is retained as an architectural decision record. For current contracts, APIs, and usage, treat [`PhrameCMS/logging`](https://github.com/PhrameCMS/logging), [`PhrameCMS/core`](https://github.com/PhrameCMS/core), and [`PhrameCMS/docs`](https://github.com/PhrameCMS/docs) as the authoritative source of truth.

- **Status**: Implemented
- **Target Package(s)**: `phramecms/core` (Wave 0 contracts), `phramecms/logging` (`PhrameCms\Logging\`, Wave 1), plus instrumentation and integration in `phramecms/database`, `phramecms/routing`, `phramecms/user`, `phramecms/config`, `phramecms/entity`, `phramecms/api`, `phramecms/mcp`, `phramecms/cli`, `phramecms/admin`, `phramecms/cms`, and `phramecms/skeleton`
- **Tracking Issue**: [`PhrameCMS/cms#27`](https://github.com/PhrameCMS/cms/issues/27)
- **Implemented In**: [`PhrameCMS/logging`](https://github.com/PhrameCMS/logging) (`v0.3.0`), [`PhrameCMS/core`](https://github.com/PhrameCMS/core) (`v0.3.1`), [`PhrameCMS/routing`](https://github.com/PhrameCMS/routing) (`v0.3.1`), [`PhrameCMS/database`](https://github.com/PhrameCMS/database) (`v0.3.1`), [`PhrameCMS/config`](https://github.com/PhrameCMS/config) (`v0.3.1`), [`PhrameCMS/user`](https://github.com/PhrameCMS/user) (`v0.3.2`), [`PhrameCMS/entity`](https://github.com/PhrameCMS/entity) (`v0.3.1`), [`PhrameCMS/api`](https://github.com/PhrameCMS/api) (`v0.3.1`), [`PhrameCMS/mcp`](https://github.com/PhrameCMS/mcp) (`v0.3.1`), [`PhrameCMS/cli`](https://github.com/PhrameCMS/cli) (`v0.3.1`), [`PhrameCMS/admin`](https://github.com/PhrameCMS/admin) (`v0.3.1`), [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms), [`PhrameCMS/skeleton`](https://github.com/PhrameCMS/skeleton), and [`PhrameCMS/docs`](https://github.com/PhrameCMS/docs)

This RFC specifies the architecture, PHP 8.5 contracts, Monolog v3 pipeline, two-layer bootstrap/CMS configuration model, mandatory secret-redaction and security threat model, cross-module instrumentation standards, queryable multi-surface diagnostics (`log.list`, CLI, MCP, Admin UI), and implementation wave plan for **Structured Operational Logging & Diagnostics** in PhrameCMS via a dedicated Wave-1 module, **`phramecms/logging`**.

---

## 1. Goals & Non-Goals

### 1.1 Why Operational Logging Is Separate from `AuditLoggerInterface`

PhrameCMS already ships a dedicated **Audit Trail** (`PhrameCms\Core\Contract\AuditLoggerInterface`, `AuditRecord`, and `PhrameCms\User\Audit\DatabaseAuditLogger`) that records an immutable, actor-attributed compliance log of every `OperationBus` execution (actor ID/type, `on_behalf_of`, operation name, target, before/after state hashes, `dry_run`, `correlation_id`).

However, **operational/diagnostic logging** is a fundamentally different concern that currently has no runtime implementation or PSR-3 binding in PhrameCMS:

1. **Compliance vs. Diagnostics**: Mixing high-volume runtime warnings, unhandled exception stack traces, slow SQL warnings, and PHP deprecations into `phrame_audit_log` degrades audit queryability, inflates compliance tables, and blurs the boundary between *who mutated state* and *what failed operationally*.
2. **Silent Failures Today**: `Routing\HttpKernel::handle()` catches unhandled `Throwable` instances and converts them into RFC 9457 Problem Details without logging the underlying exception; `OperationBus`, `Database`, `User` authentication, `Mcp`, and `Cli` have no standard PSR-3 channel to emit structured diagnostics.
3. **Shared Correlation Without Shared Storage**: Keeping operational logging in its own pipeline while automatically attaching the exact same `correlation_id` already propagated by `HttpKernel` (`X-Correlation-Id`) and `ExecutionContext::$correlationId` lets both humans and AI agents join any `AuditRecord` directly to the runtime logs emitted during that request or operation.

### 1.2 Architectural Influences from Established CMS Platforms

RFC 005 deliberately combines proven patterns from mature PHP and headless CMS ecosystems while avoiding their known pitfalls:

- **From Drupal**: PSR-3 everywhere, named subsystem channels via `LoggerChannelFactoryInterface`, DI-tagged pluggable backends, and an Admin UI log viewer for local development and small sites — while **explicitly avoiding** Drupal's `dblog`-by-default production write-amplification footgun and legacy `%`/`@` placeholder syntax.
- **From Symfony (Sulu, Sylius) & Craft CMS**: **Monolog v3** as the battle-tested engine inside `phramecms/logging`, processor pipelines for automatic context enrichment and secret redaction, canonical formatters, transport/SAPI tagging (`http`, `mcp`, `cli`), and optional **`FingersCrossedHandler`** request-scoped debug buffering.
- **From TYPO3**: Per-channel minimum severity overrides (e.g., `entity: debug` while keeping `default: info`) without mutable global arrays.
- **From Directus & Strapi**: Cloud-native, structured JSON Lines streaming to `stderr`, strict separation between compliance Audit Logs and runtime System Logs, and an in-app queryable log explorer.
- **PhrameCMS AI-First Ergonomics**: Read-only, RBAC-gated, guaranteed-redacted log inspection exposed via `OperationBus` (`log.list`), CLI (`log:list`, `log:tail`), MCP (`log_list` tool + `phrame://logs/recent` resource), and Admin UI (`/admin/logs`), with `stdout` strictly prohibited so `bin/phrame-mcp` JSON-RPC framing can never be corrupted.

### 1.3 Goals

- **Minimal PSR-3 core logging contracts (Wave 0)**: Add `"psr/log": "^3.0"` (a pure PSR interface package, zero concrete runtime dependencies) to `phramecms/core`, introduce `LoggerChannelFactoryInterface`, `LogContextStoreInterface`, `AmbientLogContextStore`, and `NullLoggerChannelFactory`, and register default `NullLogger` / `NullLoggerChannelFactory` / `AmbientLogContextStore` bindings in `Kernel` so any official or custom module can inject PSR-3 logging with zero coupling to `phramecms/logging`.
- **Monolog v3-backed official module (`phramecms/logging`, Wave 1)**: Implement `MonologChannelFactory`, mandatory last-stage `SecretRedactionProcessor`, `AmbientContextProcessor`, canonical OTel-aligned JSONL formatting, built-in sinks (`stderr`, rotating JSONL `file`, `syslog`, opt-in capped `db` ring-buffer with re-entrancy/failure circuit breaker, optional `fingers_crossed` wrapper), PHP error/exception/shutdown handler, and DI extension tags (`phrame.log_handler`, `phrame.log_processor`).
- **Two-layer configuration lifecycle**: Environment/bootstrap (`AppConfig` / `.env`) owns base sink destinations, fallback behavior, and hard caps so logging works *before* `DatabaseModule` and `ConfigModule` boot; optional `phramecms/config` (`logging.settings`) layers portable runtime overrides (per-channel levels, slow-query threshold, DB retention) once booted.
- **Safe, practical `skeleton` default (`stderr,file`)**: Stream to `stderr` (Docker/K8s/MCP-safe) AND write daily rotating JSONL files to `var/log/` (zero SQLite lock contention, persistent across local runs, immediately queryable by CLI/MCP/Admin UI), with 1-env-var switching (`PHRAME_LOG_SINKS=stderr`) for read-only production containers and opt-in `db` sink for SQL-indexed querying.
- **Standardized cross-module instrumentation**: Define canonical channels and concrete log points across `core`, `routing`, `database`, `config`, `user`, `entity`, `api`, `mcp`, `cli`, `admin`, and `php`.
- **Queryable multi-surface diagnostics**: Provide `LogReaderInterface` (`JsonlFileLogReader`, `DatabaseLogReader`, `NullLogReader`), RBAC-gated `log.list` & `log.prune` Operations, CLI commands, MCP tool/resource, and Admin UI `/admin/logs` with `correlation_id` cross-links to `/admin/audit`.

### 1.4 Non-Goals

- **Replacing or modifying `AuditLoggerInterface`**: `AuditRecord` and `DatabaseAuditLogger` remain untouched as the immutable governance audit trail.
- **Writing operational logs to `stdout`**: `stdout` is strictly forbidden as a sink target because `bin/phrame-mcp` uses `stdout` exclusively for JSON-RPC frames and `bin/phrame --json` emits machine-readable command payloads to `stdout`.
- **Bundling third-party observability SDKs**: Sentry, Datadog, Loki, OpenTelemetry, or Slack adapters are not required dependencies of `phramecms/logging`; projects plug in any Monolog handler via the `phrame.log_handler` DI tag.
- **Full distributed tracing or metrics collection**: Spans, histograms, and OpenTelemetry Collector exporters are out of scope for v1; canonical JSON fields (`timestamp`, `level`, `channel`, `correlation_id`, etc.) are aligned so a future OTel bridge maps cleanly.
- **Exposing logs on unauthenticated public REST endpoints**: Log querying is strictly authenticated and RBAC-gated (`log.read`) via `OperationBus` (CLI, MCP, Admin UI).
- **Zero PHP source code in `phramecms/cms`**: `phramecms/cms` remains a pure Composer metapackage (`"type": "metapackage"`).

---

## 2. Dependency Graph & Wave 0 Core Contracts (`phramecms/core`)

### 2.1 Dependency Wave Position

`phramecms/core` remains in **Wave 0** and adds only `"psr/log": "^3.0"` (pure PSR-3 interface/null-logger package, zero concrete logging engine dependencies). `phramecms/logging` sits in **Wave 1** alongside `database`, `config`, `routing`, and `theme`, with optional `class_exists(...)` integration hooks for sibling modules:

```mermaid
flowchart LR
    subgraph W0["Wave 0 — Micro-Kernel"]
        core["phramecms/core\n(PSR-3 LoggerInterface, LoggerChannelFactoryInterface,\nLogContextStoreInterface, NullLoggerChannelFactory)"]
    end

    subgraph W1["Wave 1 — Foundation"]
        logging["phramecms/logging\n(Monolog v3, Sinks, Redaction, PhpErrorHandler,\nLogReaderInterface, log.list / log.prune)"]
        database["phramecms/database\n(Slow-query & error logging)"]
        config["phramecms/config\n(Optional logging.settings)"]
        routing["phramecms/routing\n(HttpKernel log scope & 5xx logging)"]
    end

    subgraph W2["Wave 2 — Domain"]
        user["phramecms/user\n(Auth/token/rate-limit logging)"]
        entity["phramecms/entity"]
    end

    subgraph W3["Wave 3 — Delivery & UX"]
        cli["phramecms/cli\n(log:list, log:tail, log:prune)"]
        mcp["phramecms/mcp\n(log_list tool, phrame://logs/recent)"]
        admin["phramecms/admin\n(/admin/logs, log.read / log.admin)"]
    end

    core --> logging
    core --> database
    core --> config
    core --> routing
    core --> user
    core --> entity
    database -. optional db sink .-> logging
    config -. optional logging.settings .-> logging
    routing -. optional admin routes .-> logging
    cli -. optional commands .-> logging
    mcp -. optional resource .-> logging
    admin -. optional UI & menu .-> logging
```

### 2.2 `LoggerChannelFactoryInterface` (`phramecms/core`)

Every official and third-party module requests a named PSR-3 channel from `LoggerChannelFactoryInterface` (or injects `Psr\Log\LoggerInterface` for the default `'app'` channel):

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;

interface LoggerChannelFactoryInterface
{
    public const string DEFAULT_CHANNEL = 'app';
    public const string CHANNEL_NAME_PATTERN = '/\A[a-z][a-z0-9_.-]{0,63}\z/';

    /**
     * Returns a PSR-3 logger bound to the given subsystem channel name.
     *
     * Implementations MUST cache and reuse channel instances by name so
     * repeated lookups incur zero allocation overhead.
     *
     * @throws InvalidArgumentException If $channel does not match CHANNEL_NAME_PATTERN
     */
    public function channel(string $channel): LoggerInterface;
}
```

`NullLoggerChannelFactory` ships in `PhrameCms\Core\Logging\NullLoggerChannelFactory`, validates `$channel` against `CHANNEL_NAME_PATTERN` (so invalid channel names fail fast even in unit tests without `phramecms/logging`), and returns a shared `Psr\Log\NullLogger` instance.

### 2.3 `LogContextStoreInterface` (`phramecms/core`)

To avoid threading `correlation_id`, `transport`, `actor_id`, `actor_type`, and `operation` through every service signature — while remaining 100% safe in long-running CLI/MCP processes and nested `OperationBus` invocations — `phramecms/core` defines a scoped ambient context store:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

interface LogContextStoreInterface
{
    /**
     * Returns the active ambient log context as an associative map of scalar values.
     *
     * Standard keys:
     * - `correlation_id` (string)
     * - `transport` ('http' | 'mcp' | 'cli' | 'internal')
     * - `actor_id` (string)
     * - `actor_type` ('human' | 'agent' | 'system')
     * - `operation` (string)
     * - `http_method` (string)
     * - `http_path` (string)
     * - `route` (string)
     *
     * @return array<string, string|int|float|bool>
     */
    public function all(): array;

    /**
     * Sets or removes (when null) a single ambient context key in the current scope.
     */
    public function set(string $key, string|int|float|bool|null $value): void;

    /**
     * Executes $callback with $context merged on top of the current scope,
     * restoring the exact previous scope in a `finally` block.
     *
     * @template T
     * @param array<string, string|int|float|bool|null> $context
     * @param callable(): T $callback
     * @return T
     */
    public function with(array $context, callable $callback): mixed;

    /**
     * Clears all ambient context keys (called at transport boundary cleanup).
     */
    public function clear(): void;
}
```

`AmbientLogContextStore` ships in `PhrameCms\Core\Logging\AmbientLogContextStore` using a lightweight copy-on-write snapshot stack inside `with()`, guaranteeing zero cross-request leakage even when an exception unwinds mid-request.

### 2.4 `Kernel` & `OperationBus` Wiring (`phramecms/core`)

In `PhrameCms\Core\Kernel::boot()`, core registers safe Wave-0 defaults before invoking `$module->register($builder)`:

```php
$builder->singleton(AmbientLogContextStore::class, AmbientLogContextStore::class);
$builder->alias(LogContextStoreInterface::class, AmbientLogContextStore::class);

$builder->singleton(NullLoggerChannelFactory::class, NullLoggerChannelFactory::class);
$builder->alias(LoggerChannelFactoryInterface::class, NullLoggerChannelFactory::class);

$builder->singleton(
    LoggerInterface::class,
    static fn(TaggedContainerInterface $container): LoggerInterface => $container->getTyped(
        LoggerChannelFactoryInterface::class,
        LoggerChannelFactoryInterface::class,
    )->channel(LoggerChannelFactoryInterface::DEFAULT_CHANNEL),
);
```

Because `$module->register($builder)` runs afterward, `LoggingModule` overrides `LoggerChannelFactoryInterface::class` (mirroring how `UserModule` overrides `AuditLoggerInterface::class`), and `LoggerInterface::class` automatically resolves the `'app'` channel from the active factory!

In `OperationBus::__construct()`, optional nullable dependencies `?LoggerChannelFactoryInterface $loggerFactory = null` and `?LogContextStoreInterface $logContext = null` are appended with `null` defaults (100% backwards-compatible with existing tests). During `OperationBus::execute()`:
- Wraps execution in `$logContext->with(['correlation_id' => ..., 'operation' => ..., 'actor_id' => ..., 'actor_type' => ...], ...)`.
- Logs unexpected step-6 runtime `Throwable`s to the `'core'` channel at `error` level (`Operation "{operation}" failed with unhandled exception`, with `exception`, `operation`, `dry_run` in context).
- Classifies `AuthorizationException` and `ValidationException` (whether thrown during steps 2–4 or from inside `OperationInterface::execute()` in step 6, such as `ConfigPermissionGuard` or input-semantic validators) as expected rejections logged at `debug` level so routine 403/422 responses do not flood `info`/`warning`/`error` logs.

---

## 3. `phramecms/logging` Module Architecture (Wave 1)

### 3.1 Package Metadata & Auto-Discovery

```json
{
  "name": "phramecms/logging",
  "description": "Structured Monolog-backed operational logging, redaction, sinks, and multi-surface log diagnostics for PhrameCMS.",
  "type": "library",
  "license": "MIT",
  "require": {
    "php": "^8.5",
    "monolog/monolog": "^3.8",
    "phramecms/core": "^0.3",
    "psr/clock": "^1.0",
    "psr/log": "^3.0"
  },
  "suggest": {
    "phramecms/database": "Enables the optional capped database ring-buffer sink (db) and SQL-indexed log reader.",
    "phramecms/config": "Enables runtime logging.settings overrides (per-channel levels, slow-query threshold, retention).",
    "phramecms/cli": "Registers log:list, log:tail, and log:prune CLI commands.",
    "phramecms/mcp": "Exposes phrame://logs/recent MCP resource alongside automatic log_list/log_prune tools.",
    "phramecms/admin": "Registers the /admin/logs viewer UI, navigation entry, and dashboard error summary widget."
  },
  "autoload": {
    "psr-4": { "PhrameCms\\Logging\\": "src/" }
  },
  "extra": {
    "phramecms": {
      "modules": [
        "PhrameCms\\Logging\\LoggingModule"
      ]
    }
  }
}
```

#### Constructor & Discovery Constraints
- **Zero required constructor parameters**: `LoggingModule::__construct(?LoggingConfig $config = null)` defaults to `LoggingConfig::defaults()` (`stderr` only at `info` level when auto-discovered without explicit `AppBootstrap` wiring; `skeleton` passes its `AppConfig`-derived `LoggingConfig` with `stderr,file`).
- **Hard `dependencies()`**: `[]` (Wave 1 — depends only on `phramecms/core` so it boots early enough to log failures in `database`, `config`, `routing`, `user`, and all downstream modules!).
- **Optional module wiring**: Uses lazy container closures and `class_exists(...)` guards inside `register()` / `boot()` for `DatabaseModule`, `ConfigModule`, `RoutingModule`, `CliModule`, `McpModule`, and `AdminModule`.

### 3.2 Two-Layer Configuration Model

Operational logging separates **infrastructure/bootstrap configuration** (owned by `.env` / `AppConfig`) from **portable site runtime tuning** (optionally owned by `phramecms/config`):

#### Layer 1: Bootstrap / Environment (`LoggingConfig` & `PHRAME_LOG_*`)

Layer 1 is evaluated *before* `Kernel::boot()`, guaranteeing that boot failures, invalid `PHRAME_DSN` credentials, and database outages are always logged — and preventing Git-tracked `config/sync` files from dictating host-specific log paths or container sinks.

| Environment Variable | Default in `skeleton` | Allowed Values / Range | Purpose |
| :--- | :--- | :--- | :--- |
| `PHRAME_LOG_SINKS` | `stderr,file` | Comma-separated subset of `stderr`, `file`, `syslog`, `db`, `null` | Active log sinks. **`stdout` is rejected** with an `InvalidArgumentException` to protect `bin/phrame-mcp` JSON-RPC framing. Set `stderr` in read-only containers. |
| `PHRAME_LOG_LEVEL` | `info` (`debug` if unset & `PHRAME_DEBUG=1`) | PSR-3 levels (`debug` .. `emergency`) | Global baseline minimum severity. |
| `PHRAME_LOG_FORMAT` | `auto` | `auto`, `json`, `line` | Format for `stderr` sink (`auto` = human-readable `line` when `PHRAME_DEBUG=1`, canonical JSON when `PHRAME_DEBUG=0`). The `file` sink **always** writes canonical JSON Lines (`.jsonl`). |
| `PHRAME_LOG_DIR` | `<project-root>/var/log` | Writable directory outside `public/` | Directory for daily rotating JSONL files when `file` sink is enabled. |
| `PHRAME_LOG_MAX_FILES` | `7` | Integer `1..365` | Number of daily `.jsonl` files retained by `RotatingFileHandler`. |
| `PHRAME_LOG_FINGERS_CROSSED` | `0` | `0\|1` / `false\|true` | Wraps `stderr`/`file` handlers in Monolog `FingersCrossedHandler` (activates on `error`, buffer cap `250` records) so `debug`/`info` trace context is flushed only when an error occurs. |
| `PHRAME_LOG_DB_LEVEL` | `warning` | PSR-3 levels (`debug` .. `emergency`) | Minimum severity accepted by the opt-in `db` sink (defaults to `warning` to prevent SQLite lock contention / write amplification). |
| `PHRAME_LOG_DB_MAX_ROWS` | `5000` | Integer `100..100000` | Hard ceiling on rows stored in `phrame_log_entries` when `db` sink is enabled. |
| `PHRAME_LOG_REGISTER_ERROR_HANDLERS` | `1` | `0\|1` / `false\|true` | Registers PHP error, uncaught exception, and fatal shutdown handlers on the `'php'` channel (typically `0` inside PHPUnit suites). |

#### Layer 2: Optional Runtime Tuning (`logging.settings` via `phramecms/config`)

When `phramecms/config` is installed, `LoggingModule` registers `LoggingSettingsSchemaProvider` (`ConfigSchemaProviderInterface`, prefix `logging.settings`) and reads it lazily after `Kernel::boot()` (failing open to Layer 1 defaults if the config store is unavailable or uninitialized):

```json
{
  "type": "object",
  "properties": {
    "channel_levels": {
      "type": "object",
      "description": "Per-channel PSR-3 minimum severity overrides (e.g. {\"entity\": \"debug\", \"routing\": \"warning\"}).",
      "additionalProperties": {
        "type": "string",
        "enum": ["debug", "info", "notice", "warning", "error", "critical", "alert", "emergency"]
      }
    },
    "slow_query_threshold_ms": {
      "type": "integer",
      "minimum": 0,
      "maximum": 60000,
      "description": "Threshold in milliseconds above which database queries log a warning on the 'database' channel (0 disables)."
    },
    "log_http_4xx": {
      "type": "boolean",
      "description": "When true, logs HTTP 4xx responses on the 'routing' channel at 'info' level."
    },
    "db_retention_days": {
      "type": "integer",
      "minimum": 1,
      "maximum": 365,
      "description": "Maximum age in days for rows retained in phrame_log_entries (when the 'db' sink is enabled)."
    },
    "db_max_rows": {
      "type": "integer",
      "minimum": 100,
      "maximum": 100000,
      "description": "Optional runtime row cap for phrame_log_entries; clamped to never exceed PHRAME_LOG_DB_MAX_ROWS."
    }
  },
  "additionalProperties": false
}
```

### 3.3 Monolog Pipeline, Processors & Custom Extension Tags

`MonologChannelFactory` implements `LoggerChannelFactoryInterface` and constructs cached `Monolog\Logger` instances per channel. Every record flows through a strict, deterministic pipeline:

```mermaid
flowchart LR
    Caller["Module calls\n$logger->error($msg, $ctx)"]
    Filter["Channel Level Gate\n(channel_levels / global level)"]
    P1["1. AmbientContextProcessor\n(correlation_id, transport, actor, op)"]
    P2["2. SecretRedactionProcessor (Pre)\n(scrub sensitive context keys before interpolation)"]
    P3["3. PsrLogMessageProcessor\n(PSR-3 {key} interpolation on redacted context)"]
    P4["4. Custom Processors\n(tag: phrame.log_processor)"]
    P5["5. SecretRedactionProcessor (Final)\n(ALWAYS LAST — scrubs custom extra/context & message patterns)"]
    Sinks["Handlers (Fault-Isolated)\nstderr | file (.jsonl) | syslog | db | phrame.log_handler"]

    Caller --> Filter --> P1 --> P2 --> P3 --> P4 --> P5 --> Sinks
```

Running `SecretRedactionProcessor` both **before** `PsrLogMessageProcessor` (so `{password}` or `{token}` placeholders can never interpolate plaintext secrets into `$record->message`) and **strictly last** after all custom `phrame.log_processor` services (so third-party processors can never leak secrets into `context`/`extra`) enforces defense-in-depth across the entire pipeline.

#### Extension Service Tags (Custom Modules & Third-Party Adapters)

- **`phrame.log_handler`** (`LogHandlerProviderInterface::SERVICE_TAG`):
  ```php
  interface LogHandlerProviderInterface
  {
      public const string SERVICE_TAG = 'phrame.log_handler';

      /**
       * Returns one or more Monolog handlers (e.g., Sentry, Datadog, Loki, Slack)
       * to attach to the given channel (or all channels when channel-agnostic).
       *
       * @return list<\Monolog\Handler\HandlerInterface>
       */
      public function handlersForChannel(string $channel): array;
  }
  ```
- **`phrame.log_processor`** (`LogProcessorProviderInterface::SERVICE_TAG`):
  ```php
  interface LogProcessorProviderInterface
  {
      public const string SERVICE_TAG = 'phrame.log_processor';

      /**
       * @return list<\Monolog\Processor\ProcessorInterface>
       */
      public function processorsForChannel(string $channel): array;
  }
  ```

Every custom handler is wrapped in a fault-isolation guard (`FallbackHandler` / `WhatFailureGroupHandler` semantics) so a broken third-party log transport (e.g., unreachable Slack/Sentry webhook) logs a single throttled fallback error to `stderr` and **never crashes a user request**.

### 3.4 Canonical Structured Log Schema (JSONL)

The `CanonicalJsonLineFormatter` (used by `file` unconditionally and by `stderr` in `json` mode) emits one self-contained JSON object per line with flat, indexable top-level fields aligned with modern log aggregators and OpenTelemetry conventions:

```json
{
  "timestamp": "2026-12-13T11:25:14.382910+00:00",
  "level": "error",
  "channel": "routing",
  "message": "Unhandled exception in HTTP request: Connection refused",
  "correlation_id": "req_01JFK7Z2P9X8R2V4M6N1Q3W5E7",
  "transport": "http",
  "actor_id": "user_admin_1",
  "actor_type": "human",
  "operation": "entity.create",
  "context": {
    "http_method": "POST",
    "http_path": "/api/v1/content/article",
    "route": "api.entity.create",
    "status": 500,
    "exception": {
      "class": "PhrameCms\\Database\\Exception\\DatabaseException",
      "message": "SQLSTATE[08006] Connection refused",
      "file": "/app/vendor/phramecms/database/src/Connection/DbalConnection.php",
      "line": 84,
      "trace": [
        "#0 /app/vendor/phramecms/entity/src/Storage/DatabaseEntityRepository.php(112): DbalConnection->execute()"
      ]
    }
  },
  "extra": {}
}
```

Key invariants:
- `timestamp`: Always UTC RFC 3339 with microsecond precision (`Y-m-d\TH:i:s.uP`), generated via PSR-20 `ClockInterface`.
- `level`: Lowercase PSR-3 level string (`debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency`).
- Top-level `correlation_id`, `transport`, `actor_id`, `actor_type`, `operation` are promoted from ambient context (or `null` when absent) for fast indexing in JSONL, SQL, Loki, Datadog, and CloudWatch.
- Payload bounding: Individual `message` strings are capped at 8 KiB, normalized stack traces are capped at 25 frames, nested arrays are capped at depth 8, and serialized entries are bounded to 32 KiB (with `extra._truncated = true` when trimmed).

### 3.5 Built-In Sinks & Failure Isolation

1. **`stderr` (`StderrHandler`)**:
   - Writes to `php://stderr` using `CanonicalJsonLineFormatter` (production / `PHRAME_LOG_FORMAT=json`) or `SafeLineFormatter` (dev when `PHRAME_DEBUG=1` and `PHRAME_LOG_FORMAT=auto`).
   - `SafeLineFormatter` escapes `\r`, `\n`, and ANSI escape sequences (`\x1b[...]`) to prevent CRLF log forging and terminal injection.
2. **`file` (`RotatingJsonlFileHandler` — enabled by default in `skeleton` alongside `stderr`)**:
   - Writes daily rotated files named `phrame-YYYY-MM-DD.jsonl` inside `PHRAME_LOG_DIR` (`var/log` by default), using `CanonicalJsonLineFormatter`.
   - Directory created with mode `0750`, files created with mode `0640`, using atomic `LOCK_EX` appends.
   - Automatic daily rotation retains at most `PHRAME_LOG_MAX_FILES` files (default `7`).
   - If the target directory is unwritable (e.g., a read-only container filesystem where the operator forgot to remove `file`), the handler catches the I/O failure, trips a per-process circuit breaker, and emits a single `warning` to `stderr` rather than throwing a 500.
3. **`syslog`**:
   - Delegates to Monolog `SyslogHandler('phramecms', LOG_USER)` for traditional Linux/systemd deployments.
4. **`db` (`DatabaseLogHandler` — opt-in capped ring-buffer)**:
   - Installed via `LoggingSchemaInstaller implements SchemaInstallerInterface` (`phrame.schema_installer`) only when `phramecms/database` is installed and `db` is enabled (or explicitly installed via `bin/phrame schema:install`).
   - Table `phrame_log_entries`:
     - `seq` (auto-increment primary key / monotonic ordering)
     - `id` (`VARCHAR(64)`, unique)
     - `occurred_at` (`VARCHAR(64)`, UTC RFC 3339, indexed)
     - `level` (`VARCHAR(16)`, indexed)
     - `level_rank` (`INTEGER`, ascending Monolog severity scale `100` = `debug` .. `600` = `emergency` matching `Monolog\Level::value` for `level_rank >= :min_rank` SQL filtering, indexed)
     - `channel` (`VARCHAR(64)`, indexed)
     - `message` (`TEXT`)
     - `correlation_id` (`VARCHAR(191)`, nullable, indexed)
     - `transport` (`VARCHAR(32)`, nullable, indexed)
     - `actor_id` (`VARCHAR(191)`, nullable, indexed)
     - `actor_type` (`VARCHAR(32)`, nullable)
     - `operation` (`VARCHAR(191)`, nullable, indexed)
     - `context_json` (`TEXT`)
     - `extra_json` (`TEXT`)
   - **Hard Safety Guardrails**:
     - Minimum level defaults to `PHRAME_LOG_DB_LEVEL=warning` (never writes high-volume `debug`/`info` noise by default).
     - **Re-entrancy guard**: A boolean `$writing` lock prevents infinite recursion if the database driver emits a log while inserting a log row.
     - **Per-request circuit breaker**: If a write throws `Throwable` (e.g., DB unreachable, table not yet migrated, `SQLITE_BUSY`), `DatabaseLogHandler` marks itself tripped for the remainder of the process/request and emits a single fallback warning to `stderr`.
     - **Bounded Ring-Buffer Pruning**: Performs lightweight probabilistic pruning (1% of writes) plus explicit pruning via `log.prune` / `bin/phrame log:prune` so row count never grows unbounded beyond `max_rows` / `db_retention_days`.
5. **Optional `fingers_crossed` Wrapper (`PHRAME_LOG_FINGERS_CROSSED=1`)**:
   - Wraps the `stderr`/`file` handler in Monolog's `FingersCrossedHandler` with `ErrorLevelActivationStrategy(Level::Error)`, `bufferSize: 250`, and `stopBuffering: false`.
   - Allows keeping `PHRAME_LOG_LEVEL=debug` with near-zero log volume on healthy requests while immediately dumping the full preceding debug trail whenever an `error`+ happens.

### 3.6 PHP Error, Exception & Fatal Shutdown Handler (`PhpErrorHandler`)

When `registerErrorHandlers` is enabled, `LoggingModule::boot()` registers a clean PHP runtime bridge targeting the `'php'` channel:
- Respects `@` suppression (`(error_reporting() & $severity) === 0` returns `false`).
- Maps `E_DEPRECATED` / `E_USER_DEPRECATED` → `notice` (or `warning` in debug), `E_NOTICE` / `E_USER_NOTICE` → `notice`, `E_WARNING` / `E_USER_WARNING` / `E_CORE_WARNING` / `E_COMPILE_WARNING` → `warning`, `E_USER_ERROR` / `E_RECOVERABLE_ERROR` → `error`.
- Registers `register_shutdown_function()` inspecting `error_get_last()` for fatal error types (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR`) and logging them at `critical` level before process termination.
- Chains cleanly to any previously registered error handler (`set_error_handler` return value) and supports clean restoration (`unregister()`) for deterministic testing.

---

## 4. Standard Channels & Cross-Module Instrumentation

All official PhrameCMS packages adopt a consistent set of channel names and logging conventions (injecting `LoggerChannelFactoryInterface` or `Psr\Log\LoggerInterface` optionally so every module remains testable standalone without `phramecms/logging`):

| Channel | Package | Concrete Instrumentation Points & Severity |
| :--- | :--- | :--- |
| `app` | `skeleton` / user projects | Default `Psr\Log\LoggerInterface` channel for custom project code. |
| `php` | `phramecms/logging` | PHP warnings (`warning`), notices & deprecations (`notice`), fatal shutdown errors (`critical`). |
| `core` | `phramecms/core` | `OperationBus` unhandled step-6 runtime exceptions (`error`); auth/validation rejections (`debug`); idempotency replay hits (`debug`). |
| `routing` | `phramecms/routing` | `HttpKernel::handle()` wraps the **entire** request lifecycle (route matching, middleware/handler pipeline, exception catching, and completion timing) in `$logContext->with(['correlation_id' => ..., 'transport' => 'http', 'http_method' => ..., 'http_path' => ...], ...)` and calls `$logContext->set('route', $match->route->name)` immediately after matching so 404/405, 5xx, and timing logs always retain ambient context. Logs 5xx / unclassified `Throwable`s (`error`, with `exception` object), malformed/unexpected 405/400 (`debug`/`info`), optional 4xx when `log_http_4xx=true` (`info`), and request completion timing (`debug` with `status`, `duration_ms`). |
| `database` | `phramecms/database` | Connection & query execution failures (`error`, **parameterized SQL only — never log bound parameter values!**); slow queries exceeding `slow_query_threshold_ms` (`warning`, parameterized SQL + `duration_ms`); failed rollback (`error`). |
| `config` | `phramecms/config` | Failed config import/rollback (`error`); schema validation mismatches during sync (`warning`). |
| `user` | `phramecms/user` | Failed password login (`notice`, user ID / normalized identifier only — **never password**); failed agent token authentication (`warning`, `token_prefix` only — **never raw token**); one-time login link failures (`warning`) & redemptions (`info`); rate-limit / lockout triggers (`warning`, when present / future). |
| `entity` | `phramecms/entity` | Unexpected persistence/reference-index errors (`error`); schema conflict rejections (`notice`). |
| `api` | `phramecms/api` | Unhandled REST/JSON:API controller exceptions (`error`); OpenAPI generation anomalies (`warning`). |
| `mcp` | `phramecms/mcp` | Binds `transport=mcp` + per-request `correlation_id` in `LogContextStoreInterface`; logs invalid JSON-RPC frames (`warning`) and unhandled tool/resource execution exceptions (`error`). |
| `cli` | `phramecms/cli` | Binds `transport=cli` + per-invocation `correlation_id` in `LogContextStoreInterface`; logs unhandled command exceptions (`error`). |
| `admin` | `phramecms/admin` | CSRF validation rejections (`warning`); Twig rendering or Admin controller exceptions (`error`). |

---

## 5. Queryable Logs & Multi-Surface Diagnostics

Because `skeleton` enables the rotating JSONL `file` sink by default (Option B) and optionally supports the `db` ring-buffer sink, PhrameCMS exposes unified, read-only, RBAC-gated operational log diagnostics across **Operations**, **CLI**, **MCP**, and **Admin UI** without requiring a database log table.

### 5.1 `LogReaderInterface` & Built-In Readers

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Contract;

use PhrameCms\Logging\Model\LogQuery;
use PhrameCms\Logging\Model\LogQueryResult;

interface LogReaderInterface
{
    public function isAvailable(): bool;

    /**
     * Active backing source identifier: 'db', 'file', or 'none'.
     */
    public function source(): string;

    public function query(LogQuery $query): LogQueryResult;

    /**
     * Distinct channel names observed in the active backing store (plus standard channels).
     *
     * @return list<string>
     */
    public function channels(): array;
}
```

Automatic reader resolution in `LoggingModule`:
1. **`DatabaseLogReader`** (when `db` sink is active and `phrame_log_entries` is installed): SQL-indexed filtering on `occurred_at`, `level_rank >= :min_rank`, `channel`, `correlation_id`, `transport`, `actor_id`, `operation`, and bounded substring search.
2. **`JsonlFileLogReader`** (default in `skeleton` when `file` sink is active and `db` is not):
   - Iterates daily `phrame-YYYY-MM-DD.jsonl` files in reverse chronological order (validating filenames strictly against `/\Aphrame-\d{4}-\d{2}-\d{2}\.jsonl\z/` and rejecting symlinks).
   - Reads backward in bounded chunks (e.g., 64 KiB blocks) with a hard scan cap (`MAX_SCANNED_LINES = 20_000`) so even a busy log directory cannot exhaust memory or time out a request; sets `LogQueryResult::$truncated = true` if the scan cap is reached before finding the full count.
   - Silently skips malformed partial lines (e.g., mid-write tail) without throwing.
3. **`NullLogReader`** (when only `stderr` or `syslog` is active): returns `available: false`, `source: 'none'`, empty `records`, allowing CLI/MCP/Admin UI to render a clear, actionable status message instead of an error.

### 5.2 RBAC Permissions

Two dedicated permissions are introduced (and registered in `PhrameCms\Admin\Http\AccessControlCatalog`):

- **`log.read`**: Read-only access to operational logs via `log.list`, `phrame://logs/recent`, `bin/phrame log:list` / `log:tail`, and `/admin/logs`. Intentionally separate from `audit.read` so auditors and diagnostic/support roles obey least privilege.
- **`log.admin`**: Administrative control for `log.prune` (deleting old DB rows or rotated JSONL files) and editing `logging.settings` (paired with `config.write` where applicable).

Both follow PhrameCMS's deny-by-default policy (`PolicyEnforcerInterface`); wildcard `*` admin roles inherit both automatically, while anonymous actors and unscoped agent tokens are denied.

### 5.3 Operations (`OperationInterface`, tag `phrame.operation`)

#### `log.list`
- **Required Permissions**: `['log.read']`
- **`mutatesState`**: `false` | **`supportsDryRun`**: `false`
- **Input Schema** (aligned with `AuditListOperation` and `JsonSchemaValidator`'s Draft 2020-12 subset):
  ```json
  {
    "type": "object",
    "properties": {
      "limit": { "type": "integer", "minimum": 1, "maximum": 200 },
      "offset": { "type": "integer", "minimum": 0 },
      "level": {
        "type": ["string", "null"],
        "enum": ["debug", "info", "notice", "warning", "error", "critical", "alert", "emergency", null]
      },
      "min_level": {
        "type": ["string", "null"],
        "enum": ["debug", "info", "notice", "warning", "error", "critical", "alert", "emergency", null]
      },
      "channel": { "type": ["string", "null"], "minLength": 1, "maxLength": 64 },
      "correlation_id": { "type": ["string", "null"], "minLength": 1, "maxLength": 191 },
      "transport": {
        "type": ["string", "null"],
        "enum": ["http", "mcp", "cli", "internal", null]
      },
      "actor_id": { "type": ["string", "null"], "minLength": 1, "maxLength": 191 },
      "operation": { "type": ["string", "null"], "minLength": 1, "maxLength": 191 },
      "search": { "type": ["string", "null"], "minLength": 1, "maxLength": 200 },
      "since": { "type": ["string", "null"], "minLength": 1, "maxLength": 64 },
      "until": { "type": ["string", "null"], "minLength": 1, "maxLength": 64 }
    },
    "additionalProperties": false
  }
  ```
- **Output Schema**: `{ records, count, total, limit, offset, source, available, truncated, channels }`.

#### `log.prune`
- **Required Permissions**: `['log.admin']`
- **`mutatesState`**: `true` | **`supportsDryRun`**: `true`
- **Input Schema**: `{ older_than_days?: int (1..365), max_rows?: int (100..100000) }` (`additionalProperties: false`).
- **Behavior**: In `dry_run: true` mode, returns exact counts of DB rows and/or rotated JSONL files that would be removed without mutating anything; in live mode, prunes them and emits an `AuditRecord`.

### 5.4 CLI, MCP & Admin UI Surfaces

| Surface | Integration Mechanism | Capabilities |
| :--- | :--- | :--- |
| **CLI** (`phramecms/cli`) | `CommandInterface` (`phrame.cli_command`), guarded by `class_exists` | `bin/phrame log:list` (`--channel`, `--level`, `--min-level`, `--correlation-id`, `--search`, `--limit`, `--json`); `bin/phrame log:tail` (`--lines=50`, `--min-level`, `--channel`, `-f`/`--follow` for live JSONL tailing); `bin/phrame log:prune` (`--older-than-days`, `--dry-run`). |
| **MCP** (`phramecms/mcp`) | Automatic `OperationBus` tool exposure + `LogResourceProvider` (`phrame.mcp_resource_provider`) | Tools: `log_list` (`log.read`) and `log_prune` (`log.admin`). Resource: `phrame://logs/recent` (latest 50 `warning`+ redacted entries, gated by `log.read`, mirroring `phrame://audit/recent`). Enables AI agents to self-diagnose failed requests/operations by `correlation_id`. |
| **Admin UI** (`phramecms/admin`) | `RouteProviderInterface` (`SessionRoute`), `AdminMenuProviderInterface`, `AdminTemplateNamespaceProviderInterface` (`@logging`), optional `AdminDashboardWidgetInterface` | Route `GET /admin/logs` (gated by `log.read`) with filter bar (`min_level`, `channel`, `transport`, `correlation_id`, `search`), severity badges, expandable redacted JSON context/stack-trace details, **clickable `correlation_id` cross-link to `/admin/audit?correlation_id=...`** (when user also holds `audit.read`), clear status notice when `source === 'none'`, and an optional Dashboard widget showing 24h error/critical counts. |

---

## 6. Security Threat Model & Hard Invariants

| Threat | Attack / Failure Vector | Mandatory Mitigation |
| :--- | :--- | :--- |
| **Secret & Credential Leakage** | Passwords, Bearer/MCP agent tokens, session cookies, CSRF tokens, API keys, or DB DSN passwords logged in context arrays, `{placeholder}` messages, HTTP headers, or exception stack traces (and subsequently read by operators or AI agents via `log.list`). | `SecretRedactionProcessor` runs **before** `PsrLogMessageProcessor` (preventing `{key}` interpolation of plaintext secrets into `message`) and **strictly last** before every handler (scrubbing any custom `phrame.log_processor` additions). Recursively masks sensitive keys (`password`, `passwd`, `secret`, `token`, `api_key`, `apikey`, `authorization`, `cookie`, `set-cookie`, `private_key`, `dsn`, `passphrase`, `csrf`, `session_id` — preserving safe metadata keys `token_id`, `token_prefix`, mirroring `DatabaseAuditLogger`), scrubs inline DSN credentials (`scheme://user:pass@host`) and `Bearer <jwt/token>` strings inside messages and normalized exception traces, and `database` instrumentation logs parameterized SQL only (never bound parameter values). |
| **Log Injection & Terminal Escape Spoofing** | Attacker-controlled HTTP headers, paths, or form input containing `\r\n` or ANSI escape codes forge fake log lines or manipulate operator terminals. | `CanonicalJsonLineFormatter` strictly JSON-encodes all control characters; `SafeLineFormatter` escapes `\r`, `\n`, and strips/escapes `\x1b[...` ANSI sequences. |
| **Stdio MCP Protocol Corruption** | Any log line written to `stdout` breaks `bin/phrame-mcp` JSON-RPC framing or `bin/phrame --json` CLI output. | `stdout` is explicitly rejected in `LoggingConfig`; built-in console sink targets `php://stderr` exclusively; covered by automated Stdio MCP integration tests. |
| **Log Storm / Disk Exhaustion / SQLite Lock Contention** | Unhandled error loop fills disk or deadlocks SQLite with `SQLITE_BUSY` on every request. | `file` sink rotates daily with `PHRAME_LOG_MAX_FILES` cap; entries bounded to 32 KiB / depth 8 / 25 stack frames; `db` sink is opt-in, defaults to `warning`+, enforces hard `max_rows` ring-buffer pruning, uses a re-entrancy lock, and trips a per-request circuit breaker falling back to `stderr`. |
| **Path Traversal / Symlink Escape / Webroot Exposure** | Crafted `PHRAME_LOG_DIR` or symlink inside `var/log` exposes arbitrary files via `log.list` or serves logs publicly over HTTP. | `PHRAME_LOG_DIR` is validated outside `public/`; `JsonlFileLogReader` only opens regular non-symlink files matching `/\Aphrame-\d{4}-\d{2}-\d{2}\.jsonl\z/` inside the realpath-verified log directory; files created `0640` / dirs `0750`. |
| **Cross-Request Context Leakage** | In long-running `bin/phrame-mcp` stdio sessions or batch CLI commands, `correlation_id` or `actor_id` from request N leaks into request N+1. | `LogContextStoreInterface::with()` restores prior scope in `finally`; transport entrypoints (`HttpKernel`, `McpServer`, `CliApplication`) invoke `with()` per request/command and `clear()` on exit. |
| **Stored XSS in Admin Log Viewer** | Malicious `User-Agent`, URL path, or payload echoed into a log message executes script when an admin opens `/admin/logs`. | All `@logging` Twig templates rely on Twig's strict HTML auto-escaping; JSON context payloads render inside escaped `<pre><code>` blocks with zero `|raw` filters. |
| **Unauthorized Diagnostic Access** | Unprivileged users or scoped agents read internal stack traces or prune logs. | `log.list` and `/admin/logs` require `log.read`; `log.prune` requires `log.admin`; enforced by `OperationBus` / `PolicyEnforcerInterface` and `SessionAuthMiddleware`; zero unauthenticated REST log endpoints. |

---

## 7. Implementation Wave Plan

### Wave 0 — Core Contracts (`PhrameCMS/core`)
- [ ] Add `"psr/log": "^3.0"` to `phramecms/core`'s `composer.json` (`require`).
- [ ] Add `LoggerChannelFactoryInterface`, `LogContextStoreInterface`, `AmbientLogContextStore`, and `NullLoggerChannelFactory`.
- [ ] Bind default `LogContextStoreInterface`, `LoggerChannelFactoryInterface`, and `Psr\Log\LoggerInterface` (`'app'`) in `Kernel::boot()`.
- [ ] Add optional `?LoggerChannelFactoryInterface` and `?LogContextStoreInterface` to `OperationBus` for scoped context propagation, unhandled runtime exception logging (`error`), and `debug`-level classification of `AuthorizationException`/`ValidationException` across all steps (including step 6).
- [ ] Achieve 100% PHPStan, CS, PHPUnit, and Infection coverage compliance on new core contracts.

### Wave 1 — Logging Module Core (`PhrameCMS/logging`)
- [ ] Create `PhrameCMS/logging` repository (`monolog/monolog: ^3.8`, `extra.phramecms.modules`).
- [ ] Implement `LoggingConfig`, `LoggingModule`, `MonologChannelFactory`, `LogHandlerProviderInterface` (`phrame.log_handler`), and `LogProcessorProviderInterface` (`phrame.log_processor`).
- [ ] Implement `AmbientContextProcessor`, pre-interpolation & final-stage `SecretRedactionProcessor`, `CanonicalJsonLineFormatter`, and `SafeLineFormatter`.
- [ ] Implement built-in sinks: `stderr`, rotating JSONL `file`, `syslog`, opt-in `db` (`DatabaseLogHandler` + `LoggingSchemaInstaller` + ascending Monolog `level_rank` + re-entrancy & circuit breaker), and optional `FingersCrossedHandler` wrapper.
- [ ] Implement `PhpErrorHandler` (error, deprecation, fatal shutdown bridge) and optional `logging.settings` `ConfigSchemaProviderInterface` runtime override loader.
- [ ] Full unit, security (redaction/interpolation/injection/circuit-breaker/symlink), and mutation test suite.

### Wave 2 — Cross-Module Instrumentation
- [ ] `PhrameCMS/routing`: Wrap the full `HttpKernel::handle()` lifecycle in `$logContext->with(...)` (setting `route` after matching) and log unhandled 5xx exceptions (plus optional 4xx & debug timing).
- [ ] `PhrameCMS/database`: Instrument connection/query failures and slow queries (`slow_query_threshold_ms`) with parameterized SQL only (never bound values).
- [ ] `PhrameCMS/user`: Instrument failed password logins, failed token authentications (`token_prefix` only), one-time login link failures/redemptions, and rate-limit triggers (when present / future).
- [ ] `PhrameCMS/mcp`: Scope `transport=mcp` + per-request `correlation_id`, log invalid JSON-RPC frames and unhandled tool/resource errors, and verify zero `stdout` contamination.
- [ ] `PhrameCMS/cli`: Scope `transport=cli` + per-invocation `correlation_id` and log uncaught command exceptions.
- [ ] `PhrameCMS/admin`: Register `log.read` and `log.admin` in `AccessControlCatalog`; log CSRF rejections and unhandled Admin/Twig errors.
- [ ] `PhrameCMS/config`, `PhrameCMS/entity`, `PhrameCMS/api`: Add targeted error/warning instrumentation on failure boundaries.

### Wave 3 — Queryable Diagnostics & Viewer Surfaces (`PhrameCMS/logging`)
- [ ] Implement `LogReaderInterface`, `JsonlFileLogReader` (bounded reverse-scan, symlink-safe), `DatabaseLogReader`, and `NullLogReader`.
- [ ] Implement `LogListOperation` (`log.list`, `log.read`) and `LogPruneOperation` (`log.prune`, `log.admin`, `dry_run: true`).
- [ ] Implement `LogResourceProvider` (`phrame://logs/recent`) guarded by `class_exists(McpResourceProviderInterface::class)`.
- [ ] Implement CLI commands `log:list`, `log:tail`, and `log:prune` guarded by `class_exists(CommandInterface::class)`.
- [ ] Implement Admin UI `/admin/logs` controller, `@logging` Twig templates (with `correlation_id` cross-link to `/admin/audit`), menu entry (`AdminMenuProviderInterface`), and optional 24h error-count dashboard widget (`AdminDashboardWidgetInterface`).

### Wave 4 — Bundling, Skeleton & Documentation
- [ ] `PhrameCMS/cms`: Bundle `phramecms/logging` in `composer.json` and add cross-module E2E tests (HTTP 500 → JSONL + `log.list` + correlation match with `audit.list`; MCP stdio clean-stdout verification; redaction verification).
- [ ] `PhrameCMS/skeleton`: Add `PHRAME_LOG_*` parsing to `AppConfig` and `.env.example` (defaulting to `PHRAME_LOG_SINKS=stderr,file`), wire `LoggingModule` in `AppBootstrap`, and ensure `var/log/` is git-ignored.
- [ ] `PhrameCMS/docs`: Publish operational logging guide, production container checklist (`PHRAME_LOG_SINKS=stderr`), and custom Monolog handler cookbook (`phrame.log_handler`).
- [ ] Mark RFC 005 `Implemented` in `PhrameCMS/cms` per [RFC Closure Rules](README.md#4-retention--closure-rules).
