# Green Framework — Internal Core Architecture

> This document provides a deep, technical dive into the internal architecture of the Green Framework.  
> It is intended for core contributors, advanced developers, and anyone seeking to understand how the framework works under the hood.

---

## Table of Contents

1. [Why Green Exists](#1-why-green-exists)
2. [Bootstrap Process](#2-bootstrap-process)
   - [Configuration Architecture](#configuration-architecture)
3. [Application Lifecycle](#3-application-lifecycle)
4. [Request Lifecycle Diagram](#4-request-lifecycle-diagram)
5. [Service Container Internals](#5-service-container-internals)
6. [Router Internals](#6-router-internals)
7. [Middleware Pipeline Internals](#7-middleware-pipeline-internals)
8. [Validation Engine Internals](#8-validation-engine-internals)
9. [Error & Exception Handling](#9-error--exception-handling)
10. [Localization Engine](#10-localization-engine)
11. [Storage System Architecture (Drive)](#11-storage-system-architecture-drive)
12. [Connect Architecture (External HTTP APIs)](#12-connect-architecture-external-http-apis)
13. [ORM Architecture (Table Gateway & Data Mapper)](#13-orm-architecture-table-gateway--data-mapper)
14. [Session Management](#14-session-management)
15. [Cache System Architecture](#15-cache-system-architecture)
16. [Signal Dispatcher](#16-signal-dispatcher)
17. [Authentication Architecture](#17-authentication-architecture)
18. [Authorization Architecture](#18-authorization-architecture)
19. [Extensibility & Service Providers](#19-extensibility--service-providers)
20. [Performance Optimizations](#20-performance-optimizations)
21. [View System (Twig Integration)](#21-view-system-twig-integration)
22. [Security Internals (CSRF)](#22-security-internals-csrf)
23. [Queue Architecture](#23-queue-architecture)

---

## 1. Why Green Exists

Green was built with a distinct identity and philosophy, reacting against the trend of overly complex, "magical" frameworks. It is designed to be **framework as infrastructure, not an ecosystem prison**.

| Principle | What it means in practice |
|---|---|
| **Explicit over Magic** | Code does what it says. No hidden abstractions, no implicit behaviors, no surprise auto-resolution. |
| **Minimal Core** | Ship essential features without bloat. Don't try to solve every conceivable problem out of the box. |
| **Predictable Runtime Behavior** | Without a massive DI container resolving hundreds of dependencies behind the scenes, the runtime path of any request is linear and easy to trace. |
| **Extensibility without Massive Abstraction** | Extend the framework by passing instances to clear, domain-specific Managers — no complex Service Providers or compiler passes. |
| **Low Memory Overhead** | Separate DTOs (`Model`) from persistence logic (`Table Gateway`). Avoid container bootstrapping on every request. |
| **Framework as Infrastructure** | Green gives you tools. It does not lock you into an opinionated ecosystem you can never leave. |

### Architectural Approach

The framework employs a minimalist, explicit architecture. Unlike heavy frameworks that rely on pervasive service location and implicit discovery, Green opts for:

- **Direct instantiation** and explicit dependencies
- **Container-owned singletons** exposed through thin helper functions
- **Domain-specific managers** (`LogManager`, `DriveManager`, `ConnectManager`, `TranslatorManager`) that own driver selection while the application container owns their lifecycle

**Key Architectural Principles:**

- **Explicit Container Ownership** — `Application` extends the lightweight `Container` and is the single source of truth for framework service instances. Subsystem managers remain responsible for their own drivers and focused runtime behavior.
- **Data Mapper & Table Gateway ORM** — Strict separation between data container (`Model`) and database operations (`Table`).
- **Onion Middleware Pipeline** — HTTP requests flow through a functional pipeline of closures.
- **Reflection-Based Dispatch** — PHP's Reflection API injects dependencies and route parameters into controller methods.

---

## 2. Bootstrap Process

The framework bootstrapping is initiated in the [`Application`](../src/Application.php) class constructor.

```text
new Application(overrides, basePath, configDefinitions)
  ├── ConfigServiceProvider::bootstrap()
  │   ├── Build DefinitionRegistry
  │   ├── ConfigManager::load()
  │   ├── Bind narrow config contracts
  │   └── Bind immutable typed configuration objects
  ├── registerCoreProviders()
  ├── registerConfiguredProviders()
  ├── bootProviders()
  └── Resolve Router
```

1. **Configuration bootstrap** — [`ConfigServiceProvider`](../src/Providers/ConfigServiceProvider.php) assembles definitions and sources into a final read-only repository, then binds its read contract and typed settings before any runtime provider is registered.
2. **Core provider registration** — Fundamental services are bound without reading `$_ENV`, PHP config files, or global state directly.
3. **Configured provider registration** — Additional providers are read from the immutable [`ApplicationConfig`](../src/Config/Typed/ApplicationConfig.php).
4. **Provider boot** — Post-registration work runs after every binding exists. Examples include initializing Twig, installing error handlers, and publishing the configured `Translator`.

### Configuration Architecture

The configuration subsystem turns defaults, environment variables, project files,
cache snapshots, and test overrides into one immutable runtime
configuration. Runtime services never read `$_ENV`, call `getenv()`, or load
individual PHP files.

#### Design goals

- **One effective configuration snapshot** for the entire application.
- **Deterministic precedence** between configuration sources.
- **No configuration drift** between the repository and resolved singletons.
- **Narrow dependencies** through a read-only runtime contract.
- **Module extensibility** without editing `Application`.
- **Safe diagnostics** that redact credentials and tokens.
- **Production caching** with compatibility fingerprints.

Semantic configuration validation is intentionally not part of this release.
PHP sources must return arrays and mapped environment values are cast by their
source definitions, but domain constraints such as port ranges or email formats
remain the responsibility of the consuming subsystem. The proposed future design
will be addressed in a future configuration validation design.

#### Main components

| Component | Responsibility |
|---|---|
| [`ConfigServiceProvider`](../src/Providers/ConfigServiceProvider.php) | Composition root for the configuration subsystem. Creates the final read-only snapshot, then binds the read contract, manager, registry, redactor, cache, and typed configuration objects. |
| [`ConfigManager`](../src/Config/ConfigManager.php) | Loads the effective configuration once and exposes it after it is ready. |
| [`DefinitionRegistry`](../src/Config/DefinitionRegistry.php) | Aggregates defaults and environment mappings from registered modules. |
| [`ConfigDefinitionInterface`](../src/Config/Contracts/ConfigDefinitionInterface.php) | Contract implemented by every configuration module. |
| [`Loader`](../src/Config/Loader.php) | Executes configuration sources in precedence order and merges their results. |
| [`Repository`](../src/Config/Repository.php) | Stores the effective nested configuration and provides dot-notation access. It does not read files, environment variables, or cache files. |
| [`ConfigCache`](../src/Config/ConfigCache.php) | Writes and clears the generated PHP snapshot and verifies its definition fingerprint. |
| [`SecretRedactor`](../src/Config/Security/SecretRedactor.php) | Produces a safe diagnostic copy with passwords, secrets, tokens, API keys, and private keys masked. |

#### Source precedence

When no compatible cache exists, [`ConfigManager`](../src/Config/ConfigManager.php)
builds the snapshot in this order:

```text
Framework/module defaults
        ↓ overridden by
Mapped environment variables
        ↓ overridden by
Project config/*.php files
        ↓ overridden by
Application constructor overrides
```

The concrete source strategies are:

| Source | Purpose |
|---|---|
| [`ArraySource`](../src/Config/Sources/ArraySource.php) | Defaults and explicit runtime/test overrides. |
| [`EnvironmentSource`](../src/Config/Sources/EnvironmentSource.php) | Reads only explicitly mapped variables and casts supported scalar types. |
| [`PhpDirectorySource`](../src/Config/Sources/PhpDirectorySource.php) | Loads named arrays from the consumer application's `config/` directory. |
| [`PhpFileSource`](../src/Config/Sources/PhpFileSource.php) | Loads a compatible cache snapshot. |

Environment access is isolated in [`Environment`](../src/Config/Environment.php).
An environment variable has no effect unless a registered definition maps it to
a configuration key.

When a compatible cache exists, it replaces defaults, environment, and project
files as the base snapshot. Constructor overrides are still applied last:

```text
Compatible cached snapshot → constructor overrides
```

#### Merge semantics

[`Merger`](../src/Config/Merger.php) distinguishes maps from lists:

- associative arrays merge recursively;
- lists are replaced as complete values;
- scalar values replace previous values.

This prevents numeric arrays such as service providers or middleware from being
accidentally combined by index.

```php
// Defaults
['app' => ['providers' => [CoreProvider::class], 'locale' => 'en']]

// Override
['app' => ['providers' => [CustomProvider::class]]]

// Result: locale is retained, provider list is replaced
['app' => ['providers' => [CustomProvider::class], 'locale' => 'en']]
```

#### Definitions and module extension

Each configuration module implements
[`ConfigDefinitionInterface`](../src/Config/Contracts/ConfigDefinitionInterface.php):

```php
final class BillingConfigDefinition implements ConfigDefinitionInterface
{
    public function defaults(string $basePath): array
    {
        return ['billing' => ['currency' => 'USD']];
    }

    public function environmentMap(): array
    {
        return [
            'billing.currency' => ['env' => 'BILLING_CURRENCY'],
        ];
    }

}
```

It is registered at the composition boundary:

```php
$app = new Application(
    basePath: dirname(__DIR__),
    configDefinitions: [new BillingConfigDefinition()],
);
```

[`CoreDefinitions`](../src/Config/CoreDefinitions.php) registers the built-in
application, database, mail, and infrastructure definitions. Adding another
definition does not require editing `Application`, `ConfigManager`, or `Loader`.

#### Lifecycle and immutability

The manager enforces a small load-once lifecycle:

```mermaid
stateDiagram-v2
    [*] --> Unloaded
    Unloaded --> Ready: load()
    Ready --> [*]
```

Calling `load()` more than once or requesting the repository before it is ready
throws `ConfigurationException`. The repository has no mutation API; overrides
must therefore be supplied at the composition boundary:

```php
$app = new Application(
    configOverrides: ['app' => ['debug' => true]],
    basePath: dirname(__DIR__),
);
```

This construction model guarantees that a resolved `ConnectionPool`, mail
transport, logger, or cache manager cannot retain settings different from a
later-mutated repository snapshot.

#### Contracts and dependency direction

The subsystem follows Interface Segregation:

| Contract | Capability | Intended consumer |
|---|---|---|
| [`ConfigReaderInterface`](../src/Config/Contracts/ConfigReaderInterface.php) | `get`, `has`, `all` | Read-only consumers and diagnostic commands. |
| [`ConfigRedactorInterface`](../src/Config/Contracts/ConfigRedactorInterface.php) | Safe diagnostic transformation | `config:show` and observability tools. |

Infrastructure services normally receive immutable typed objects instead of the
whole repository:

```text
DatabaseServiceProvider  → DatabaseConfig → ConnectionPool
LogServiceProvider       → LoggingConfig  → LogManager
ViewServiceProvider      → ViewConfig     → Twig
ErrorServiceProvider     → ApplicationConfig → ExceptionHandler
TranslationServiceProvider → TranslationConfig → Translator
```

The available typed objects live under
[`Config/Typed`](../src/Config/Typed). This keeps configuration key knowledge at
the composition boundary and gives runtime services type-safe values.

#### Cache model

`config:cache` writes `bootstrap/cache/config.php` with:

```php
[
    '_meta' => [
        'format' => 1,
        'generated_at' => '...',
        'fingerprint' => '...',
    ],
    'config' => [
        // final read-only snapshot
    ],
]
```

The fingerprint covers registered definition classes, defaults, and environment
mappings. A cache generated for different definitions is ignored.
Writes use a temporary file, restrictive permissions where supported, and a
backup/restore activation sequence.

Configuration cache commands:

```text
green config:show
green config:cache
green config:clear
```

`config:show` always uses the redactor and never prints raw secret values.

#### Architectural enforcement

The configuration architecture is protected by automated tests:

- direct `$_ENV` and `getenv()` access is allowed only in `Config\Environment`;
- runtime code cannot resolve a string service named `config`;
- global application state is confined to `Application` and helper boundaries;
- source precedence, merge behavior, lifecycle transitions, cache fingerprints,
  and secret redaction are covered independently.

---

## 3. Application Lifecycle

1. **Capture** — The HTTP request is captured from PHP globals via [`Request::capture()`](../src/Http/Request.php).
2. **Handle** — The application entry point calls `Application::handle(Request)`.
3. **Dispatch** — The [`Router`](../src/Routing/Router.php) matches the HTTP method and URI against its compiled FastRoute dispatcher.
4. **Pipeline** — If matched, the Router merges global middlewares with route-specific middlewares and constructs a closure-based pipeline.
5. **Execution** — The request travels inward through the middlewares. At the core of the pipeline, the dispatcher uses Reflection to invoke the target controller method, automatically instantiating and injecting [`Payload`](../src/Http/Payload.php) classes (triggering validation) and the `Request` object.
6. **Response** — The controller returns data (array, string, or `Response` object). The pipeline normalizes this into a concrete [`Response`](../src/Http/Response.php) (e.g., [`JsonResponse`](../src/Http/JsonResponse.php)).
7. **Output** — `Response::send()` emits HTTP headers and content back to the client.

---

## 4. Request Lifecycle Diagram

```mermaid
sequenceDiagram
    participant Client
    participant App as Application
    participant Router
    participant Pipeline as Middleware Pipeline
    participant Controller
    participant Response

    Client->>App: HTTP Request
    App->>Router: dispatch(Request)
    Router->>Router: FastRoute Match
    alt Match Found
        Router->>Pipeline: runPipeline(middlewares, Request)
        Pipeline->>Pipeline: Execute Middlewares (Before)
        Pipeline->>Controller: Reflection Invoke & DI
        Controller->>Controller: Business Logic
        Controller-->>Pipeline: Return data/Response
        Pipeline->>Pipeline: Execute Middlewares (After)
        Pipeline-->>Router: Response Object
    else 404 / 405
        Router-->>Router: Generate Error Response
    end
    Router-->>App: Response Object
    App-->>Client: Response->send()
```

---

## 5. Service Container Internals

Green utilizes a lightweight, native Service Container to manage dependencies and perform auto-wiring. 
The [`Application`](../src/Application.php) itself extends the [`Container`](../src/Container/Container.php).

### Container Features

- **Bindings & Singletons**: Use `bind()`, `singleton()`, and `instance()` for explicitly defining how dependencies are resolved.
- **Auto-Wiring**: Uses PHP's `ReflectionClass` to automatically inject dependencies into class constructors.
- **Circular Dependency Detection**: Prevents infinite loops when resolving nested dependencies.
- **Safe Rebinding**: Replacing a binding clears any previously resolved singleton for that abstract type.
- **Failure Recovery**: Resolution state is cleaned in a `finally` block, so one failed build cannot cause a false circular-dependency error on a later attempt.

### Resolving Dependencies

Dependencies can be resolved explicitly via `$app->make(ClassName::class)` or the global `app(ClassName::class)` helper. Most commonly, dependencies are automatically injected into Controllers and Middlewares by the Router's pipeline using the Container's auto-wiring capabilities.

The Container is the single source of truth for framework services. Convenience helpers such as `drive()`, `connect()`, `signal()`, `authorizer()`, `cache()`, and `green_log()` resolve the same instances registered by their Service Providers:

```php
drive() === app(Drive::class); // true
cache() === app(CacheManager::class); // true
```

Legacy `*_set_instance()` functions remain available for backward compatibility, but are deprecated and now call `Application::instance()` instead of writing service objects into `$GLOBALS`. Application code should prefer constructor injection; tests may replace a service explicitly through `$app->instance()`.

---

## 6. Router Internals

The router is a lightweight, attribute-driven wrapper around [`nikic/fast-route`](https://github.com/nikic/FastRoute).

### Route Registration

Routes are declared directly on controller methods using PHP 8 Attributes. They can also be assigned a unique name for URL generation:

```php
#[Route('GET', '/users/{id}', [AuthMiddleware::class], name: 'users.show')]
public function show(Request $request, int $id): array
```

[`Router::registerRoutesFromController()`](../src/Routing/Router.php) delegates attribute scanning to [`RouteRegistrar`](../src/Routing/RouteRegistrar.php). The registrar uses `ReflectionClass` to find `#[Route]` attributes and stores the normalized route records in [`RouteRegistry`](../src/Routing/RouteRegistry.php), including named route paths used by URL generation.

### Routing Components

The public [`Router`](../src/Routing/Router.php) remains the facade for applications, but the routing internals are split by responsibility:

| Component | Responsibility |
|---|---|
| [`RouteRegistry`](../src/Routing/RouteRegistry.php) | Stores normalized route definitions and named route lookups. |
| [`RouteRegistrar`](../src/Routing/RouteRegistrar.php) | Scans controller attributes and registers one route record per HTTP method. |
| [`RouteMatcher`](../src/Routing/RouteMatcher.php) | Builds the FastRoute dispatcher, supports route cache generation, and matches incoming requests. |
| [`MatchedRouteDispatcher`](../src/Routing/MatchedRouteDispatcher.php) | Handles FastRoute match results, stamps route data onto the request, merges middleware, and invokes the matched route through the middleware pipeline. |

### URL Generation

The [`UrlGenerator`](../src/Routing/UrlGenerator.php) handles reverse-routing. By calling `route('users.show', ['id' => 5])`, the framework extracts the URI pattern, replaces placeholders, and builds the full URL automatically without hardcoding paths in views.

The same helper is available as a Twig function. Pass route parameters with Twig's mapping syntax:

```twig
<a href="{{ route('users.show', {id: user.id}) }}">View user</a>
```

### Dispatch Flow

1. [`RouteMatcher`](../src/Routing/RouteMatcher.php) compiles registered routes into a FastRoute dispatcher, using cached dispatchers when route caching is enabled.
2. The matcher returns the FastRoute result tuple (`NOT_FOUND`, `METHOD_NOT_ALLOWED`, or `FOUND`).
3. [`MatchedRouteDispatcher`](../src/Routing/MatchedRouteDispatcher.php) translates unmatched routes into `404`/`405` responses, or extracts the matched handler and URI parameters.
4. Route parameters and handler metadata are stored on the [`Request`](../src/Http/Request.php) for downstream middleware.
5. Global middleware, route middleware, and [`PolicyMiddleware`](../src/Routing/PolicyMiddleware.php) are merged and sent through [`MiddlewarePipeline`](../src/Routing/MiddlewarePipeline.php).
6. [`RouteInvoker`](../src/Routing/RouteInvoker.php) resolves the controller method, injects arguments, invokes it, and normalizes return types into a [`Response`](../src/Http/Response.php).

---

## 7. Middleware Pipeline Internals

The middleware pipeline implements the classic **Onion Architecture** using nested closures.

```mermaid
graph LR
    subgraph Pipeline
        M1[Middleware 1] --> M2[Middleware 2] --> M3[Middleware 3] --> C[Controller]
    end
    R[Request] --> M1
    C --> Res[Response]
    Res --> M3 --> M2 --> M1
```

Inside [`MiddlewarePipeline::send()`](../src/Routing/MiddlewarePipeline.php):

1. A **destination closure** is provided by [`MatchedRouteDispatcher`](../src/Routing/MatchedRouteDispatcher.php). It delegates the matched handler to [`RouteInvoker`](../src/Routing/RouteInvoker.php).
2. The middleware array is iterated in **reverse order** (`array_reverse`).
3. For each middleware, a new closure wraps the *previous* closure.
4. When the final pipeline executes, the request passes through each middleware's `handle($request, $next)` method, drilling down to the controller, then bubbling back up as a `Response`.

All middlewares implement [`MiddlewareInterface`](../src/Middleware/MiddlewareInterface.php):

```php
public function handle(Request $request, callable $next): Response;
```

---

## 8. Validation Engine Internals

Validation is encapsulated within the [`Http\Payload`](../src/Http/Payload.php) abstract class — serving as both a Form Request and a validated DTO.

### Lifecycle

```
Controller type-hints Payload subclass
  └── Router instantiates it with Request
        ├── prepareForValidation()   → Data sanitization hook
        ├── authorize()              → Authorization check (throws 403)
        └── validate()               → Respect\Validation rules
              └── On failure → throws ValidationException (422)
```

1. **Instantiation** — When `Router` detects a `Payload` type hint in a controller signature, it instantiates it, passing the current `Request`.
2. **`prepareForValidation()`** — Hook for pre-processing (e.g., trimming, normalizing file uploads).
3. **`authorize()`** — Returns `bool`. If `false`, throws a `403 Forbidden`.
4. **`validate()`** — Executes `Respect\Validation` rules defined in the `rules()` method.
5. **Exception** — On failure, throws [`ValidationException`](../src/Http/ValidationException.php) with structured errors. The global [`ExceptionHandler`](../src/Exceptions/ExceptionHandler.php) renders a `422 Unprocessable Entity` response (JSON or HTML).

---

## 9. Error & Exception Handling

The error system is designed to **never break application execution**, using a custom kernel and normalization layer.

### Architecture

```mermaid
graph TD
    A["Exception / PHP Error / Fatal Shutdown"] --> B("GreenErrorKernel")
    B --> C{"Normalize to ErrorRecord"}
    C --> D["LogManager"]
    D --> E{"Rate Limited / Deduped?"}
    E -- Yes --> F["Discard"]
    E -- No --> G["Dispatch to Drivers"]
    G --> H["FileLogger"]
    G --> I["DatabaseLogger"]
    B --> J["ExceptionHandler"]
    J --> K{"expectsJson()?"}
    K -- Yes --> L["JSON Error Response"]
    K -- No --> M["HTML Error Page"]
```

### Components

| Component | Role |
|---|---|
| [`GreenErrorKernel`](../src/ErrorHandling/GreenErrorKernel.php) | Central orchestrator. Idempotently registers `set_exception_handler`, `set_error_handler`, and `register_shutdown_function`. Includes `isHandling` loop prevention and `unregister()` to restore the previous PHP handlers when an application/test lifecycle ends. |
| [`ErrorRecord`](../src/ErrorHandling/ErrorRecord.php) | Immutable value object. Every error (exception, PHP warning, fatal) is normalized into a standardized shape: ID, message, trace, request context, fingerprint. |
| [`LogManager`](../src/Logging/LogManager.php) | Dispatches `ErrorRecord` to all eligible drivers. Features per-request **deduplication** (max N logs per fingerprint) and file-based **rate limiting** (max N per time window). |
| [`ExceptionHandler`](../src/Exceptions/ExceptionHandler.php) | Presentation layer. Renders JSON or HTML error responses. Stack traces are only exposed when the validated `ApplicationConfig::debug` value is enabled. |

### Logging Drivers

| Driver | Default Min Level | Output |
|---|---|---|
| [`FileLogger`](../src/Logging/Drivers/FileLogger.php) | `DEBUG` | Date-partitioned files: `green-YYYY-MM-DD.log` |
| [`DatabaseLogger`](../src/Logging/Drivers/DatabaseLogger.php) | `WARNING` | `error_logs` table via Doctrine DBAL |

---

## 10. Localization Engine

The translation engine is a multi-layered system designed for performance and complex pluralization — with first-class Arabic language support.

### Resolution Flow

```
Translator::get('messages.welcome', locale: 'ar_EG')
  └── FallbackChain::resolve()
        ├── Try 'ar_EG' across all providers
        ├── Try 'ar' across all providers
        ├── Try fallback_locale across all providers
        ├── Try default_locale across all providers
        └── Return raw key as last resort
```

### Components

| Component | Role |
|---|---|
| [`Translator`](../src/Translation/Translator.php) | Single entry point. Combines locale resolution, fallback, caching, interpolation, and pluralization. |
| [`FallbackChain`](../src/Translation/FallbackChain.php) | Chain of Responsibility. Builds a de-duplicated locale chain and queries providers in priority order. |
| [`Interpolator`](../src/Translation/Interpolator.php) | Variable substitution engine. Supports `:placeholder` and `{placeholder}` syntax in a single pass (no double-substitution). |
| [`PluralRuleFactory`](../src/Translation/Plural/PluralRuleFactory.php) | Returns language-specific plural rules. Ships with `EnglishPluralRule` and `ArabicPluralRule` (6 CLDR categories). |
| [`TranslatorManager`](../src/Translation/TranslatorManager.php) | Factory + fluent builder. Wires up providers, resolvers, cache, and plural rules. Also manages the global singleton for `t()` helper. |

### Providers

- [`JsonFileProvider`](../src/Translation/Provider/JsonFileProvider.php) — Reads from `lang/{locale}/` JSON files.
- [`DatabaseProvider`](../src/Translation/Provider/DatabaseProvider.php) — Reads from a `translations` database table.

### Locale Resolvers

Resolved via [`ChainLocaleResolver`](../src/Translation/Resolver/ChainLocaleResolver.php) (first non-null wins):
1. Custom resolvers → 2. [`RequestLocaleResolver`](../src/Translation/Resolver/RequestLocaleResolver.php) (header/query/cookie) → 3. [`SystemLocaleResolver`](../src/Translation/Resolver/SystemLocaleResolver.php) (default locale)

---

## 11. Storage System Architecture (Drive)

The `Drive` subsystem provides filesystem abstraction using the **Strategy pattern**.

### Architecture

```
Drive (injectable facade)
  └── DriveManager (registry + lazy resolver)
        ├── disk('local')  → LocalDriver
        ├── disk('public') → LocalDriver (different root)
        └── disk('s3')     → CustomDriver (via extend())
```

| Component | Role |
|---|---|
| [`Drive`](../src/Drive/Drive.php) | Primary injectable service. Delegates all operations to the configured default disk via `DriveManager`. |
| [`DriveManager`](../src/Drive/DriveManager.php) | Central disk resolver. Reads config, lazy-instantiates drivers, caches resolved instances, supports `extend()` for custom drivers and `fake()` for testing. |
| [`DriveDriverInterface`](../src/Drive/Contracts/DriveDriverInterface.php) | Contract for all storage drivers: `put`, `get`, `delete`, `exists`, `copy`, `move`, `files`, `readStream`, `writeStream`, etc. |
| [`PathValidator`](../src/Drive/PathValidator.php) | **Security-critical.** Normalizes paths and guards against directory traversal (`..`), null-byte injection (`\0`), control characters, and root escape via symlinks. Every driver MUST pass paths through `resolve()` before filesystem I/O. |
| [`FakeDriver`](../src/Drive/Drivers/FakeDriver.php) | In-memory driver for testing. Supports assertions like `assertExists()`. |

---

## 12. Connect Architecture (External HTTP APIs)

The framework's `Connect` subsystem provides a standardized wrapper for external HTTP service consumption, built on top of Guzzle. It encourages the use of **Service Objects** to encapsulate API logic.

---

## 13. ORM Architecture (Table Gateway & Data Mapper)

Green implements a database layer that rejects the Active Record pattern in favor of strict separation of concerns.

### Core Separation

| Layer | Class | Responsibility |
|---|---|---|
| **Data Container** | [`Model`](../src/Database/Model.php) | Pure DTO. Holds state, tracks `$original` vs `$changes` for dirty tracking, auto-manages `created_at`/`updated_at`, implements `JsonSerializable`. Contains **zero** database logic. |
| **Persistence** | [`Table`](../src/Database/Table.php) | Table Gateway. Handles all CRUD: `insert`, `update`, `delete`, `fetchById`, `fetchAll`, `paginate`, `include`. |
| **Connection Pool** | [`ConnectionPool`](../src/Database/ConnectionPool.php) | Manages multiple named DBAL connections concurrently. Allows switching databases seamlessly. |
| **Query Building** | Doctrine DBAL | `QueryBuilder` for composing SQL. |

### Fluent Query Layer

`Table::query()` returns [`GreenQuery`](../src/Database/Query/GreenQuery.php), a small wrapper around Doctrine DBAL's `QueryBuilder`. It keeps model hydration and eager-loading in the Table Gateway while giving application code a concise query surface:

```php
$users = $userTable->query()
    ->where('status', 'active')
    ->whereGroup(fn ($query) => $query
        ->where('role', 'admin')
        ->orWhere('score', '>=', 90)
    )
    ->latest()
    ->fetch();
```

The query layer is split into traits by responsibility:

| Trait | Responsibility |
|---|---|
| [`BuildsConditions`](../src/Database/Query/Traits/BuildsConditions.php) | `where`, `orWhere`, grouped conditions, list/null/range/like helpers. |
| [`OrdersQuery`](../src/Database/Query/Traits/OrdersQuery.php) | `orderBy`, `latest`, `oldest`, `limit`, `offset`. |
| [`FetchesResults`](../src/Database/Query/Traits/FetchesResults.php) | `fetch`, `paginate`, `first`, `firstRequired`, `chunk`, `chunkById`. |
| [`RunsAggregates`](../src/Database/Query/Traits/RunsAggregates.php) | `count`, `exists`, `sum`, `avg`, `min`, `max`. |

Column identifiers are validated before being interpolated into SQL, while values are bound as DBAL parameters. Query result methods delegate back to `Table::fetchFromBuilder()` or `Table::paginateFromBuilder()`, so pending eager loads, pagination hydration, and model hydration remain centralized in the Table Gateway.

`GreenQuery::paginate($perPage, $page, $withCount)` paginates the filtered query itself, preserving `where` conditions and ordering. When `$withCount` is `false`, [`Paginator`](../src/Pagination/Paginator.php) skips the `COUNT(*)` query and fetches one extra row internally to determine `has_next`.

See [Database and IQL](database-iql.html) for the user-facing API reference.

### Chunked Processing

For handling large datasets without exhausting server memory, [`Table`](../src/Database/Table.php) and [`GreenQuery`](../src/Database/Query/GreenQuery.php) provide two chunking strategies that keep memory consumption constant at $O(\text{chunk\_size})$:

1. **OFFSET-Based Chunking (`chunk`)**:
   - Iterates results using `OFFSET` and `LIMIT`.
   - Re-applies all pending includes and aggregations per batch.
   - Unsets models and rows explicitly between batches for prompt garbage collection.
   - Ideal for general batch processing:
   ```php
   $userTable->include('posts')->chunk(500, function (array $users, int $page) {
       foreach ($users as $user) {
           processUser($user);
       }
   });
   ```

2. **Keyset Cursor-Based Chunking (`chunkById`)**:
   - Paginates using keyset comparison (`WHERE column > :_chunk_last_id ORDER BY column ASC LIMIT :size`).
   - Guarantees $O(1)$ batch query performance across large or deep datasets, avoiding the $O(n)$ performance degradation of high `OFFSET` values.
   - Fully supports eager loading (`include`) per batch:
   ```php
   $userTable->query()->where('status', 'active')->chunkById(1000, function (array $users) {
       foreach ($users as $user) {
           dispatchSyncJob($user);
       }
   });
   ```

- Returning `false` from the callback in either method halts iteration immediately.
- Pending state (`pendingIncludes`, `pendingResolved`, `pendingAggregations`) is safely preserved across chunks and cleaned up upon loop completion.

### Schema Grammars

To support multiple database systems, Schema compilation is abstracted behind the [`GrammarFactory`](../src/Database/Schema/GrammarFactory.php). Operations like `createTable`, `addColumn`, and `dropTable` are dispatched to a specific Grammar (e.g., `MySqlGrammar`), ensuring SQL compatibility across dialects without bloating the Table layer.

### Database Observers

The ORM supports lifecycle event hooks via the `Observer` pattern. This allows you to decouple side-effects (like logging, validation, or cascading updates) from your controller or business logic.

- **Explicit Registration:** Observers are explicitly bound to a Model using the `#[ObservesModel(Model::class)]` attribute on the Observer class.
- **Hooks:** Available hooks include `creating`, `created`, `updating`, `updated`, `deleting`, `deleted`, `saving`, and `saved`.
- **Registry & Container:** `ObserverRegistry` resolves registered observers via the application container, allowing dependency injection in observer constructors.
- **Halt Execution:** Returning `false` from a `creating`, `updating`, `deleting`, or `saving` hook stops the persistence operation and returns `false` to the caller.

### Relation Engine & Eager Loading

The ORM solves the N+1 query problem through a **Strategy-based** relation engine.

```mermaid
graph LR
    T["Table::include('posts')"] --> RR["RelationRegistry"]
    RR --> RL{"RelationLoader Strategy"}
    RL --> H1["HasOneLoader"]
    RL --> HM["HasManyLoader"]
    RL --> BT["BelongsToLoader"]
    RL --> MM["ManyToManyLoader"]
    RL --> MT["MorphToLoader"]
    RL --> MMy["MorphManyLoader"]
    RL --> MO["MorphOneLoader"]
    H1 & HM & BT & MM & MT & MMy & MO --> SQL["Single WHERE IN (...) Query"]
    SQL --> Stitch["Stitch Models in Memory"]
```

- [`RelationRegistry`](../src/Database/Relations/RelationRegistry.php) — Maps relation types (`hasOne`, `hasMany`, `belongsTo`, `manyToMany`, `morphTo`, `morphMany`, `morphOne`) to concrete `RelationLoader` implementations.
- **Single Query Eager Loading** — When `->include('posts.comments')` is called, the `Table` gathers all foreign keys and delegates to the appropriate `RelationLoader`. The loader executes exactly **one** `WHERE IN (...)` query and stitches the results back in memory.
- **Polymorphic Loading** — `MorphToLoader` batches by type. It groups identical morph types and executes one `WHERE IN (...)` query per type, preventing N+1 queries. Types are safely resolved through the `MorphMap` registry.

### Polymorphic Relations

Polymorphic relations allow a model to belong to more than one other type of model on a single association. They require an explicit application-level mapping to prevent instantiation of arbitrary classes from database values.

- [`MorphAlias`](../src/Database/Attributes/MorphAlias.php) — Attribute placed on the Model to declare its alias (e.g. `#[MorphAlias('post')]`).
- [`MorphMap`](../src/Database/Relations/MorphMap.php) — Auto-discovers aliases from the `#[MorphAlias]` attributes, or acts as a manual registry override.
- [`MorphTo`](../src/Database/Relations/MorphTo.php) — DTO defining the parent side (e.g. `$comment->commentable`). It accepts a `models` array and auto-registers them.
- [`MorphMany`](../src/Database/Relations/MorphMany.php) — DTO defining the children side (e.g. `$post->comments`).
- [`MorphOne`](../src/Database/Relations/MorphOne.php) — DTO defining a single child side (e.g. `$user->image`).

Column names default to `{relation}_type` and `{relation}_id`. For example, a `commentable` relation looks for `commentable_type` and `commentable_id`.

### Defining Relations

Relations are defined on the Table class, keeping Models as pure DTOs. When the same relation name is declared in more than one format, the priority from highest to lowest is:

1. **`#[RelatesTo]` attribute — highest priority.** If an attribute defines the relation, it overrides definitions with the same name in both the `relations()` method and the `$relations` property. This is the recommended, type-safe format.
2. **`relations()` method — second priority.** If no attribute defines the relation, the value returned by this method overrides a definition with the same name in the `$relations` property. Use it for programmatic relation definitions.
3. **`$relations` property — lowest priority.** This legacy format supplies the baseline definition and is used only when neither an attribute nor the `relations()` method overrides that relation name.

After applying this precedence, `Table::resolveRelationDefaults()` fills any inferred keys and normalizes Relation DTOs into configuration arrays, ensuring the relation loader strategies and the IQL parser continue to operate on predictable data structures.

### Include Query Language (IQL)

The framework features a custom parser ([`IncludeQueryEngine`](../src/Database/IncludeQuery/IncludeQueryEngine.php)) for advanced API-driven eager loading:

```
->include('comments(limit:5,order:desc).author(select:id|name)')
```

Pipeline: **Raw String → Parse (AST) → Validate → Resolve (Closure constraints)**

The resolved closures modify the underlying `QueryBuilder` before the relation is fetched.

Nested validation resolves the related model's conventional Table class, reads its relation definitions without invoking the database-dependent Table constructor, converts any Relation DTOs or attributes to configuration arrays, and validates the child node recursively.

---

## 14. Session Management

The session layer is a thin, ergonomic wrapper around Symfony's `HttpFoundation\Session`.

| Component | Role |
|---|---|
| [`SessionManager`](../src/Session/SessionManager.php) | Wraps `Symfony\Component\HttpFoundation\Session\Session`. Starts lazily on first session operation and is shared through the application container. |

**Key operations:** `start()`, `isStarted()`, `get()`, `put()`, `has()`, `forget()`, `flush()`, `flash()`, `getFlash()`, `regenerateId()`, `invalidate()`.

Flash data uses Symfony's `FlashBag` — values are automatically removed after being read once.

---

## 15. Cache System Architecture

The cache layer uses the **Strategy pattern** to support multiple caching backends.

| Component | Role |
|---|---|
| [`CacheManager`](../src/Cache/CacheManager.php) | Central resolver. Reads config, lazy-instantiates drivers (File, Array, Database, Redis). |
| [`CacheDriverInterface`](../src/Cache/Contracts/CacheDriverInterface.php) | Contract for all stores: `get`, `put`, `forget`, `has`, `flush`. |
| [`RedisDriver`](../src/Cache/Drivers/RedisDriver.php) | High-performance memory cache utilizing `predis/predis`. |

The manager also provides a powerful `remember()` method that retrieves an item or executes a Closure to compute and store it in a single atomic flow.

---

## 16. Signal Dispatcher

Green implements a highly decoupled Signal Dispatcher.

### Architecture

```mermaid
graph LR
    D[SignalDispatcher] --> L1[Sync Listener]
    D --> L2[Sync Listener]
```

- **Explicit registration**: Register synchronous listeners with `signal()->listen('event.name', $listener, $priority)`. Lower priority numbers execute first.
- **Container-resolved listeners**: Invokable listener class names are resolved through the application container, including their constructor dependencies.
- **Global helper**: Emit a signal with `signal()->emit('user.registered', ['user' => $user])` and collect listener return values.
- **Propagation control**: Returning `false` from a listener stops dispatch to the remaining listeners.
- **SignalAware**: Classes can use the `SignalAware` trait to emit class-prefixed domain signals.

Framework lifecycle names are defined by `LifecycleSignals`: `request.received`, `request.handled`, `exception.occurred`, `command.starting`, and `command.finished`. HTTP payloads expose the request plus the resulting response or exception. Console payloads expose the command name, input, exit code, duration, and the thrown exception when applicable.

Signal dispatch is synchronous. The current implementation does not provide attribute-based listener discovery or an asynchronous queue.

---

## 17. Authentication Architecture

Green Auth is request-centered: authentication resolves the identity associated
with the current HTTP request and does not perform login, logout, persistence,
token issuance, or authorization.

```text
Request -> Authenticator -> Current identity -> Controller -> Authorizer
```

The [`Authenticator`](../src/Auth/Authenticator.php) contract contains one
method, `authenticate(Request $request): ?object`. Applications bind or compose a
session, JWT, API-key, or custom implementation without introducing guards or
user providers. [`Authenticate`](../src/Http/Middleware/Authenticate.php) invokes
that contract and optionally enforces the presence of an identity by throwing
`AuthenticationException` with HTTP status 401.

[`Auth`](../src/Auth/Auth.php) is a lightweight facade over the active
[`Request`](../src/Http/Request.php). The request is the single identity store:

- `auth()->user()` and `$request->user()` return the identical object.
- `auth()->id()` uses `Model::getPrimaryKeyValue()` or a conventional
  integer/string `id` property.
- `auth()->check()` and `auth()->guest()` expose authenticated/anonymous state.
- A resolved flag caches both identities and anonymous `null` results, preventing
  repeated persistence queries or token validation.
- The request records the authenticator class and optional explicit context.
  `resolve($request, $authenticator, 'admin')` distinguishes two contexts using
  the same implementation. Resolving the same request with a different context
  or class fails with HTTP 401, including when the
  first result was anonymous. Manually assigned identities do not satisfy an
  authentication middleware until its authenticator has resolved them.

At the start of `Application::handle()`, the `Auth` facade is attached to the
incoming request. The reference is released in a `finally` block after response
and exception handling, so consecutive requests in a long-running process cannot
inherit one another's identity. Nested dispatch restores the outer request and
identity. Payload objects share the source request's identity state so login or
logout changes remain visible through an already-created payload.

One `Application` instance supports sequential requests and synchronous nested
dispatch. Interleaved dispatch from separate PHP Fibers is rejected: the
container and application helpers are not Fiber-scoped. Concurrent workers
must use an independent `Application` instance for each execution context.

Authentication mechanisms are adapters. The skeleton defaults to its application
`SessionAuthenticator`; optional package `yasser-elgammal/green-auth-jwt` supplies
JWT cryptography and a JWT authenticator. Core has no JWT/OAuth dependency.
Green Key and OAuth2 resource servers can implement `Authenticator` directly and
compose `new Authenticate($adapter, context: 'integration')`. Select exactly one
adapter/context per route; no implicit credential fallback is performed.
`synchronizeUser($identity, Adapter::class, 'integration')` updates that same
context and rejects replacing another resolved context.

Breaking migration: `YasserElgammal\Green\Security\Jwt\JwtConfig` and `JwtService`
move to `YasserElgammal\Green\AuthJwt` in the optional package. Update imports,
install the package, bind its `IdentityResolverInterface` to an application
resolver, and register its `JwtServiceProvider` explicitly. Existing Core 3.0
constraints are not proof of compatibility with the extracted API: coordinate a
breaking Core release and adapter dependency constraints before publication.
No published version has been assumed by this working-tree migration.

---

## 18. Authorization Architecture

Authorization is structured around explicit questions and policies, avoiding implicit magic.

### Gate and Policies

| Component | Role |
|---|---|
| [`Authorizer`](../src/Auth/Authorizer.php) | The central Gate. You "ask" the Authorizer questions: `$auth->check('update', $post, $user)`. |
| [`Policy`](../src/Auth/Policy.php) | Domain-specific logic encapsulating authorization rules (e.g., `PostPolicy::update()`). |
| [`PolicyAttribute`](../src/Auth/PolicyAttribute.php) | Controller method attribute used by the router to enforce an ability before the action runs. |

### Controller Enforcement

Authorization can be explicitly enforced in controllers using Attributes:

```php
use YasserElgammal\Green\Auth\PolicyAttribute;

#[PolicyAttribute('update', 'post')]
public function edit(Request $request, int $id)
```
The first argument is the ability name. The second argument is the route parameter name or subject string passed to the Authorizer.

If the policy fails, the framework throws a `ForbiddenException` with HTTP status 403 before the controller method executes. `PolicyMiddleware` passes `auth()->user()` as the actor, keeping identity resolution in Green Auth while policy decisions remain in `Authorizer`.

Authorization can also be checked explicitly inside controllers:

```php
authorizer()->authorize('update', $post, $user);
```

---

## 19. Extensibility & Service Providers

Extensibility in Green is managed primarily through **Service Providers**.

### Service Providers

Providers extend the abstract [`ServiceProvider`](../src/Support/ServiceProvider.php) class and contain two lifecycle methods:

- `register()`: Bind things into the container. Do not execute any logic or resolve other services here.
- `boot()`: Execute post-registration setup after all providers have registered. It is intended for real bootstrap work, not for copying resolved services into global variables.

```php
class CustomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            MyServiceConfig::class,
            fn ($app) => MyServiceConfig::fromRepository(
                $app->make(ConfigReaderInterface::class),
            ),
        );

        $this->app->singleton(
            MyService::class,
            fn ($app) => new MyService($app->make(MyServiceConfig::class)),
        );
    }

    public function boot(): void
    {
        // Application setup logic
    }
}
```

This architecture ensures a clean, predictable bootstrapping phase. Domain managers (like `DriveManager` and `TranslatorManager`) can also be extended directly within the `boot()` method of a provider. Core helpers remain thin accessors over the Container, so `$app->make(Service::class)` and its corresponding helper cannot drift into different instances.

---

## 20. Performance Optimizations

Green keeps request startup predictable by loading configuration once, registering providers in a fixed order, and resolving shared services lazily from the application container. Singleton bindings prevent repeated construction of managers and infrastructure clients during one application lifecycle.

Production deployments can reduce repeated parsing and compilation work through two independent caches:

- **Configuration cache** compiles the merged configuration into one PHP file. The `config:cache` and `config:clear` commands manage it.
- **View cache** lets Twig store compiled templates under the configured `view.cache` path. The `view:clear` command removes those compiled templates.

Route matching can also use a compiled dispatcher cache. These caches contain derived data only and can be rebuilt from application configuration, route attributes, and Twig templates.

---

## 21. View System (Twig Integration)

[`View`](../src/View/View.php) provides the static application-facing entry point, while [`ViewRenderer`](../src/View/ViewRenderer.php) owns the Twig environment. The view service provider configures template paths, cache behavior, debugging, and automatic reload from the typed view configuration.

Framework helpers exposed to Twig include translation, CSRF, current-route inspection, and named-route URL generation. Named routes use Twig mapping syntax for parameters:

```twig
<a href="{{ route('users.show', {id: user.id}) }}">View user</a>
```

The function delegates to the same [`UrlGenerator`](../src/Routing/UrlGenerator.php) used by the PHP `route()` helper, so route definitions remain the single source of URL paths.

---

## 22. Security Internals (CSRF)

Green uses a session-backed double-token pair for CSRF protection. Templates generate the hidden fields through `csrf_field()`, and [`CsrfMiddleware`](../src/Http/Middleware/CsrfMiddleware.php) validates unsafe requests before they reach controllers.

```text
Template/Form                         Incoming Request
    |                                       |
    |                                       |

    ▼                                     ▼
csrf_field() → CsrfTokenManager     CsrfMiddleware
    │              │                      │
    │         generate()              validate(id, token)
    │              │                      │
    │         Store in Session        hash_equals() check
    │         (with TTL + max cap)        │
    │              │                  Consume token (single-use)
    ▼              ▼                      │
  Hidden        Session                   ▼
  Inputs        Storage              Pass or throw
                                     TokenMismatchException
```

| Component | Role |
|---|---|
| [`CsrfMiddleware`](../src/Http/Middleware/CsrfMiddleware.php) | Intercepts all non-safe HTTP methods (POST, PUT, DELETE, PATCH). Skips configurable exception paths. |
| [`CsrfTokenManager`](../src/Security/Csrf/CsrfTokenManager.php) | Generates cryptographic token pairs (`random_bytes`). Validates with timing-safe `hash_equals()`. Tokens are single-use (consumed on validation). |
| [`CsrfConfig`](../src/Security/Csrf/CsrfConfig.php) | Configurable TTL (default: 30min), max active tokens (default: 50), session key, input/header names, and exception paths. |

---

## 23. Queue Architecture

The Queue subsystem follows Green's philosophy of explicit dependency injection and clear domain managers, rejecting implicit global state and excessive magic (e.g., no Facades, no `ShouldQueue` markers).

### Architecture

```mermaid
graph TD
    A[Controller / Command] -->|Constructor Injection| B(QueueManager)
    B -->|push| C{Driver: Database / Sync}
    C -->|Stores / Executes| D[Job Data]
    E[Worker] -->|Constructor Injection| B
    E -->|pop & handle| C
    E -->|terminal failure| Q[Green Queue Quarantine]
    Q -->|queue:revive| C
```

| Component | Role |
|---|---|
| [`QueueManager`](../src/Queue/QueueManager.php) | Central entry point. Manages connection resolution and payload serialization (`encode`/`decode`). |
| [`QueueDriverInterface`](../src/Queue/Contracts/QueueDriverInterface.php) | Contract for queue stores (`push`, `pop`, `delete`, `release`). |
| [`JobInterface`](../src/Queue/Contracts/JobInterface.php) | Explicit contract for all jobs (`handle`, `maxAttempts`, `retryDelay`). |
| [`Worker`](../src/Queue/Worker.php) | Pulls jobs and produces one explicit [`QueuePulse`](../src/Queue/QueuePulse.php) per heartbeat. |
| [`QuarantineDriverInterface`](../src/Queue/Contracts/QuarantineDriverInterface.php) | Optional durable-driver capability for atomically isolating, inspecting, reviving, and discarding exhausted jobs. |
| [`DatabaseDriver`](../src/Queue/Drivers/DatabaseDriver.php) | Uses reclaimable leases rather than permanent reservations. An abandoned reservation becomes eligible after `lease_seconds`. |

### Design Decisions

- **No Dispatcher / Bus:** `QueueManager` directly proxies jobs to the selected driver.
- **No Payload Class:** Serialization logic (`class` name and serialized object) is handled internally by the `QueueManager`, keeping the database schema generic.
- **Explicit Jobs:** Jobs must implement `JobInterface`. There is no magic `ShouldQueue` trait.
- **Constructor Injection:** The system expects you to inject `QueueManager` and `Worker` where needed (Controllers, Console Commands), rather than resolving them from a global helper or `$app` container.
- **Pulse, not hidden state:** `Worker::pulse()` returns `idle`, `completed`, `deferred`, `quarantined`, or `discarded`, including the relevant identifiers and attempt metadata. The legacy boolean `processNext()` remains available.
- **Green Queue Quarantine:** Exhausted jobs on capable drivers are never silently deleted. The live-row removal and quarantine insert occur in one database transaction with a stable error fingerprint.
- **Leased claims:** Database jobs abandoned by a crashed worker are reclaimable after the configured lease, within the job's attempt limit. A worker that loses its reservation reports `lease_lost` when it tries to acknowledge, release, or quarantine the job. Applications should set `lease_seconds` above their longest expected job runtime.
- **Acknowledgement boundary:** A storage failure while acknowledging successful work is not counted as an application failure and does not consume the job's recovery policy.

### Dispatching a Job

```php
use YasserElgammal\Green\Queue\QueueManager;

class UserController
{
    public function __construct(private readonly QueueManager $queue) {}

    public function store()
    {
        // Explicit dispatch via the manager
        $this->queue->dispatch(new SendWelcomeEmail($user));
    }
}
```

### Operating Quarantine

The database connection uses `queue_jobs` for live work and `queue_quarantine`
for isolated work by default. Before starting updated workers, add
`database/migrations/2026_12_07_000001_install_green_queue_quarantine.php`
to the application and run `php green migrate`:

```php
<?php

use YasserElgammal\Green\Database\Migrations\Migration;
use YasserElgammal\Green\Queue\Migrations\CreateQueueQuarantineTable;

final class InstallGreenQueueQuarantine extends Migration
{
    public function up(): void
    {
        (new CreateQueueQuarantineTable())->up();
    }

    public function down(): void
    {
        (new CreateQueueQuarantineTable())->down();
    }
}
```

Keep the existing `queue_jobs` table on upgrades. For a fresh installation,
register `CreateQueueJobsTable` in the same way. Run the migration against
the database used by the queue connection. Adapt the migration if you configured
a custom quarantine table name.

Inspect and revive records explicitly:

```shell
php green queue:quarantine --connection=database
php green queue:quarantine --connection=database --queue=emails --limit=20
php green queue:revive 17 --connection=database
php green queue:revive 17 --connection=database --queue=priority
```

`revive` creates a new live identifier, resets the attempt count, and removes
the quarantine record in the same transaction. Quarantine records retain the
original payload, job type, error type/message, attempt count, time, and a
SHA-256 failure fingerprint for grouping recurring faults.

---

## 21. Mail Subsystem Architecture

The `Mail` subsystem provides an expressive, fluent interface for sending emails with native Twig template rendering, backed by Symfony Mailer.

### Architecture

```
mailer() / Mailer (injectable service)
  └── PendingMail (fluent builder)
        ├── view('template', data) → Twig via View::render()
        ├── to() / cc() / bcc() / replyTo()
        ├── subject() / html() / text()
        └── attach() / attachData()
  └── Transport (SMTP via DSN, or ArrayTransport for testing)
```

| Component | Role |
|---|---|
| [`MailerInterface`](../src/Mail/MailerInterface.php) | Primary mailer contract: `to`, `from`, `view`, `send`, `raw`, `fake`. |
| [`Mailer`](../src/Mail/Mailer.php) | Central service registered as a singleton. Manages Symfony Mailer instance, default SMTP transport from `MailConfig`, and in-memory test transport. |
| [`PendingMail`](../src/Mail/PendingMail.php) | Fluent builder for composing recipients, subjects, Twig views (`view()`), text alternatives (`textView()`), attachments, and Symfony Email hooks (`with()`). |
| [`ArrayTransport`](../src/Mail/Transports/ArrayTransport.php) | In-memory transport for testing that records sent messages and offers assertions (`hasSentTo`, `emails`, `count`). |
| [`MailServiceProvider`](../src/Providers/MailServiceProvider.php) | Binds `Mailer` and `MailerInterface` to the application container. |
| `mailer()` | Global helper function resolving `Mailer` or returning a `PendingMail` when passed a recipient. |

### Sending an Email with Twig Template

```php
// Using the mailer() helper:
mailer('user@example.com', 'Jane Doe')
    ->subject('Welcome to Green Framework')
    ->view('emails/welcome', ['user' => $user])
    ->send();

// Or starting fluently from view:
mailer()
    ->to('user@example.com')
    ->subject('Password Reset')
    ->view('emails/reset-password', ['token' => $token])
    ->textView('emails/reset-password-text', ['token' => $token])
    ->send();
```

### Testing Emails

```php
$fake = mailer()->fake();

// Execute action that sends mail...

$this->assertCount(1, $fake);
$this->assertTrue($fake->hasSentTo('user@example.com'));
```
```


### Model attribute getters and setters

Models remain DTOs; Table / GreenQuery own all persistence. Define protected,
non-static methods accepting one stored/incoming value:

```php
protected function setEmail(?string $value): ?string
{
    return $value === null ? null : strtolower(trim($value));
}

protected function getFullName(?string $value): ?string
{
    return $value === null ? null : ucwords($value);
}
```

`first_name` resolves to `getFirstName` / `setFirstName`. Resolution (including
missing hooks) is cached per concrete model class and attribute; inherited
protected hooks work. Public/private/static methods and framework metadata
methods are not hooks. No Attribute object or service resolution is involved.

Setters run on construction, `fill()`, `set()`, and property assignment before
raw state is stored and compared for dirtiness. Getters run on existing
attributes through `get()`, property reads, `toArray()`, and JSON serialization.
They do not run for missing attributes or create computed output keys. Null is
passed to hooks, so declare nullable parameters when null is supported.
Without hooks, existing null/default and missing-attribute behavior remains.
`isset()` continues to check raw presence. Hooks must be pure transformations:
they must not query, load relations, persist, perform I/O, or mutate model state.
The framework adds no such side effects; application hook bodies remain the
application author's responsibility.

Database hydration uses `fillRaw()` and `syncOriginal()` to preserve persisted
values exactly and bypass setters. Explicit application assignments still use
setters. `getOriginal()`, dirty tracking, primary-key lookup, and `toRawArray()`
use stored values without getters. Table inserts use `toRawArray()`; updates use
raw dirty values. Generated database primary keys bypass setters as well.
Consequently, formatting a value for output cannot change persistence state.
`fillRaw()` merges values without resetting the original snapshot; use
`syncOriginal()` explicitly when establishing a baseline.

Relation loaders attach already fetched values with `setRelation()` in the
existing attribute storage. Loaded relations take precedence over hooks,
including null and empty arrays, and serialize recursively as before. Custom
relation loaders should use this method too. Reading attributes never initiates
relation loading. No migration is required for models without hooks; existing
protected single-argument get/set methods matching attribute names now opt into
this convention and should be reviewed when adopting the feature.


---

## 24. Scheduling Subsystem Architecture

The `Scheduling` subsystem (`src/Scheduling`) provides explicit, code-first task scheduling without implicit file discovery.

### Architecture

| Component | Role |
|---|---|
| [`Schedule`](../src/Scheduling/Schedule.php) | Application-owned singleton registry for registering callbacks (`call()`), console commands (`command()`), and queue jobs (`job()`). |
| [`ScheduledTask`](../src/Scheduling/ScheduledTask.php) | Fluent task definition holding the 5-field cron expression, timezone, `when()`/`skip()` predicates, and `withoutOverlapping()` lock settings. |
| [`CronExpression`](../src/Scheduling/CronExpression.php) | Self-contained 5-field cron parser (`minute hour day-of-month month day-of-week`) with `isDue()` and `nextRunDate()`. |
| [`ScheduleRunner`](../src/Scheduling/ScheduleRunner.php) | Evaluates due tasks for an explicit `DateTimeImmutable`, enforces `MutexInterface`, isolates failures per task, and emits `LifecycleSignals`. |
| [`MutexInterface`](../src/Scheduling/Contracts/MutexInterface.php) | Narrow lock contract implemented by [`CacheMutex`](../src/Scheduling/Mutex/CacheMutex.php) (best-effort single-host cache lock) and [`InMemoryMutex`](../src/Scheduling/Mutex/InMemoryMutex.php). |
| [`SchedulingServiceProvider`](../src/Providers/SchedulingServiceProvider.php) | Registers `MutexInterface`, `Schedule`, and `ScheduleRunner` as application singletons. |
| `schedule:run` / `schedule:list` | Console commands registered in [`Console\Kernel`](../src/Console/Kernel.php) for running due tasks and inspecting the schedule. |

### Registering Scheduled Tasks

Inject `Schedule` in an application service provider's `boot()` method:

```php
use YasserElgammal\Green\Scheduling\Schedule;
use YasserElgammal\Green\Support\ServiceProvider;

final class AppScheduleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule->command('view:clear')
            ->dailyAt('03:00')
            ->timezone('Africa/Cairo')
            ->withoutOverlapping()
            ->description('Clear compiled Twig templates');
    }
}
```
