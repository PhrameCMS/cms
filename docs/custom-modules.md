# PhrameCMS — Custom Module Extension Specification

This document is the authoritative specification for authoring, packaging, securing, and testing custom modules in **PhrameCMS**. Every interface, constant, method signature, and invariant below reflects the merged contracts across `phramecms/core`, all 13 official modules (`logging`, `database`, `config`, `routing`, `user`, `entity`, `theme`, `form`, `proposal`, `api`, `mcp`, `cli`, `admin`), and `phramecms/skeleton`.

---

## 1. When to Use Config-Driven Entities vs. Custom PHP Modules

PhrameCMS separates **declarative content modeling** from **custom PHP behavior**. Prefer config-driven modeling whenever possible, and author a custom PHP module only when you need custom runtime logic or extension points.

### Use Config-Driven Entities (Zero PHP Code) When:
- Defining or evolving content structures via operations (`./bin/phrame op:run`, MCP `tools/call`, or `/admin/schema`):
  - `entity_type.create` — create or update an entity type (e.g., `content`, `catalog`)
  - `bundle.create` — create or update a bundle with default workflow state and `label_template`
  - `field_storage.create` — define reusable field storage using built-in types (`string`, `text`, `integer`, `float`, `boolean`, `datetime`, `json`, `slug`, `url`, `email`, `color`, `entity_reference`)
  - `field_instance.attach` — attach fields with labels, descriptions, `required`, `default_value`, `constraints`, and `api_visible`
- Managing editorial workflows (`draft` -> `in_review` -> `published` -> `archived`), RBAC roles/users, scoped AI agent tokens, Admin appearance (`admin.settings`), or Git-tracked configuration sync (`config/sync/`).
- Every config-driven entity immediately gains JSON:API endpoints (`/api/v1/content/{entity_type}/{bundle}`), OpenAPI 3.1 schema definitions, MCP tools/resources, CLI access, and `/admin/content` CRUD forms with zero PHP code.

### Author a Custom PHP Module (`ModuleInterface`) When:
- Exposing custom domain **Operations** through `OperationBus` (automatically surfaced across CLI, MCP, and Change Proposals).
- Subscribing to **domain events** (`EntityPreSaveEvent`, `EntityPostSaveEvent`, `ConfigChangedEvent`, etc.) or mutating schemas/specs via **Alter events** (`BundleSchemaAlterEvent`, `OpenApiAlterEvent`).
- Managing custom relational **database tables** (`SchemaInstallerInterface`).
- Introducing new structured **Field Types** (`FieldTypeInterface`) and/or custom **form widgets** (`FieldFormWidgetInterface`).
- Adding custom **HTTP endpoints**, **PSR-15 middleware**, **public site or Admin UI themes / Twig namespaces / static assets / template filters**, **Admin pages / navigation / dashboard widgets**, **CLI commands**, **config schemas**, or **read-only MCP resources**.

---

## 2. Module Lifecycle & DI Container

### `ModuleInterface` Contract

Every official and custom module implements `PhrameCms\Core\Contract\ModuleInterface`:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use Psr\Container\ContainerInterface;

interface ModuleInterface
{
    public function name(): string;

    /** @return list<string> */
    public function dependencies(): array;

    public function register(ContainerBuilderInterface $builder): void;

    public function boot(ContainerInterface $container): void;
}
```

### Topological Resolution & Multi-Phase Boot

When `new PhrameCms\Core\Kernel($modules)` is constructed, `PhrameCms\Core\Module\ModuleResolver::resolve()` orders all modules using **Kahn's algorithm with a `SplMinHeap`** keyed by registration index:

- Dependencies always execute before dependents.
- Among modules whose dependencies are satisfied simultaneously, original declaration order is preserved deterministically.
- Empty or duplicate module names throw `PhrameCms\Core\Exception\CoreException`.
- Unregistered dependencies throw `PhrameCms\Core\Exception\MissingDependencyException`.
- Cycles throw `PhrameCms\Core\Exception\CircularDependencyException` containing the exact cycle path.

`Kernel::boot()` then runs an idempotent multi-phase lifecycle (re-entrant `boot()` calls throw `CoreException`; calling `boot()` again after completion is a safe no-op):

1. **Register phase**: Core registers `Kernel` plus built-in fallback defaults at `ContainerBuilderInterface::PRIORITY_FALLBACK` (`-1000`) for `ClockInterface`, `ListenerProviderInterface`, `EventDispatcherInterface`, `SchemaValidatorInterface`, `IdempotencyStoreInterface`, `AuditLoggerInterface`, `LogContextStoreInterface`, `LoggerChannelFactoryInterface`, `LoggerInterface`, `OperationRegistry`, and `OperationBus` (`PolicyEnforcerInterface` is intentionally left unbound so authorization fails closed unless a module registers one). Then `$module->register($builder)` runs for each module in topological order.
2. **Alter phase (optional)**: For every module implementing `PhrameCms\Core\Contract\ContainerAlterModuleInterface` (an opt-in extension of `ModuleInterface`), `$module->alter($builder)` runs in topological order after all `register()` calls have completed and before the container is built.
3. **Build & Boot phase**: `$builder->build()` compiles bindings, priorities, tags, and decorators into an immutable `PhrameCms\Core\Container\Container` (implementing `PhrameCms\Core\Contract\TaggedContainerInterface`), and `$module->boot($container)` runs for each module in topological order.

Official module names for `dependencies()`:

| Module Class | Dependency Name Constant / Value |
| :--- | :--- |
| `PhrameCms\Logging\LoggingModule` | `LoggingModule::NAME` (`'phrame.logging'`) |
| `PhrameCms\Database\DatabaseModule` | `DatabaseModule::NAME` (`'phrame.database'`) |
| `PhrameCms\Config\ConfigModule` | `ConfigModule::NAME` (`'phrame.config'`) |
| `PhrameCms\Routing\RoutingModule` | `RoutingModule::NAME` (`'phrame.routing'`) |
| `PhrameCms\User\UserModule` | `UserModule::NAME` (`'phrame.user'`) |
| `PhrameCms\Entity\EntityModule` | `EntityModule::NAME` (`'phrame.entity'`) |
| `PhrameCms\Theme\ThemeModule` | `ThemeModule::NAME` (`'phrame.theme'`) |
| `PhrameCms\Form\FormModule` | `FormModule::NAME` (`'phrame.form'`) |
| `PhrameCms\Proposal\ProposalModule` | `ProposalModule::NAME` (`'phrame.proposal'`) |
| `PhrameCms\Api\ApiModule` | `ApiModule::NAME` (`'phrame.api'`) |
| `PhrameCms\Mcp\McpModule` | `McpModule::NAME` (`'phrame.mcp'`) |
| `PhrameCms\Cli\CliModule` | `'phrame.cli'` |
| `PhrameCms\Admin\AdminModule` | `AdminModule::NAME` (`'phrame.admin'`) |

### DI Container Ergonomics: `autowire()`, `getTyped()`, `taggedAs()`

`PhrameCms\Core\Contract\ContainerBuilderInterface` provides registration, override, decoration, and inspection primitives:

- Priority constants: `PRIORITY_FALLBACK = -1000` (core defaults), `PRIORITY_DEFAULT = 0` (standard module bindings), and `PRIORITY_OVERRIDE = 100` (explicit custom overrides). Higher priority always wins regardless of module registration order; equal-priority ties remain last-write-wins.
- `singleton(string $id, callable|string $factory, array $tags = [], int $priority = self::PRIORITY_DEFAULT): void` — shared service (closure receives `Container`, or zero-arg class-string).
- `factory(string $id, callable|string $factory, array $tags = [], int $priority = self::PRIORITY_DEFAULT): void` — new instance per `get()`.
- `alias(string $alias, string $target, int $priority = self::PRIORITY_DEFAULT): void` — maps an interface or alias ID to a target service ID.
- `tag(string $id, string $tag, int $priority = 0): void` — attaches a tag with explicit priority (higher priority resolves first; ties preserve registration order).
- `untag(string $id, string $tag): void` — removes a service ID from a tag (safe no-op if absent).
- `autowire(string $class, array $tags = [], bool $shared = true, int $priority = self::PRIORITY_DEFAULT): void` — registers a concrete `class-string` under its own FQCN and resolves constructor parameters via reflection:
  1. Named non-builtin class/interface type present in the container (`$container->has($paramType)`) -> resolved from the container.
  2. Otherwise, if the parameter has a default value -> uses the default value.
  3. Otherwise, if the parameter is typed and nullable -> passes `null`.
  4. Otherwise -> throws `PhrameCms\Core\Exception\ContainerException`.
- `decorate(string $id, callable $decorator, int $priority = self::PRIORITY_DEFAULT): void` — registers a chainable decorator receiving `($inner, $container)` (`mixed`, `TaggedContainerInterface`) compiled at `build()` time. Higher-priority decorators wrap outermost (execute first when called); ties wrap in registration order. Decorating an alias wraps **only that alias** (leaving sibling aliases and the underlying concrete service intact) and preserves the target's `shared` semantics. Decorating an unregistered service ID fails fast with `ContainerException` at `build()`.
- `has(string $id): bool` — returns whether `$id` is registered as a definition or resolves through an acyclic alias chain to one.

`PhrameCms\Core\Contract\TaggedContainerInterface` (extends `Psr\Container\ContainerInterface`) provides type-safe resolution helpers:

- `tagged(string $tag): iterable` — returns tagged services in descending priority order.
- `getTyped(string $id, string $type): object` — resolves `$id`, asserts `$service instanceof $type` (throwing `ContainerException` on mismatch), and narrows static return type to `T`.
- `taggedAs(string $tag, string $type): array` — returns `list<T>` in descending priority order, asserting every service implements `$type`.

```php
<?php

declare(strict_types=1);

namespace Acme\Catalog;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use Psr\Container\ContainerInterface;

final readonly class CatalogModule implements ModuleInterface
{
    public const string NAME = 'acme.catalog';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [DatabaseModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(CatalogRepository::class);
        $builder->autowire(CatalogSchemaInstaller::class, [SchemaInstallerInterface::SERVICE_TAG]);
        $builder->autowire(CatalogSyncOperation::class, [OperationRegistry::OPERATION_TAG]);
    }

    public function boot(ContainerInterface $container): void
    {
        if ($container instanceof TaggedContainerInterface) {
            $repo = $container->getTyped(CatalogRepository::class, CatalogRepository::class);
            $installers = $container->taggedAs(
                SchemaInstallerInterface::SERVICE_TAG,
                SchemaInstallerInterface::class,
            );
        }
    }
}
```

### Overriding, Decorating & Altering Services

Modules never need to rely on fragile array ordering or add artificial hard `dependencies()` on optional modules (such as `UserModule`) just to replace or wrap a service:

1. **Order-independent replacement (`priority: ContainerBuilderInterface::PRIORITY_OVERRIDE`):**
   Pass `priority: ContainerBuilderInterface::PRIORITY_OVERRIDE` (`100`) to `singleton()`, `factory()`, `autowire()`, or `alias()`. Even if your module runs before `UserModule` or `LoggingModule`, their `PRIORITY_DEFAULT` (`0`) bindings will not overwrite your higher-priority binding — and it still works cleanly on sites where `UserModule` is not installed.

   ```php
   $builder->singleton(CustomAuditLogger::class, CustomAuditLogger::class);
   $builder->alias(
       AuditLoggerInterface::class,
       CustomAuditLogger::class,
       priority: ContainerBuilderInterface::PRIORITY_OVERRIDE,
   );
   ```

2. **Wrapping without replacing storage (`$builder->decorate()`):**
   When you want to augment whatever implementation wins for an interface — for example, forwarding audit records to an external SIEM while keeping `UserModule`'s `DatabaseAuditLogger` and `audit.list` (`AuditRepositoryInterface`) intact — use `decorate()`. Because alias decoration is scoped to the decorated alias, `AuditRepositoryInterface` continues resolving the unwrapped `DatabaseAuditLogger`:

   ```php
   $builder->decorate(
       AuditLoggerInterface::class,
       static fn(AuditLoggerInterface $inner, TaggedContainerInterface $container): AuditLoggerInterface =>
           new SiemAuditLoggerDecorator(
               inner: $inner,
               client: $container->getTyped(SiemClient::class, SiemClient::class),
           ),
       priority: 0, // higher priority wraps outermost (runs first)
   );
   ```

3. **Post-register inspection & tag alteration (`ContainerAlterModuleInterface`):**
   Implement `PhrameCms\Core\Contract\ContainerAlterModuleInterface` (extending `ModuleInterface`) when you need to inspect the finalized registrations via `$builder->has(...)` (for conditional fallbacks or conditional decoration of optional modules) or remove a service from a tag via `$builder->untag(...)`:

   ```php
   use PhrameCms\Core\Contract\ContainerAlterModuleInterface;
   use PhrameCms\Core\Contract\ContainerBuilderInterface;
   use PhrameCms\Routing\HttpKernel;

   final readonly class CustomSecurityModule implements ContainerAlterModuleInterface
   {
       public function name(): string { return 'acme.security'; }
       public function dependencies(): array { return []; }
       public function register(ContainerBuilderInterface $builder): void {}

       public function alter(ContainerBuilderInterface $builder): void
       {
           // Conditionally decorate an optional service only if present
           if ($builder->has(SomeOptionalServiceInterface::class)) {
               $builder->decorate(
                   SomeOptionalServiceInterface::class,
                   static fn(SomeOptionalServiceInterface $inner): SomeOptionalServiceInterface =>
                       new WrappingService($inner),
               );
           }

           // Remove a tagged middleware registered by another module
           $builder->untag(UnwantedMiddleware::class, HttpKernel::MIDDLEWARE_TAG);
       }

       public function boot(\Psr\Container\ContainerInterface $container): void {}
   }
   ```

---

## 3. Authoritative Service Tag Reference (All 20 Tags)

All 20 official service tags are discovered automatically by their owning module during container construction or boot.

| # | Tag String | Constant | Interface FQCN | Package |
| :-: | :--- | :--- | :--- | :--- |
| 1 | `phrame.operation` | `PhrameCms\Core\Operation\OperationRegistry::OPERATION_TAG` | `PhrameCms\Core\Contract\OperationInterface` | `phramecms/core` |
| 2 | `phrame.event_subscriber` | `PhrameCms\Core\Contract\EventSubscriberInterface::SERVICE_TAG` | `PhrameCms\Core\Contract\EventSubscriberInterface` | `phramecms/core` |
| 3 | `phrame.schema_installer` | `PhrameCms\Database\Contract\SchemaInstallerInterface::SERVICE_TAG` | `PhrameCms\Database\Contract\SchemaInstallerInterface` | `phramecms/database` |
| 4 | `phrame.field_type` | `PhrameCms\Entity\Contract\FieldTypeInterface::SERVICE_TAG` | `PhrameCms\Entity\Contract\FieldTypeInterface` | `phramecms/entity` |
| 5 | `phrame.entity_url_provider` | `PhrameCms\Entity\Contract\EntityUrlProviderInterface::SERVICE_TAG` | `PhrameCms\Entity\Contract\EntityUrlProviderInterface` | `phramecms/entity` |
| 6 | `phrame.route_provider` | `PhrameCms\Routing\Contract\RouteProviderInterface::SERVICE_TAG` | `PhrameCms\Routing\Contract\RouteProviderInterface` | `phramecms/routing` |
| 7 | `phrame.http_middleware` | `PhrameCms\Routing\HttpKernel::MIDDLEWARE_TAG` | `Psr\Http\Server\MiddlewareInterface` | `phramecms/routing` |
| 8 | `phrame.config_schema` | `PhrameCms\Config\Contract\ConfigSchemaProviderInterface::SERVICE_TAG` | `PhrameCms\Config\Contract\ConfigSchemaProviderInterface` | `phramecms/config` |
| 9 | `phrame.cli_command` | `PhrameCms\Cli\CliApplication::COMMAND_TAG` | `PhrameCms\Cli\Contract\CommandInterface` | `phramecms/cli` |
| 10 | `phrame.mcp_resource_provider` | `PhrameCms\Mcp\Contract\McpResourceProviderInterface::SERVICE_TAG` | `PhrameCms\Mcp\Contract\McpResourceProviderInterface` | `phramecms/mcp` |
| 11 | `phrame.site_theme` | `PhrameCms\Theme\Contract\SiteThemeInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteThemeInterface` | `phramecms/theme` |
| 12 | `phrame.site_asset_provider` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface` | `phramecms/theme` |
| 13 | `phrame.site_template_namespace` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface` | `phramecms/theme` |
| 14 | `phrame.template_filter_provider` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface` | `phramecms/theme` |
| 15 | `phrame.field_widget` | `PhrameCms\Form\Contract\FieldFormWidgetInterface::SERVICE_TAG` | `PhrameCms\Form\Contract\FieldFormWidgetInterface` | `phramecms/form` |
| 16 | `phrame.admin_menu` | `PhrameCms\Admin\Contract\AdminMenuProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminMenuProviderInterface` | `phramecms/admin` |
| 17 | `phrame.admin_theme` | `PhrameCms\Admin\Contract\AdminThemeInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminThemeInterface` | `phramecms/admin` |
| 18 | `phrame.admin_template_namespace` | `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface` | `phramecms/admin` |
| 19 | `phrame.admin_asset_provider` | `PhrameCms\Admin\Contract\AdminAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminAssetProviderInterface` | `phramecms/admin` |
| 20 | `phrame.admin_dashboard_widget` | `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface` | `phramecms/admin` |

### 3.1 `phrame.operation` (`OperationInterface`)

Exposes a self-describing operation through `OperationBus` (RBAC, JSON Schema validation, audit logging, idempotency, dry-run diff previews), automatically available in CLI (`op:list`, `op:describe`, `op:run`), MCP (`tools/list`, `tools/call`), and Change Proposals (`proposal.create` -> `proposal.approve` when `mutatesState: true` and `supportsDryRun: true`).

```php
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;

final readonly class NoteCreateOperation implements OperationInterface
{
    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'acme.note.create',
            description: 'Create a note with dry-run preview support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['slug', 'body'],
                'properties' => [
                    'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$'],
                    'body' => ['type' => 'string', 'minLength' => 1],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['created'],
                'properties' => ['created' => ['type' => 'boolean']],
            ],
            requiredPermissions: ['acme.notes.write'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        if (!$context->dryRun) {
            // Persist state here.
        }

        return new OperationResult(
            data: ['created' => !$context->dryRun],
            dryRun: $context->dryRun,
            diff: ['before' => null, 'after' => $input],
            target: (string) $input['slug'],
            beforeHash: null,
            afterHash: hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
        );
    }
}
// Registration:
// $builder->autowire(NoteCreateOperation::class, [OperationRegistry::OPERATION_TAG]);
```

### 3.2 `phrame.event_subscriber` (`EventSubscriberInterface`)

Registers prioritized PSR-14 listeners automatically with `ListenerProvider`.

```php
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Entity\Event\EntityPreSaveEvent;

final readonly class CatalogSubscriber implements EventSubscriberInterface
{
    /** @return list<EventSubscription> */
    public function subscriptions(): array
    {
        return [
            new EventSubscription(EntityPreSaveEvent::class, 'onPreSave', priority: 10),
        ];
    }

    public function onPreSave(EntityPreSaveEvent $event): void
    {
        if ($event->entityType === 'catalog' && !isset($event->fields['summary'])) {
            $event->setField('summary', 'Auto-generated summary');
        }
    }
}
// Registration:
// $builder->autowire(CatalogSubscriber::class, [EventSubscriberInterface::SERVICE_TAG]);
```

### 3.3 `phrame.schema_installer` (`SchemaInstallerInterface`)

Discovered by `SchemaInstallRunner::installAll()` during `./bin/phrame site:install` and `./bin/phrame schema:install`.

```php
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;

final readonly class NoteSchemaInstaller implements SchemaInstallerInterface
{
    public function __construct(private ConnectionInterface $connection) {}

    public function name(): string { return 'acme.notes'; }

    /** @return list<string> */
    public function tables(): array { return ['acme_notes']; }

    public function isInstalled(): bool
    {
        return $this->connection->schema()->hasTable('acme_notes');
    }

    public function install(): void
    {
        if ($this->isInstalled()) {
            return;
        }

        $this->connection->schema()->createTable('acme_notes', static function (TableBlueprint $t): void {
            $t->column('slug', ColumnType::String, length: 128);
            $t->column('body', ColumnType::Text);
            $t->primaryKey('slug');
        });
    }
}
// Registration:
// $builder->autowire(NoteSchemaInstaller::class, [SchemaInstallerInterface::SERVICE_TAG]);
```

### 3.4 `phrame.field_type` (`FieldTypeInterface`)

Registers a custom field type usable in `field_storage.create` and compiled into Bundle JSON Schemas.

```php
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class MoneyFieldType implements FieldTypeInterface
{
    public function type(): string { return 'money'; }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        return [
            'type' => 'object',
            'required' => ['amount_cents', 'currency'],
            'properties' => [
                'amount_cents' => ['type' => 'integer', 'minimum' => 0],
                'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
    {
        if (!is_array($value) || !is_int($value['amount_cents'] ?? null) || !is_string($value['currency'] ?? null)) {
            return ValidationResult::invalid([new ValidationError('', 'Invalid money object.', 'type')]);
        }

        return ValidationResult::valid();
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): mixed { return $value; }
    public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed { return $value; }
}
// Registration:
// $builder->autowire(MoneyFieldType::class, [FieldTypeInterface::SERVICE_TAG]);
```

### 3.5 `phrame.entity_url_provider` (`EntityUrlProviderInterface`)

Resolves canonical public URLs for entities without depending on `phramecms/admin`. `EntityModule` collects all tagged providers in descending priority order (FIFO ties) into the `PhrameCms\Entity\Url\EntityUrlResolver` singleton (`resolve()` / `resolveForRecord()`), returning the first non-null, non-empty trimmed URL. Used by public themes, sitemaps, and Admin UI "View on site" links (which sanitize resolved URLs via `PhrameCms\Routing\Http\SafeUrlValidator::sanitizeUrl()`).

```php
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class ArticleUrlProvider implements EntityUrlProviderInterface
{
    public function resolveUrl(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string {
        if ($entityType !== 'content' || $bundle !== 'article' || $state !== WorkflowState::Published->value) {
            return null;
        }

        $slug = is_string($fields['slug'] ?? null) ? trim($fields['slug']) : '';

        return $slug !== '' ? '/articles/' . rawurlencode($slug) : null;
    }
}
// Registration:
// $builder->autowire(ArticleUrlProvider::class, [EntityUrlProviderInterface::SERVICE_TAG]);
```

### 3.6 `phrame.route_provider` (`RouteProviderInterface`)

Adds HTTP routes to `HttpKernel`'s `RouteCollection`. Prefer `PhrameCms\Routing\SessionRoute` for custom non-admin session-authenticated routes and `PhrameCms\Admin\Routing\AdminRoute` for `/admin/*` session routes.

```php
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\SessionRoute;
use PhrameCms\User\Http\SessionAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AcmeRouteProvider implements RouteProviderInterface
{
    public function __construct(private AcmeController $controller) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'acme.health',
            methods: ['GET'],
            path: '/acme/health',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->health($r),
            meta: ['public' => true],
        ));

        $routes->add(SessionRoute::get(
            name: 'acme.account',
            path: '/account',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->account($r),
            sessionAuthMiddlewareId: SessionAuthMiddleware::class,
        ));

        $routes->add(AdminRoute::get(
            name: 'acme.admin',
            path: '/admin/acme',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->adminPage($r),
        ));
    }
}
// Registration:
// $builder->autowire(AcmeRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
```

### 3.7 `phrame.http_middleware` (`Psr\Http\Server\MiddlewareInterface`)

Adds global PSR-15 middleware to `HttpKernel`. Use `$builder->tag(..., priority: ...)` to control execution order (higher priority executes first — e.g., `AdminSecurityHeadersMiddleware` runs at `200` and `BearerAuthMiddleware` at `100`, or register opt-in `PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` instances for public site prefixes).

```php
use PhrameCms\Routing\HttpKernel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CorrelationHeaderMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $id = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);

        return is_string($id) ? $response->withHeader('X-Correlation-Id', $id) : $response;
    }
}
// Registration:
// $builder->autowire(CorrelationHeaderMiddleware::class);
// $builder->tag(CorrelationHeaderMiddleware::class, HttpKernel::MIDDLEWARE_TAG, priority: 100);
```

### 3.8 `phrame.config_schema` (`ConfigSchemaProviderInterface`)

Enforces JSON Schema (draft 2020-12) validation for all config objects whose names start with `prefix()`.

```php
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class AcmeConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public function prefix(): string { return 'acme.'; }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['enabled'],
            'properties' => ['enabled' => ['type' => 'boolean']],
            'additionalProperties' => false,
        ];
    }
}
// Registration:
// $builder->autowire(AcmeConfigSchemaProvider::class, [ConfigSchemaProviderInterface::SERVICE_TAG]);
```

### 3.9 `phrame.cli_command` (`CommandInterface`)

Registers a first-class CLI command runnable via `./bin/phrame <name>`.

```php
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;

final readonly class AcmeStatusCommand implements CommandInterface
{
    public function name(): string { return 'acme:status'; }
    public function description(): string { return 'Print Acme module status'; }
    public function arguments(): array { return []; }
    public function options(): array { return []; }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $output->isJsonMode() ? $output->json(['ok' => true]) : $output->writeln('Acme OK');

        return ExitCode::Ok;
    }
}
// Registration:
// $builder->autowire(AcmeStatusCommand::class, [CliApplication::COMMAND_TAG]);
```

### 3.10 `phrame.mcp_resource_provider` (`McpResourceProviderInterface`)

Exposes read-only `phrame://...` resources to AI agents via MCP `resources/list` and `resources/read`.

```php
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Mcp\Exception\ResourceNotFoundException;
use PhrameCms\Mcp\Protocol\ResourceContent;
use PhrameCms\Mcp\Protocol\ResourceDefinition;

final readonly class AcmeResourceProvider implements McpResourceProviderInterface
{
    public const string URI = 'phrame://acme/status';

    public function __construct(private PolicyEnforcerInterface $policy) {}

    public function listResources(ActorInterface $actor): array
    {
        try {
            $this->policy->assertAllowed($actor, 'mcp.resource.read', ['acme.read']);
        } catch (AuthorizationException) {
            return [];
        }

        return [new ResourceDefinition(self::URI, 'Acme Status', 'Current module status', 'application/json')];
    }

    public function supports(string $uri): bool { return $uri === self::URI; }

    public function read(string $uri, ActorInterface $actor): ResourceContent
    {
        if (!$this->supports($uri)) {
            throw ResourceNotFoundException::forUri($uri);
        }

        $this->policy->assertAllowed($actor, 'mcp.resource.read', ['acme.read']);

        return new ResourceContent(self::URI, 'application/json', '{"status":"ok"}');
    }
}
// Registration:
// $builder->autowire(AcmeResourceProvider::class, [McpResourceProviderInterface::SERVICE_TAG]);
```

### 3.11 `phrame.site_theme` (`SiteThemeInterface`)

Registers a pluggable public site theme (extending `PhrameCms\Theme\Contract\ThemeInterface`), selectable via `site.settings` (`SiteSettingsResolver`) and `/admin/appearance`. When at least one `SiteThemeInterface` or `SiteAssetProviderInterface` is registered, `ThemeRouteProvider` serves allowlisted theme assets under `/theme/assets/{file}` (configurable via `ThemeModule::__construct(siteAssetsUrlPrefix: ...)`).

```php
use PhrameCms\Theme\Contract\SiteThemeInterface;

final readonly class AcmeSiteTheme implements SiteThemeInterface
{
    public function id(): string { return 'acme_site'; }
    public function label(): string { return 'Acme Site'; }
    public function templatePaths(): array { return [__DIR__ . '/templates']; }
    public function assets(): array
    {
        return [
            'site.css' => ['path' => __DIR__ . '/assets/site.css', 'contentType' => 'text/css; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return ['/theme/assets/site.css']; }
    public function scripts(): array { return []; }
    public function variables(): array { return ['accent' => '#0ea5e9']; }
}
// Registration:
// $builder->autowire(AcmeSiteTheme::class, [SiteThemeInterface::SERVICE_TAG]);
```

### 3.12 `phrame.site_asset_provider` (`SiteAssetProviderInterface`)

Registers module-owned static CSS/JS assets (extending `PhrameCms\Theme\Contract\AssetProviderInterface`) served safely under `/theme/assets/ext/{namespace}/{file}` and automatically enqueued by `HtmlResponder` on routes matching `pathPrefixes()` (empty list applies to all paths).

```php
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;

final readonly class AcmeSiteAssetProvider implements SiteAssetProviderInterface
{
    public function namespace(): string { return 'acme'; }
    public function assets(): array
    {
        return [
            'catalog.js' => ['path' => __DIR__ . '/assets/catalog.js', 'contentType' => 'application/javascript; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return []; }
    public function scripts(): array { return ['/theme/assets/ext/acme/catalog.js']; }
    public function pathPrefixes(): array { return ['/catalog']; }
}
// Registration:
// $builder->autowire(AcmeSiteAssetProvider::class, [SiteAssetProviderInterface::SERVICE_TAG]);
```

### 3.13 `phrame.site_template_namespace` (`SiteTemplateNamespaceProviderInterface`)

Registers a module-scoped Twig namespace (extending `PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface`; matching `/\A[a-z][a-z0-9_]*\z/`) exposed to the public site renderer (`ThemeModule::SITE_RENDERER_SERVICE`, aliased as `TemplateRendererInterface`).

```php
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;

final readonly class AcmeSiteTemplateNamespaceProvider implements SiteTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return ['acme' => __DIR__ . '/templates/site'];
    }
}
// Registration:
// $builder->autowire(AcmeSiteTemplateNamespaceProvider::class, [SiteTemplateNamespaceProviderInterface::SERVICE_TAG]);
```

### 3.14 `phrame.template_filter_provider` (`TemplateFilterProviderInterface`)

Registers named template filters (`PhrameCms\Theme\Contract\TemplateFilterDefinition`) without exposing Twig types. Pass `scopes: []` to apply across both `site` and `admin` renderers, or restrict to `['site']` / `['admin']`.

```php
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;

final readonly class AcmeTemplateFilterProvider implements TemplateFilterProviderInterface
{
    /** @return list<TemplateFilterDefinition> */
    public function filters(): array
    {
        return [
            new TemplateFilterDefinition(
                name: 'acme_currency',
                callable: static fn(int $cents): string => sprintf('$%.2f', $cents / 100),
                isSafeHtml: false,
                scopes: [],
            ),
        ];
    }
}
// Registration:
// $builder->autowire(AcmeTemplateFilterProvider::class, [TemplateFilterProviderInterface::SERVICE_TAG]);
```

### 3.15 `phrame.field_widget` (`FieldFormWidgetInterface`)

Customizes HTML form rendering, value formatting, and POST submission coercion for any built-in or custom field type across both public site forms (`@form/fields.html.twig`, scope `FormModule::SITE_SCOPE`) and Admin UI content forms (scope `FormModule::ADMIN_SCOPE`).

Optional companion interfaces in `PhrameCms\Form\Contract`:
- **`ContextAwareFieldFormWidgetInterface`**: adds `supportsContext(FieldWidgetContext $context): bool` so a widget can match on `$context->scope` (`'site'` vs `'admin'`), `$context->textFormat`, `$context->multiple`, or `$context->targetEntityType` (return `false` from `supports()` when matching exclusively via context).
- **`RepeaterItemFieldFormWidgetInterface`**: adds `itemTemplate(): ?string` to render each item of a multi-value field inside PhrameCMS's built-in `[data-repeater]` wrapper.

```php
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FormFieldDescriptor;

final readonly class MoneyFieldWidget implements FieldFormWidgetInterface
{
    public function supports(string $fieldType): bool { return $fieldType === 'money'; }

    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string {
        return 'text';
    }

    public function template(): ?string { return '@acme/widgets/money.html.twig'; }

    public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
    {
        if (!is_string($rawValue) || trim($rawValue) === '') {
            return FieldCoercionResult::empty();
        }
        if (preg_match('/\A(\d+)(?:\.(\d{2}))?\s+([A-Z]{3})\z/', trim($rawValue), $m) !== 1) {
            return FieldCoercionResult::errors([new ValidationError($path, 'Expected "19.99 USD".', 'format')]);
        }

        // Presentation-only widgets may return FieldCoercionResult::delegate()
        // to fall back to SchemaFormMapper's built-in field coercion.
        return FieldCoercionResult::value([
            'amount_cents' => ((int) $m[1] * 100) + ($m[2] !== '' ? (int) $m[2] : 0),
            'currency' => $m[3],
        ]);
    }

    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
    {
        // Return null to fall back to FormViewBuilder's built-in formatting.
        return is_array($value) && is_int($value['amount_cents'] ?? null) && is_string($value['currency'] ?? null)
            ? sprintf('%d.%02d %s', intdiv($value['amount_cents'], 100), $value['amount_cents'] % 100, $value['currency'])
            : '';
    }
}
// Registration:
// $builder->autowire(MoneyFieldWidget::class, [FieldFormWidgetInterface::SERVICE_TAG]);
```

### 3.16 `phrame.admin_menu` (`AdminMenuProviderInterface`)

Adds permission-filtered sidebar navigation entries to `/admin`.

```php
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Navigation\AdminMenuItem;

final readonly class AcmeMenuProvider implements AdminMenuProviderInterface
{
    /** @return list<AdminMenuItem> */
    public function items(): array
    {
        return [
            new AdminMenuItem(
                id: 'acme.dashboard',
                label: 'Acme',
                path: '/admin/acme',
                group: 'Extensions',
                weight: 50,
                requiredPermission: 'acme.read',
            ),
        ];
    }
}
// Registration:
// $builder->autowire(AcmeMenuProvider::class, [AdminMenuProviderInterface::SERVICE_TAG]);
```

### 3.17 `phrame.admin_theme` (`AdminThemeInterface`)

Registers a pluggable Admin UI theme (extending `PhrameCms\Theme\Contract\ThemeInterface`) selectable at `/admin/appearance` or in `config/sync/admin.settings.json`.

```php
use PhrameCms\Admin\Contract\AdminThemeInterface;

final readonly class AcmeDarkTheme implements AdminThemeInterface
{
    public function id(): string { return 'acme_dark'; }
    public function label(): string { return 'Acme Dark'; }
    public function templatePaths(): array { return [__DIR__ . '/templates']; }
    public function assets(): array
    {
        return [
            'acme-dark.css' => ['path' => __DIR__ . '/assets/acme-dark.css', 'contentType' => 'text/css; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return ['/admin/assets/admin.css', '/admin/assets/acme-dark.css']; }
    public function scripts(): array { return ['/admin/assets/admin.js']; }
    public function variables(): array { return ['accent' => '#0ea5e9']; }
}
// Registration:
// $builder->autowire(AcmeDarkTheme::class, [AdminThemeInterface::SERVICE_TAG]);
```

### 3.18 `phrame.admin_template_namespace` (`AdminTemplateNamespaceProviderInterface`)

Registers a module-scoped Twig namespace (extending `PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface`; matching `/\A[a-z][a-z0-9_]*\z/`, cannot be `admin_base`) so custom Admin pages and widgets can reference `@my_module/...`.

```php
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;

final readonly class AcmeTemplateNamespaceProvider implements AdminTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return ['acme' => __DIR__ . '/templates'];
    }
}
// Registration:
// $builder->autowire(AcmeTemplateNamespaceProvider::class, [AdminTemplateNamespaceProviderInterface::SERVICE_TAG]);
```

### 3.19 `phrame.admin_asset_provider` (`AdminAssetProviderInterface`)

Registers module- or widget-owned static CSS/JS assets (extending `PhrameCms\Theme\Contract\AssetProviderInterface`) served safely under `/admin/assets/ext/{namespace}/{file}` and optionally enqueued into `<head>` under the Admin UI's strict `default-src 'self'` CSP.

```php
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;

final readonly class AcmeAdminAssetProvider implements AdminAssetProviderInterface
{
    public function namespace(): string { return 'acme'; }
    public function assets(): array
    {
        return [
            'money-widget.js' => ['path' => __DIR__ . '/assets/money-widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return []; }
    public function scripts(): array { return ['/admin/assets/ext/acme/money-widget.js']; }
    public function pathPrefixes(): array { return ['/admin/content']; }
}
// Registration:
// $builder->autowire(AcmeAdminAssetProvider::class, [AdminAssetProviderInterface::SERVICE_TAG]);
```

### 3.20 `phrame.admin_dashboard_widget` (`AdminDashboardWidgetInterface`)

Contributes permission-filtered KPI cards and/or server-rendered template partial cards to the `/admin` Dashboard without exposing Twig types.

```php
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;

final readonly class AcmeDashboardWidget implements AdminDashboardWidgetInterface
{
    public function id(): string { return 'acme.overview'; }
    public function title(): string { return 'Acme Overview'; }
    public function weight(): int { return 50; }
    public function requiredPermission(): ?string { return 'acme.read'; }

    public function kpiItems(ActorInterface $actor, ExecutionContext $context): array
    {
        return [
            ['label' => 'Active Items', 'value' => 42, 'href' => '/admin/acme', 'link_label' => 'View all'],
        ];
    }

    public function template(): ?string { return '@acme/dashboard/panel.html.twig'; }

    public function templateContext(ActorInterface $actor, ExecutionContext $context): array
    {
        return ['status' => 'healthy'];
    }
}
// Registration:
// $builder->autowire(AcmeDashboardWidget::class, [AdminDashboardWidgetInterface::SERVICE_TAG]);
```

---

## 4. Event & Alter Bus

### Subscription & Dispatch Mechanics

- Subscribers implement `PhrameCms\Core\Contract\EventSubscriberInterface` and return `list<EventSubscription>`, where `new EventSubscription(string $eventClass, string $method, int $priority = 0)` binds a public callable method on the subscriber.
- `PhrameCms\Core\Event\EventDispatcher` (aliased as `Psr\EventDispatcher\EventDispatcherInterface`) invokes matching listeners in descending priority order.
- Mutable alter hooks extend `PhrameCms\Core\Event\AlterEvent` (which implements `Psr\EventDispatcher\StoppableEventInterface`). Any listener can call `$event->stopPropagation()` to finalize the mutated structure and prevent lower-priority listeners from running.

### Built-In Events

| Event FQCN | Kind | Key Public Properties / Methods |
| :--- | :--- | :--- |
| `PhrameCms\Config\Event\ConfigChangedEvent` | Domain event (`readonly`) | `$operation`, `$diff` (`ConfigDiff`), `$actorId`, `$snapshotId`, `$occurredAt` |
| `PhrameCms\Entity\Event\BundleSchemaAlterEvent` | `AlterEvent` (mutable) | `readonly $bundle` (`BundleDefinition`), mutable `$schema` (`array<string, mixed>`) |
| `PhrameCms\Api\Event\OpenApiAlterEvent` | `AlterEvent` (mutable) | mutable `$spec` (`array<string, mixed>`) |
| `PhrameCms\Entity\Event\EntityPreSaveEvent` | `AlterEvent` (mutable) | mutable `$fields` + `fields()`, `setField()`, `removeField()`, `setFields()`; `readonly $isNew`, `$entityId`, `$entityType`, `$bundle`, `$state`, `$actorId`, `$actorType`, `$previousRecord` |
| `PhrameCms\Entity\Event\EntityPostSaveEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`), `$isNew`, `$previousRecord`, `$actorId`, `$actorType` |
| `PhrameCms\Entity\Event\EntityPreDeleteEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`) |
| `PhrameCms\Entity\Event\EntityPostDeleteEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`) |
| `PhrameCms\Entity\Event\EntityTransitionedEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`), `$fromState` (`WorkflowState`), `$toState` (`WorkflowState`), `$actorId`, `$actorType` |

### Transaction & Dry-Run Invariants

1. **Pre-save runs before validation and before the DB transaction**: `DatabaseEntityRepository::create()` and `update()` dispatch `EntityPreSaveEvent` after defaults/merges and **before** `validateAndNormalizeFields()` and `runInTransaction()`. Fields added or altered by listeners are validated against the compiled bundle JSON Schema and persisted atomically. Throwing an exception aborts before any database write.
2. **Post-save, post-delete, and transition run strictly post-commit**: `EntityPostSaveEvent`, `EntityPostDeleteEvent`, and `EntityTransitionedEvent` fire **only after** the database transaction commits. Downstream side effects (webhooks, search indexing, custom audit rows) never observe uncommitted or rolled-back writes.
3. **Pre-delete runs before the delete transaction**: `EntityPreDeleteEvent` fires before `runInTransaction()`, allowing listeners to veto deletion by throwing an exception.
4. **Zero mutation events on `dry_run: true`**:
   - `EntityCreateOperation` and `EntityUpdateOperation` run dry-run previews through `EntityFieldPreviewer` without calling `DatabaseEntityRepository` — **none** of the 5 `Entity*Event` lifecycle events fire during `dry_run: true`.
   - `ConfigManager::set()`, `delete()`, `import()`, and `rollback()` return early on `dryRun: true` (or empty diffs) without dispatching `ConfigChangedEvent`.
   - Read-time alter events (`BundleSchemaAlterEvent` and `OpenApiAlterEvent`) run whenever schemas or OpenAPI specs are compiled, including during dry-run validation.

---

## 5. HTTP Routing & Security Conventions

`PhrameCms\User\Http\BearerAuthMiddleware` is registered globally on `HttpKernel` and enforces **deny-by-default** authentication for every route:

1. **Default — Bearer Token API Route** (no `meta` entry needed):
   - Requires `Authorization: Bearer <token>` validated by `PhrameCms\User\Contract\TokenAuthenticatorInterface`.
   - Injects the authenticated `ActorInterface` into request attribute `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`'phrame.actor'`).
   - Returns `401 Unauthorized` (`application/problem+json`, `WWW-Authenticate: Bearer`) when the header is missing, duplicated, malformed, expired, or revoked.
   - All domain reads/writes should delegate to `OperationBus` so RBAC, schema validation, and audit logging apply uniformly.
2. **Public Route** (`meta: ['public' => true]`):
   - Permits unauthenticated requests **only when no `Authorization` header is present**. If an `Authorization` header *is* supplied, `BearerAuthMiddleware` still authenticates it and rejects invalid tokens with `401`.
   - Reserve strictly for intentionally public endpoints (e.g., `/api/v1/openapi.json`, `/admin/login`, public site routes, or webhooks performing their own cryptographic verification).
3. **Session-Authenticated Route (`SessionRoute` & `AdminRoute`)**:
   - Prefer the safe-by-construction route factories introduced in `v0.2.0` instead of hand-assembling `meta: ['auth' => 'session']` and `middlewares:`:
     - **`PhrameCms\Routing\SessionRoute`** (`SessionRoute::get()`, `SessionRoute::post()`, `SessionRoute::session()`): Always prepends `$sessionAuthMiddlewareId` first in the route middleware stack (deduplicating if repeated), strips conflicting `public` / `optional_auth` flags, locks `meta['auth'] = 'session'`, and throws `InvalidArgumentException` if the middleware ID is blank. For non-admin session routes, pass `PhrameCms\User\Http\SessionAuthMiddleware::class` (registered as a singleton by `UserModule` when `phramecms/routing` is installed) or a custom `SessionAuthMiddleware` service ID with your own `$loginPath`, `$cookieName`, `$cookiePath`, or `$secureCookie`.
     - **`PhrameCms\Admin\Routing\AdminRoute`** (`AdminRoute::get()`, `AdminRoute::post()`, `AdminRoute::session()`): Thin Admin-default wrapper over `SessionRoute` that automatically binds `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE` (`'phrame.admin.session_auth_middleware'`) and wraps `InvalidArgumentException` into `AdminException`.
   - **Never** set `meta: ['auth' => 'session']` manually without attaching a `SessionAuthMiddleware` service ID — doing so tells `BearerAuthMiddleware` to skip bearer authentication while leaving the route unauthenticated.
   - `SessionAuthMiddleware` validates the `phrame_session` cookie (`SessionCookie::DEFAULT_NAME`), redirects unauthenticated visitors `302` to its configured `$loginPath` (`/admin/login` by default), sets `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`'phrame.actor'`) and `SessionAuthMiddleware::SESSION_ATTRIBUTE` (`'phrame.session'`), and enforces CSRF token verification (`_csrf` parsed body field or `X-CSRF-Token` header; `403` on failure) on every `POST`, `PUT`, `PATCH`, and `DELETE` request.
   - Inside custom controllers, enforce feature permissions via `OperationBus` or `PolicyEnforcerInterface::assertAllowed()` to match any `requiredPermission` declared on `AdminMenuItem`.

### Opt-In Security Headers (`SecurityHeadersMiddleware`)

`PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` is an opt-in PSR-15 middleware that attaches configurable `Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy` (preserving an existing `no-referrer` header on sensitive responses), and `Cache-Control` headers to requests matching a configured `$pathPrefix`. `RoutingModule` does not register it globally by default so API and custom frontends stay in control; `PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware` (registered at priority `200`) is a thin wrapper delegating to `SecurityHeadersMiddleware` for `/admin` and `/admin/assets/`.

Public themes and custom modules can register their own instance tagged with `HttpKernel::MIDDLEWARE_TAG` (pass `htmlCacheControl: null` when public HTML pages should remain cacheable):

```php
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;

// Inside ModuleInterface::register():
$builder->singleton(
    'acme.public_security_headers',
    static fn(): SecurityHeadersMiddleware => new SecurityHeadersMiddleware(
        pathPrefix: '/catalog',
        assetsPrefix: '/catalog/assets/',
        htmlCacheControl: null,
        assetCacheControl: 'public, max-age=86400',
    ),
);
$builder->tag('acme.public_security_headers', HttpKernel::MIDDLEWARE_TAG, priority: 190);
```

### Shared Web, User & Entity Utilities (`v0.2.0`)

As of `v0.2.0`, reusable HTTP, user, and entity presentation utilities live in `phramecms/routing`, `phramecms/user`, and `phramecms/entity` so public themes and custom modules can consume them **without depending on `phramecms/admin`**:

- **`PhrameCms\Routing\Http\RequestHelper`** — Stateless PSR-7 request utilities:
  - `extractFormData(ServerRequestInterface $request): array` — returns `$request->getParsedBody()` or falls back to `parse_str()` for `application/x-www-form-urlencoded` bodies.
  - `stringParam(array $params, string $key): string` — extracts and trims a string value (or returns `''`).
  - `isTruthyFlag(mixed $value): bool` — normalizes checkbox/flag values (`true`, `1`, `'1'`, `'true'`, `'on'`, `'yes'`).
  - `extractValidationMessages(ValidationException $exception): array` — flattens validation errors into `list<string>` (`"path: message"` or `"message"`).
  - `routeParam(ServerRequestInterface $request, string $name): string` — reads a matched parameter from `HttpKernel::ROUTE_PARAMS_ATTRIBUTE`.
- **`PhrameCms\Routing\Http\SafeUrlValidator`** — Open-redirect and unsafe-scheme defense:
  - `isSafeRelativePath(string $url): bool` — accepts same-origin `/` paths only (rejects `//`, `/\`, and ASCII control characters); use for user-supplied redirect targets such as `return_to`.
  - `isSafeUrl(string $url): bool` — accepts safe relative `/` paths or `http://` / `https://` URLs with a non-empty host and no whitespace/control characters (rejects `javascript:`, `data:`, `vbscript:`).
  - `sanitizeUrl(?string $url): ?string` — rejects any ASCII control characters before trimming surrounding spaces, returning the sanitized URL or `null`; use when sanitizing rendered link `href`s (such as `EntityUrlResolver` output).
- **`PhrameCms\User\Http\HttpRequestContext`** — Immutable request-scoped auth context:
  - `HttpRequestContext::fromRequest(ServerRequestInterface $request, string $defaultCorrelationId = self::DEFAULT_CORRELATION_ID): self` — extracts `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (throws `UserException` if missing), optional `SessionAuthMiddleware::SESSION_ATTRIBUTE`, and `HttpRequestContext::CORRELATION_ID_ATTRIBUTE` (`'phrame.correlation_id'`).
  - `toExecutionContext(bool $dryRun = false, ?string $idempotencyKey = null): ExecutionContext` — constructs an `OperationBus` `ExecutionContext` directly from the request.
  - `csrfToken(): string` — returns the active session's CSRF token (or `''` when no session is attached).
- **`PhrameCms\User\Security\ActorLabelResolver`** — Registered as a singleton by `UserModule` (wired to `UserRepositoryInterface` and `AgentTokenRepositoryInterface`):
  - `resolve(string $actorId, ?string $actorType = null): string`, `resolveNullable(?string $actorId, ?string $actorType = null): ?string`, and `resolveActor(ActorInterface $actor): string` resolve `usr_*`, `tok_*`, and `system` IDs into human-readable display labels with a per-request in-memory cache.
  - `preload(array $labels): void`, `preloadUsers(iterable $users): void`, `preloadAgentTokens(iterable $tokens): void`, and `clear(): void` warm or reset the cache to avoid N+1 lookups on listing pages.
- **`PhrameCms\Entity\Url\EntityUrlResolver` & `PhrameCms\Entity\Workflow\WorkflowState`**:
  - `EntityModule` registers `EntityUrlResolver` as a singleton wired to all `phrame.entity_url_provider` (`EntityUrlProviderInterface`) services; call `resolve()` or `resolveForRecord(EntityRecord $record)` and sanitize rendered HTML `href`s with `SafeUrlValidator::sanitizeUrl()`.
  - `WorkflowState::label()` (`'Draft'`, `'In Review'`, `'Published'`, `'Archived'`) and `WorkflowState::transitionVerb()` (`'Move to Draft'`, `'Submit for Review'`, `'Publish'`, `'Archive'`) provide canonical display copy without depending on `phramecms/admin`.

---

## 6. Theming, Forms & Admin UI Extensibility

### Sidebar Navigation & Dashboard Widgets (`AdminMenuProviderInterface`, `AdminDashboardWidgetInterface`)
- `AdminMenuBuilder` collects all `phrame.admin_menu` providers, groups items by `$item->group`, sorts by `$item->weight`, and automatically hides any item whose `$item->requiredPermission` is denied for the active actor via `PolicyEnforcerInterface`.
- `AdminDashboardWidgetInterface` (`phrame.admin_dashboard_widget`) lets custom modules contribute permission-filtered KPI items and/or namespaced template cards to `/admin`, ordered by `weight()` with safe URL validation on KPI `href` values.

### Template Namespaces, Static Assets & Override Precedence
- `PhrameCms\Theme\Bridge\TwigTemplateRenderer` backs both the public site renderer (`ThemeModule::SITE_RENDERER_SERVICE`, scope `'site'`, aliased as `PhrameCms\Theme\Contract\TemplateRendererInterface`) and the Admin UI renderer (`AdminModule::RENDERER_SERVICE`, scope `'admin'`, base namespace `@admin_base`).
- For Admin templates, `TwigTemplateRenderer` resolves default templates in order:
  1. Project overrides (`templates/admin/`, or `PHRAME_ADMIN_TEMPLATES_DIR`)
  2. Active theme paths (`AdminThemeInterface::templatePaths()`)
  3. Built-in `phramecms/admin` templates (`@admin_base`)
- For every custom module namespace (e.g., `@acme` via `SiteTemplateNamespaceProviderInterface` or `AdminTemplateNamespaceProviderInterface`), `TwigTemplateRenderer` automatically checks `<projectOverridePath>/modules/<namespace>/` (e.g., `templates/admin/modules/acme/`) **ahead of** the module's own template directory. Site owners can therefore override any single module template without editing `vendor/`.
- Module-owned static CSS/JS assets are registered via `SiteAssetProviderInterface` (served under `/theme/assets/ext/{namespace}/{file}`) or `AdminAssetProviderInterface` (served under `/admin/assets/ext/{namespace}/{file}`), validated by `PhrameCms\Theme\Asset\AssetRegistry` with reserved-namespace and same-origin CSP checks.
- Custom Admin pages should extend `layout.html.twig` (to inherit the active theme) and render via `AdminResponder::renderPage($request, '@acme/page.html.twig', 'Page Title', $context)`, which automatically provides `page_title`, `current_path`, `csrf_token`, `actor`, `nav_groups`, and `theme`. Public site pages render via `PhrameCms\Theme\Contract\HtmlResponderInterface`.

### Custom Form Widgets (`FieldFormWidgetInterface`)
- `PhrameCms\Form\SchemaFormMapper` and `PhrameCms\Form\FormViewBuilder` resolve `phrame.field_widget` (`PhrameCms\Form\Contract\FieldFormWidgetInterface::SERVICE_TAG`) services in descending tag priority order. Widgets implementing `PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface` match via `supportsContext(FieldWidgetContext $context)` (allowing scope-specific behavior between `FormModule::SITE_SCOPE` and `FormModule::ADMIN_SCOPE`, `$context->textFormat`, etc.); otherwise the first widget where `supports($fieldType)` returns `true` handles that field type.
- `inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string` receives `null` storage/instance arguments for standalone (non-entity) forms and must return one of `PhrameCms\Form\FormFieldDescriptor::INPUT_TYPES` (`text`, `textarea`, `number`, `checkbox`, `datetime-local`, `json`, `color`, `date`, `time`, `email`, `url`, `tel`, `range`, `search`, `password`, `hidden`).
- Returning a template name from `template()` (e.g., `@acme/widgets/money.html.twig`) causes `@form/fields.html.twig` (and Admin's `partials/form_fields.html.twig`) to render `{% include field.widget_template with { field: field } only %}`; returning `null` uses the built-in HTML control. For multi-value fields, implementing `PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface` and returning a partial from `itemTemplate()` renders each item inside PhrameCMS's built-in `[data-repeater]` wrapper.
- `coerce()` returns `FieldCoercionResult::value($v)`, `FieldCoercionResult::empty()`, `FieldCoercionResult::delegate()` (delegating to `SchemaFormMapper`'s built-in coercion for presentation-only widgets), or `FieldCoercionResult::errors([new ValidationError(...)])` (surfacing inline per-field errors with HTTP `422`).
- `formatForForm()` returns a formatted `string`, or `null` to fall back to `FormViewBuilder`'s built-in formatting.

### Hexagonal Twig Rules
- Twig (`Twig\Environment`, `Twig\Loader\FilesystemLoader`) is strictly encapsulated inside `PhrameCms\Theme\Bridge\TwigTemplateRenderer` (Anti-Corruption Layer) and is **never** exposed in any public PhrameCMS contract or method signature.
- `TwigTemplateRenderer` enforces `autoescape => 'html'` and `strict_variables => true`. Custom modules MUST depend only on `PhrameCms\Theme\Contract\TemplateRendererInterface`, `PhrameCms\Theme\Contract\HtmlResponderInterface`, or `PhrameCms\Admin\Contract\AdminResponderInterface` (or `AdminResponder`) and render plain associative arrays into `.html.twig` templates.

---

## 7. Database Schemas & Packaging

### Portable, Idempotent Schemas (`SchemaInstallerInterface`)
- Define tables through `ConnectionInterface::schema()->createTable($table, fn(TableBlueprint $t) => ...)` using `ColumnType` (`String`, `Text`, `Integer`, `BigInt`, `Float`, `Boolean`, `DateTime`, `Json`).
- Always guard `install()` with `if ($this->isInstalled()) { return; }` so `./bin/phrame site:install` and `./bin/phrame schema:install` remain strictly idempotent across SQLite, PostgreSQL, and MariaDB/MySQL.

### Module Discovery & Reusable Composer Packaging
`phramecms/skeleton` ships `App\ModuleDiscovery` wired into `AppBootstrap::boot()`, so custom modules work uniformly across `public/index.php`, `bin/phrame`, and `bin/phrame-mcp` with zero entrypoint edits:

1. **Project-local modules (`config/modules.php`)**:
   ```php
   <?php

   declare(strict_types=1);

   return [
       App\Module\Catalog\CatalogModule::class,
       new App\Module\Custom\CustomModule(apiKey: $_ENV['CUSTOM_KEY'] ?? ''),
   ];
   ```
2. **Reusable Composer packages (`composer.json`)**:
   ```json
   {
     "name": "acme/phramecms-catalog",
     "type": "library",
     "require": {
       "php": "^8.5",
       "phramecms/core": "^0.2"
     },
     "autoload": {
       "psr-4": { "Acme\\Catalog\\": "src/" }
     },
     "extra": {
       "phramecms": {
         "modules": [
           "Acme\\Catalog\\CatalogModule"
         ]
       }
     }
   }
   ```
   - `ModuleDiscovery` scans `vendor/composer/installed.json` (sorted deterministically by package name) unless `PHRAME_DISCOVER_COMPOSER_MODULES=0`.
   - Deduplication precedence when the same module class appears in multiple sources: **built-in modules > `$extraModules` > `config/modules.php` > Composer `extra.phramecms.modules`**.
   - Two different classes declaring the same `ModuleInterface::name()` fail fast with an actionable `RuntimeException`.

---

## 8. Testing Custom Modules

Custom modules MUST be tested **completely in-process** with zero external database servers, using `PhrameCms\Database\Driver\InMemoryConnection` (`memory://`) or a temporary SQLite file inside `sys_get_temp_dir()`.

```php
<?php

declare(strict_types=1);

namespace Acme\Catalog\Tests;

use Acme\Catalog\CatalogModule;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Mcp\Protocol\JsonRpcRequest;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;

final class CatalogModuleTest extends TestCase
{
    public function testCustomModuleEndToEndInMemory(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new RoutingModule(),
            new UserModule(),
            new McpModule(),
            new CatalogModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();

        // 1. Install all registered schemas (official + custom)
        $container->getTyped(SchemaInstallRunner::class, SchemaInstallRunner::class)->installAll();

        // 2. Exercise OperationBus (dry-run + live) with a scoped Agent actor
        $bus = $container->getTyped(OperationBus::class, OperationBus::class);
        $actor = new AuthenticatedActor(
            id: 'agt_test_runner',
            type: ActorType::Agent,
            scopes: ['acme.notes.write', 'acme.read'],
        );
        $result = $bus->execute(new OperationRequest(
            operation: 'acme.note.create',
            input: ['slug' => 'hello', 'body' => 'world'],
            context: new ExecutionContext(actor: $actor, correlationId: 'test-1', dryRun: true),
        ));
        self::assertTrue($result->dryRun);

        // 3. Exercise HttpKernel (public or authenticated routes)
        $http = $container->getTyped(HttpKernel::class, HttpKernel::class);
        $response = $http->handle(new ServerRequest('GET', '/acme/health'));
        self::assertSame(200, $response->getStatusCode());

        // 4. Exercise McpServer (tools/call & resources/read)
        $mcp = $container->getTyped(McpServerInterface::class, McpServerInterface::class);
        $rpc = $mcp->handle(
            new JsonRpcRequest(jsonrpc: '2.0', id: 1, method: 'resources/list', params: []),
            $actor,
        );
        self::assertNotNull($rpc);
    }
}
```

Inside a `phramecms/skeleton` project, you can boot the complete 12-module stack (including `config/modules.php` discovery, `ThemeModule`, `FormModule`, `AdminModule`, `EntityModule`, `ProposalModule`, and `CliApplication`) directly via `AppBootstrap::boot(new AppConfig(projectRoot: $tempDir, dsn: 'memory://', configSyncDir: $tempDir . '/config/sync', debug: false, discoverComposerModules: false))`.
