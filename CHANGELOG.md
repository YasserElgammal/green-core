# Changelog

All notable changes to this project will be documented in this file.

## [3.2.0] - 2026-12-16

### Added

- Added protected model attribute getter and setter hooks using single-value methods such as `getFirstName()` and `setEmail()`, with cached method resolution and support for inherited hooks.
- Added `Model::getRaw()`, `fillRaw()`, and `toRawArray()` for accessing and persisting stored values without applying attribute hooks.
- Added `Model::setRelation()` to attach eagerly loaded relations, including null and empty collections, with precedence over attribute hooks.
- Added the Mail subsystem with container-owned `Mailer` and `MailerInterface`, `MailServiceProvider`, and the `mailer()` helper.
- Added `PendingMail` for composing recipients, sender, CC/BCC, reply-to, subjects, Twig HTML and text templates, raw bodies, file and in-memory attachments, and custom Symfony Email callbacks.
- Added immediate and callback-configured raw email sending, transport replacement, and `Mailer::fake()` with an in-memory `ArrayTransport` for inspecting sent messages.
- Added explicit task scheduling through `Schedule`, `ScheduledTask`, `ScheduleRunner`, and `SchedulingServiceProvider`, supporting callbacks, console commands, and queue jobs.
- Added a five-field cron parser with due checks and next-run calculation, frequency helpers, per-task timezones, names, descriptions, and `when()` / `skip()` predicates.
- Added optional overlap prevention through `MutexInterface`, an in-memory mutex, and a best-effort single-host cache mutex, with configurable lock expiration.
- Added `TaskRunResult` outcomes, per-task failure isolation, and lifecycle signals for scheduled tasks starting, finishing, failing, and being skipped.
- Added `schedule:run` and `schedule:list` console commands for executing due tasks and inspecting registered schedules.
- Added Green Queue Quarantine with transactional isolation of exhausted jobs, retained payloads and error details, SHA-256 failure fingerprints, and `QuarantineRecord` inspection results.
- Added the optional `QuarantineDriverInterface` capability for quarantining, listing, reviving, and permanently discarding isolated jobs.
- Added `queue:quarantine` and `queue:revive` commands with connection and queue selection. Revival consumes the quarantine record and creates a new live job with a reset attempt count in one transaction.
- Added `CreateQueueQuarantineTable` for installing the default `queue_quarantine` table.
- Added `Worker::pulse()`, `QueuePulse`, and the string-backed `QueueStatus` enum with `idle`, `completed`, `deferred`, `quarantined`, `discarded`, and `lease_lost` outcomes.
- Added database queue lease recovery with configurable `lease_seconds` and `quarantine_table` connection settings, defaulting to 90 seconds and `queue_quarantine`.
- Added attempt-scoped acknowledgements and releases through `LeasedQueueDriverInterface`, with `LeaseLostException` for stale reservations.
- Added graceful worker shutdown after the current job on SIGTERM and SIGINT where PCNTL is available.
- Added regression coverage for model hooks, raw persistence and relation matching, mail composition and fake transports, cron scheduling and overlap controls, quarantine commands, abandoned reservations, stale workers, revival, and attempt exhaustion.
- Added PHPStan and PHP CS Fixer development dependencies and configuration, plus Composer scripts `analyse`, `format:check`, `format`, and `check`. PHPStan currently runs at level 1.
- Expanded internal architecture documentation for model attributes, Mail, Scheduling, and Queue operation and migration setup.

### Changed

- Model construction, `fill()`, `set()`, and property assignment now apply supported setter hooks. Reads, `toArray()`, and JSON serialization apply supported getter hooks.
- Table hydration, generated identifiers and timestamps, and insert/update persistence use raw stored values. Relation loaders match raw keys and attach results through `setRelation()`.
- `Table::paginate()` and `paginateFromBuilder()` use the explicit page argument, clamped to at least 1, instead of reading `$_GET['page']`.
- `EmailChannel` now uses the real mail notification transport through `MailChannel` and requires `MailConfig`.
- `SMSChannel` now implements the notification channel signature and throws a configuration exception until an application supplies a real SMS transport.
- `CsrfConfig` is now final and exposes typed readonly properties while retaining its getter methods.
- Validation, CSRF token mismatch, and IncludeQuery exceptions expose diagnostic data through public readonly properties while retaining existing accessors.
- `Database\Schema\Column::__construct()` is now final.
- Composer now explicitly requires `ext-json` and `ext-pdo`, and the Twig dependency constraint is `^3.31.1`.
- Updated PHPUnit configuration and ignored files for test caches and coverage artifacts.

### Fixed

- Database queue creation now passes the Doctrine DBAL connection expected by `DatabaseDriver`.
- Queue acknowledgement failures after successful execution propagate as storage errors instead of entering job retry handling.
- Reclaimed database jobs cannot execute beyond `maxAttempts()`.
- Stale workers cannot acknowledge, release, or quarantine a job claimed by a newer attempt. Claim updates also recheck availability and the observed attempt count.
- Concurrent revival requires successfully consuming exactly one quarantine record before inserting the live job.
- Simplified IncludeQuery select validation to remove an unreachable empty-array condition.

### Security

- Queue payload decoding validates the declared job class and serialized data, restricts unserialization to the job class, supported date/time classes, and explicitly configured `queue.allowed_payload_classes`, and verifies the decoded object's exact class.
- The sync queue driver now uses the same validated payload decoder and class allowlist as worker-backed queues.

### Upgrade Notes

- Register the packaged `CreateQueueQuarantineTable` migration through an application migration in `database/migrations`, then run `php green migrate` before starting updated database workers. Preserve the existing live-job table on upgrades and adapt the migration for a custom quarantine table name. The architecture guide includes a registration example.
- Set `lease_seconds` above the longest expected job runtime. Jobs should tolerate repeated execution if a worker stops after completing work but before acknowledging it.
- Add application payload object classes to `queue.allowed_payload_classes` when queued jobs contain objects outside the built-in date/time allowlist.
- Review existing protected single-argument `getX()` and `setX()` model methods, as matching attribute names now activate these hooks. Custom relation loaders should use raw keys and `setRelation()`.
- Pass the request's desired page explicitly to Table pagination methods.
- Update custom notification channel usage for the `EmailChannel` constructor and `SMSChannel` contract. Subclasses of `CsrfConfig` and overrides of the Column constructor require adjustment.

## [3.1.0] - 2026-10-24

### Added
- Added the minimal `Authenticator::authenticate(Request): ?object` contract for application-defined session, JWT, API-key, and custom identity resolution.
- Added request-backed `Auth` access through `auth()->user()`, `auth()->id()`, `auth()->check()`, `auth()->guest()`, and `Request::user()`.
- Added generic authentication middleware and `AuthenticationException` for HTTP 401 enforcement without coupling Core to redirects or user persistence.
- Added request identity propagation to validated payloads and current-identity integration with policy authorization.
- Added focused coverage for authenticated and anonymous requests, single resolution, consecutive-request isolation, exception cleanup, identifier resolution, and distinct 401/403 failures.
- Hardened request identity isolation for nested dispatches and conflicting authenticators, with cross-Fiber interleaving rejected for a shared application instance.
- Added authentication security regression coverage for request cleanup, resolver provenance, payload identity sharing, and rate-limit client address handling.
- Added Chunked Processing support to `Table` and `GreenQuery` for processing large datasets with constant O(chunk_size) memory consumption:
  - `Table::chunk(int $size, callable $callback)` — OFFSET-based batching with hydrated models, eager-loaded includes, aggregations preservation per batch, and early exit when returning `false`.
  - `Table::chunkById(int $size, callable $callback, ?string $column = null)` — Keyset (cursor) based chunking using `WHERE column > :_chunk_last_id ORDER BY column ASC LIMIT :size` for O(1) batch query performance on large tables.
  - Added `chunk()` and `chunkById()` methods to `FetchesResults` trait for fluent `GreenQuery` integration (`$table->query()->where(...)->chunk(...)`).
  - Added `Table::chunkFromBuilder()` and `Table::chunkByIdFromBuilder()` for raw QueryBuilder delegation.

### Changed
- Breaking: extract JWT services and firebase/php-jwt into optional green-auth-jwt; migrate Security\Jwt imports to AuthJwt and register its provider explicitly.
- Add explicit authentication context selection to resolve(), synchronizeUser(), and generic Authenticate middleware; synchronization cannot overwrite another context.
- `Application::handle()` now attaches the active request to Green Auth for the dispatch lifetime and detaches it in a `finally` block, preventing identity leakage in long-running workers.
- `PolicyMiddleware` now passes the current authenticated identity to `Authorizer` while keeping authentication and authorization separate.

### Security
- Authentication identities are cached per request, including anonymous results, so repeated reads do not repeat database queries or token validation.
- Authentication failures return 401 and authorization denials return 403 through the existing HTTP exception pipeline.

## [3.0.0] - 2026-10-10

### Added
- Added repeatable `#[RelatesTo]` attributes for defining Table relations with Relation DTOs.
- Added deterministic relation-definition precedence: attributes override `relations()` method entries, which override legacy `$relations` property entries with the same name.
- Added a database seeding subsystem (`Database\Seeders`) for populating tables with initial or test data.
- `Seeder` — abstract base class that all seeders extend. Declares an optional `$truncate` property listing tables to clear before `run()` is called.
- `SeederRunner` — discovers and executes seeder files from `database/seeders/`, sorted alphabetically (numeric prefixes such as `001_`, `002_` control order). Each seeder runs inside a transaction; a failure rolls back and stops execution. Validates table names in `$truncate` to prevent injection.
- `db:seed` console command — runs all seeders, a single named seeder (`--class=UserSeeder`), or performs a fresh truncate-then-seed pass (`--fresh`).
- `create:seeder` console command — generates a seeder file from stub with an auto-incrementing numeric prefix.
- `seeder.stub` — stub template for generated seeder files.
- `getSeederRunner()` helper on `BaseCommand` — lazily resolves a `SeederRunner` pointing to `database/seeders/`, mirroring `getMigrationRunner()`.
- Added support for Polymorphic Relations (`morphTo`, `morphMany`, `morphOne`) allowing a model to belong to more than one other type of model on a single association.
- `#[MorphAlias]` — Attribute for Models to declare their morph alias.
- `MorphMap` — Auto-discovers aliases from `#[MorphAlias]` or acts as a manual registry override.
- `MorphTo` / `MorphMany` / `MorphOne` — Relation DTOs for defining polymorphic associations.
- `MorphToLoader` / `MorphManyLoader` / `MorphOneLoader` — Eager loading strategies preventing N+1 queries.

### Changed
- Configuration is now assembled into a read-only `Repository` during bootstrap instead of relying on runtime locking.
- Simplified the configuration manager lifecycle from `Collecting -> Loaded -> Locked` to `Unloaded -> Ready`.

### Removed
- Removed `MutableConfigInterface`, `LockableConfigInterface`, and the repository mutation and locking methods.

### Upgrade Notes
- Supply configuration changes through definitions, mapped environment variables, project config files, or `Application` constructor overrides; runtime repository mutation is no longer available.

## [2.8.1] - 2026-09-17

### Fixed
- Registered `ObserverRegistry` as an application-owned singleton and enabled container-based dependency resolution for observer classes.

## [2.8.0] - 2026-09-16

### Added
- Database Observer system for hooking into model lifecycles (creating, created, updating, updated, deleting, deleted, saving, saved).
- `Observer` abstract base class and `ObserverRegistry` for managing observer bindings.
- `#[ObservesModel]` PHP attribute for explicit, auto-discovered observer registration.
- `create:observer` console command to generate observer classes.

## [2.7.0] - 2026-09-10

### Removed
- Removed the unused `create:event` generator. Signals are string names with array payloads; executable listener classes continue to be generated with `create:listener`.

## [2.6.0] - 2026-09-10

### Added
- Added named-route URL generation through the `route()` function in Twig templates.
- Added container-resolved invokable signal listeners.
- Added HTTP lifecycle signals for received requests, handled responses, and occurred exceptions.
- Added console lifecycle signals with command names, exit codes, execution durations, and thrown exceptions.
- Added lifecycle signal constants and focused HTTP, console, and container-resolution regression tests.

## [2.5.1] - 2026-09-09

### Added
- Added the `view:clear` console command to remove compiled Twig templates while preserving the configured cache directory.
- Added `VIEW_CACHE` and `VIEW_CACHE_PATH` environment mappings for configuring Twig template caching.
- Added regression coverage for view-cache clearing, unsafe cache paths, and boolean environment-value conversion.

## [2.5.0] - 2026-09-02

### Added
- Added `SessionServiceProvider` to register `SessionManager` as an application-owned singleton.
- Added explicit `start()`, `isStarted()`, and `invalidate()` session lifecycle operations.
- Added session lifecycle and session-fixation regression tests.

### Changed
- Sessions now start lazily on the first operation instead of during `SessionManager` construction.
- Updated the `session()` helper to resolve the same container-owned `SessionManager` instance used by dependency injection.

### Security
- Added session invalidation that clears session data and rotates the session identifier.
- Verified that session identifier regeneration prevents session fixation while preserving authenticated session data.

### Upgrade Notes
- Initialize `Application` before calling `session()`; the helper now resolves its instance from the application container.

## [2.4.0] - 2026-07-28

### Added
- Added centralized configuration loading with ordered sources, recursive merging, immutable runtime snapshots, and cache fingerprints.
- Added typed configuration objects for application, cache, database, logging, mail, translation, and view services.
- Added configuration definitions, environment mappings, secret redaction, and extension through custom definitions.
- Added `config:cache`, `config:clear`, and `config:show` console commands.
- Added focused configuration architecture, lifecycle, cache, command, and lazy-service tests.
- Added `firebase/php-jwt` as an explicit runtime dependency.

### Changed
- Updated `Application` to bootstrap configuration before registering runtime providers.
- Updated runtime providers and services to consume container-owned typed configuration instead of reading project configuration directly.
- Made view and translation services resolve lazily through the application container.
- Expanded the internal architecture documentation for configuration precedence, immutability, caching, and dependency boundaries.

### Security
- Added redaction for sensitive configuration values shown through diagnostics and console output.

## [2.3.1] - 2026-07-18

### Added
- Added HTTP exception contracts and trace identifiers for error responses.
- Added application-boundary and exception-handler regression coverage.

### Changed
- Strengthened the application exception boundary with an independent emergency response when the configured exception handler fails.
- Improved exception rendering while preserving safe production responses.

## [2.3.0] - 2026-07-18

### Added
- Dedicated route registration, registry, matching, and matched-route dispatch components.
- Database relationship objects for `HasMany`, `HasOne`, `BelongsTo`, and `ManyToMany` relations.
- Table-driven eager loading and aggregate support backed by a relational registry.
- Pagination support for query results, including an expanded `Paginator` implementation.
- Fluent column selection support for `GreenQuery`.
- Container unit coverage for auto-wiring, service lifetimes, rebinding, defaults, circular dependencies, and failed-resolution recovery.

### Changed
- Refactored `Router` to delegate route registration, matching, and dispatch responsibilities to focused components.
- Expanded `Table` with automatic timestamp management and relation-aware querying.
- Improved include-query relation resolution and query-state handling.
- Made the service container the single source of truth for logging, drive, HTTP client, signals, authorization, and cache helpers.
- Kept legacy `*_set_instance()` helpers as deprecated container bindings for backward compatibility.

### Fixed
- Prevented resolved singletons from surviving a service rebind and ensured failed dependency resolutions always clean the circular-resolution stack.
- Resolved nested IQL relations declared through modern `relations()` methods, including relation DTO definitions.
- Added error-kernel unregistration so test and worker lifecycles restore their previous PHP error and exception handlers.

## [2.2.0] - 2026-07-11

### Added
- `GreenQuery` fluent query builder with condition, ordering, result-fetching, and aggregate operations.
- Query state management for composing and reusing database queries.
- Rate limiting with array and file stores, configuration publishing, and `ThrottleRequests` middleware.
- Routing middleware pipeline, route invoker, response normalizer, and policy middleware.
- Routing service provider for registering routing infrastructure with the application container.
- Relation loader registration and additional helpers for table-based models.

### Changed
- Refactored `Router` and `MiddlewareResolver` around the new routing pipeline.
- Expanded `Table` to integrate fluent queries and relation loading.
- Improved file cache path handling, directory creation, deletion, and cleanup behavior.
## [2.1.0] - 2026-06-29

### Added
- Cache manager with array, file, database, and Redis drivers.
- Policy-based authorization with policies, authorizers, policy attributes, and forbidden exceptions.
- Signal dispatcher and `SignalAware` support for application events.
- Named routes, URL generation, and routing policy checks.
- Database connection pooling and database-specific schema grammars for MySQL and SQLite.
- Model dirty tracking and automatic timestamp support.
- Console generators for authorizers, policies, events, and listeners.
- Service providers for authentication, caching, database connections, and signals.

### Changed
- Wired authentication, signals, caching, and routing helpers into the application bootstrap flow.
- Refactored schema compilation behind a database grammar abstraction.
- Expanded global helpers for caching, authorization, signals, and URL generation.

### Fixed
- Cleared PHP's file status cache after cache-file deletion to prevent stale existence checks.

## [2.0.0] - 2026-06-15

### Added
- Lightweight Dependency Injection Container (`Container`) with auto-wiring and singleton registration support.
- Service Provider system (`ServiceProvider` base class) to manage framework bootstrap logic cleanly.
- `ConfigRepository` to load and access nested configuration values using dot notation.
- Global helper functions `app()` and `config()`.
- Common utility methods to `Request` (such as `ip()`, `userAgent()`, `isSecure()`, `isAjax()`).
- Test helpers and `headers_sent()` guards to `Response`.
- Twig view template caching mechanism.

### Changed
- Refactored `Application` to extend `Container` and bootstrap services dynamically through Service Providers.
- Unified console (`Console\Kernel`) and HTTP kernel boot flows to use the centralized container boot sequence.
- Extracted routing middleware resolution logic into `AbstractResolver`.
- Wired `ExceptionHandler` as a core service bound to the container for customized global exception handling.
- Upgraded JSON encoding configuration flags in `JsonResponse` for better formatting and safety.

## [1.8.0] - 2026-06-06

### Added
- Debug dumper (Leaf), config stubs, and route resolvers.
- Table Gateway and Schema Blueprint classes for database query building and schema definition.

## [1.7.0] - 2026-05-31

### Added
- Database include query aggregation system with support for count, exists, sum, avg, min, and max operations.

## [1.6.0] - 2026-05-23

### Added
- HTTP connection client and driver architecture.
- JWT implementation and support.

## [1.5.2] - 2026-05-19

### Changed
- Refactored foundational `Application` and `Payload` classes.
- Updated base `Payload` validation class.

## [1.5.1] - 2026-05-17

### Added
- `TranslationClearCommand` for clearing translation caches.

## [1.5.0] - 2026-05-16

### Added
- Include Query Language (IQL) engine and Application bootstrap logic.
- Core `Application` class and global helper functions for logging, storage, and request handling.
- Drive storage abstraction with local and fake drivers.
- Comprehensive error handling and logging system including record normalization and driver support.
- Include Query Engine and relational loaders for flexible data eager loading.

## [1.4.0] - 2026-05-09

### Added
- CSRF protection with configuration, token management, and validation middleware.

## [1.3.0] - 2026-05-02

### Added
- Comprehensive translation system with support for providers, caching, pluralization, and locale resolution.

## [1.2.0] - 2026-04-11

### Added
- Migration commands and schema management (`feat(migrations)`).

## [1.1.1] - 2026-04-08

### Added
- Pagination support to `QueryBuilder` results.

## [1.1.0] - 2026-04-07

### Added
- Console commands and stubs for controller and model generation.

## [1.0.0] - 2026-04-05

### Added
- Initial release of the Green-Core framework.
