# PhrameCMS — RFC 001: Standalone Media & Asset Management Module (`phramecms/media`)

- **Status**: Proposed
- **Target Package**: `phramecms/media` (`PhrameCms\Media\`)
- **Tracking Issue**: [`PhrameCMS/cms#13`](https://git.itsup.dk/PhrameCMS/cms/issues/13)
- **Related Split Issues**: [`PhrameCMS/entity#36`](https://git.itsup.dk/PhrameCMS/entity/issues/36) (`UrlFieldType`, `EmailFieldType`, `ColorFieldType`), [`PhrameCMS/admin#33`](https://git.itsup.dk/PhrameCMS/admin/issues/33) (HTML5 `url`/`email`/`color` Admin form controls)
- **Upstream Prerequisites**: [`PhrameCMS/database#16`](https://git.itsup.dk/PhrameCMS/database/issues/16) (`ConnectionInterface::afterCommit()`), [`PhrameCMS/user#27`](https://git.itsup.dk/PhrameCMS/user/issues/27) (`AuthenticatedActor::anonymous()`, `optional_auth`), [`PhrameCMS/entity#37`](https://git.itsup.dk/PhrameCMS/entity/issues/37) & [`PhrameCMS/api#14`](https://git.itsup.dk/PhrameCMS/api/issues/14) (`read_published` permission semantics), plus follow-up `PhrameCMS/api` (`apiVisible: false` enforcement) and `PhrameCMS/admin` (context-aware `SchemaFormMapper` widget resolution) prerequisites tracked in [Section 6](#6-implementation-wave-plan)

This RFC specifies the architecture, PHP 8.5 contracts, entity metadata schema, security threat model, multi-surface transports, and implementation wave plan for **Media & Asset Management** in PhrameCMS via a dedicated standalone Composer module, **`phramecms/media`**.

---

## 1. Goals & Non-Goals

### 1.1 Why Standalone `phramecms/media` (Separation from `phramecms/entity`)

PhrameCMS follows a micro-kernel architecture ([Architecture Overview](../architecture.md)): `phramecms/core` contains zero CMS domain logic, and `phramecms/entity` owns dynamic entity schemas, fields, revisions, workflow states, and reference indexing over relational storage. Keeping binary blob storage and media handling in a dedicated **`phramecms/media`** package preserves clean boundaries:

1. **Zero binary I/O bloat in `phramecms/entity`**: `entity` remains strictly database-backed, testable in-memory (`memory://`), and free of filesystem adapters, `ext-fileinfo` MIME inspection, or external object-storage SDK dependencies.
2. **Composable installation**: Minimal headless deployments that only need structured JSON content do not have to install media storage dependencies, while full sites opt in via Composer (`extra.phramecms.modules`) or the `phramecms/cms` metapackage.
3. **Reuse of entity governance without duplicating it**: By modeling uploaded assets as a first-class `media` entity type (Section 3), `phramecms/media` inherits workflow states (`draft`, `in_review`, `published`, `archived`), revisions, RBAC, audit logging, `entity_reference` targeting, and `EntityReferencedException` delete protection out of the box.
4. **Clean separation from scalar field types**: Lightweight scalar field types originally discussed alongside media (`url`, `email`, `color`) have been split into dedicated immediate issues — [`PhrameCMS/entity#36`](https://git.itsup.dk/PhrameCMS/entity/issues/36) and [`PhrameCMS/admin#33`](https://git.itsup.dk/PhrameCMS/admin/issues/33) — and are **not** part of `phramecms/media`.

### 1.2 Goals

- **Pluggable blob storage** via `MediaStorageInterface`, shipping with `LocalFilesystemStorage` (storing files strictly outside the webroot `public/`) and an explicit extension point for S3-compatible object storage adapters.
- **Hard upload security invariants**: allowlisted MIME types verified by server-side magic-byte inspection (`finfo`), raster-only images and safe documents by default, randomized immutable storage keys, size caps, SHA-256 integrity digests, and safe HTTP delivery headers.
- **First-class `media` entity model** with starter `image` and `document` bundles, reference-integrity delete protection, transactional `afterCommit()` blob cleanup, and periodic orphan garbage collection (`media.gc`).
- **Multi-surface transport & UX** spanning REST multipart upload & streaming download endpoints (`OpenApiAlterEvent`), `OperationInterface` operations for CLI and MCP, `/admin/media` Admin UI + reusable `FieldFormWidgetInterface` picker, and `phramecms/php-sdk` helpers.

### 1.3 Non-Goals

- **Zero PHP code in `phramecms/cms`**: `phramecms/cms` remains a pure Composer metapackage (`"type": "metapackage"`). All runtime PHP classes live in `PhrameCMS/media`, `PhrameCMS/api`, `PhrameCMS/admin`, `PhrameCMS/php-sdk`, and `PhrameCMS/skeleton`.
- **Re-implementing scalar `url`/`email`/`color` field types**: Already tracked in `PhrameCMS/entity#36` and `PhrameCMS/admin#33`.
- **On-the-fly image resizing, focal-point cropping, or CDN transcoding pipelines**: Deferred out of v1; Section 2.5 defines a clean `MediaVariantGeneratorInterface` hook boundary so responsive derivatives can be added later without breaking storage or entity contracts.
- **Direct unauthenticated static file serving from `public/`**: Uploaded assets are never written directly under `public/` so authorization, `Content-Disposition`, and `X-Content-Type-Options: nosniff` invariants cannot be bypassed by a web server.

---

## 2. Module & Storage Contracts

### 2.1 `MediaModule` Lifecycle & Discovery

`PhrameCms\Media\MediaModule` implements `PhrameCms\Core\Contract\ModuleInterface` (see [Custom Module Extension Specification](../custom-modules.md)) and is auto-discoverable via Composer `extra.phramecms.modules`:

```json
{
  "name": "phramecms/media",
  "type": "library",
  "require": {
    "php": "^8.5",
    "ext-fileinfo": "*",
    "phramecms/core": "^0.1 || dev-main",
    "phramecms/database": "^0.1 || dev-main",
    "phramecms/config": "^0.1 || dev-main",
    "phramecms/entity": "^0.1 || dev-main",
    "psr/http-message": "^2.0"
  },
  "autoload": {
    "psr-4": { "PhrameCms\\Media\\": "src/" }
  },
  "extra": {
    "phramecms": {
      "modules": [
        "PhrameCms\\Media\\MediaModule"
      ]
    }
  }
}
```

#### Constructor & Optional Integration Constraints

- **Zero required constructor arguments**: `ModuleDiscovery` only auto-instantiates `extra.phramecms.modules` classes when `__construct()` has zero required parameters. `MediaModule::__construct()` therefore accepts only optional parameters with `null` defaults (matching `UserModule`, `EntityModule`, `ApiModule`, `McpModule`, and `AdminModule`).
- **Hard dependencies (`dependencies()`)**: `[DatabaseModule::NAME, ConfigModule::NAME, EntityModule::NAME]` (`'phrame.database'`, `'phrame.config'`, `'phrame.entity'`).
- **Optional module integrations**: Routes (`RouteProviderInterface`), OpenAPI alterations (`OpenApiAlterEvent`), CLI commands (`CommandInterface`), MCP resources (`McpResourceProviderInterface`), and Admin UI hooks (`AdminMenuProviderInterface`, `AdminTemplateNamespaceProviderInterface`, `FieldFormWidgetInterface`) are registered conditionally via `class_exists(...)` guards inside `register(ContainerBuilderInterface $builder)`, following the `UserModule` (`class_exists(HttpKernel::class)`) pattern.

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media;

use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Admin\Contract\FieldFormWidgetInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Api\Event\OpenApiAlterEvent;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Media\Config\MediaSettingsSchemaProvider;
use PhrameCms\Media\Contract\MediaStorageInterface;
use PhrameCms\Media\Contract\MediaUploadValidatorInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use Psr\Container\ContainerInterface;

final readonly class MediaModule implements ModuleInterface
{
    public const string NAME = 'phrame.media';

    public function __construct(
        private ?MediaStorageInterface $storage = null,
        private ?string $defaultLocalRoot = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [
            DatabaseModule::NAME,
            ConfigModule::NAME,
            EntityModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(MediaSettingsSchemaProvider::class, [ConfigSchemaProviderInterface::SERVICE_TAG]);
        $builder->autowire(MediaUploadValidator::class);
        $builder->alias(MediaUploadValidatorInterface::class, MediaUploadValidator::class);
        $builder->autowire(MediaStorageFactory::class);
        $builder->autowire(MediaSchemaProvisioner::class);

        // Storage adapter resolved from explicit override or media.settings config
        $builder->singleton(
            MediaStorageInterface::class,
            function (ContainerInterface $container): MediaStorageInterface {
                if ($this->storage !== null) {
                    return $this->storage;
                }

                $factory = $container instanceof TaggedContainerInterface
                    ? $container->getTyped(MediaStorageFactory::class, MediaStorageFactory::class)
                    : $container->get(MediaStorageFactory::class);
                \assert($factory instanceof MediaStorageFactory);

                $taggedAdapters = $container instanceof TaggedContainerInterface
                    ? $container->taggedAs(MediaStorageInterface::SERVICE_TAG, MediaStorageInterface::class)
                    : [];

                return $factory->create($this->defaultLocalRoot, $taggedAdapters);
            },
        );

        // Operations + Event subscribers
        $builder->autowire(MediaDeleteCleanupSubscriber::class, [EventSubscriberInterface::SERVICE_TAG]);
        $builder->autowire(MediaUploadOperation::class, [OperationRegistry::OPERATION_TAG]);
        $builder->autowire(MediaListOperation::class, [OperationRegistry::OPERATION_TAG]);
        $builder->autowire(MediaGetOperation::class, [OperationRegistry::OPERATION_TAG]);
        $builder->autowire(MediaDeleteOperation::class, [OperationRegistry::OPERATION_TAG]);
        $builder->autowire(MediaGcOperation::class, [OperationRegistry::OPERATION_TAG]);

        if (class_exists(HttpKernel::class)) {
            $builder->autowire(MediaRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
        }
        if (class_exists(OpenApiAlterEvent::class)) {
            $builder->autowire(MediaOpenApiSubscriber::class, [EventSubscriberInterface::SERVICE_TAG]);
        }
        if (class_exists(CliApplication::class)) {
            $builder->autowire(MediaUploadCliCommand::class, [CliApplication::COMMAND_TAG]);
            $builder->autowire(MediaGcCliCommand::class, [CliApplication::COMMAND_TAG]);
        }
        if (class_exists(McpResourceProviderInterface::class)) {
            $builder->autowire(MediaMcpResourceProvider::class, [McpResourceProviderInterface::SERVICE_TAG]);
        }
        if (class_exists(AdminResponder::class)) {
            $builder->autowire(MediaAdminMenuProvider::class, [AdminMenuProviderInterface::SERVICE_TAG]);
            $builder->autowire(MediaTemplateNamespaceProvider::class, [AdminTemplateNamespaceProviderInterface::SERVICE_TAG]);
            $builder->autowire(MediaPickerFieldWidget::class, [FieldFormWidgetInterface::SERVICE_TAG]);
        }
    }

    public function boot(ContainerInterface $container): void
    {
        $provisioner = $container instanceof TaggedContainerInterface
            ? $container->getTyped(MediaSchemaProvisioner::class, MediaSchemaProvisioner::class)
            : $container->get(MediaSchemaProvisioner::class);
        \assert($provisioner instanceof MediaSchemaProvisioner);

        // Idempotently ensure media entity type, image/document bundles, and field definitions exist.
        $provisioner->ensureProvisioned();
    }
}
```

Every service resolved in `register()` and `boot()` is explicitly registered on `$builder` with autowirable container dependencies:
- `MediaStorageFactory::__construct(ConfigManager $configManager)` resolves `ConfigManager` from `phrame.config` and accepts `MediaStorageInterface::SERVICE_TAG`-tagged adapters via `$container->taggedAs(...)` inside `MediaStorageInterface::class`.
- `MediaSchemaProvisioner::__construct(EntitySchemaRegistryInterface $schemaRegistry)` resolves `EntitySchemaRegistryInterface` from `phrame.entity`.

### 2.2 Storage Contracts & DTOs (`MediaStorageInterface`, `StoredObject`, `StoredStream`)

All blob I/O uses PSR-7 `Psr\Http\Message\StreamInterface` so uploads and downloads stream in bounded chunks without loading entire binaries into PHP memory.

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Storage;

use DateTimeImmutable;

final readonly class StoredObject
{
    public function __construct(
        public string $storageKey,
        public string $adapter,
        public int $sizeBytes,
        public string $sha256,
        public string $mimeType,
        public ?string $etag = null,
        public DateTimeImmutable $createdAt = new DateTimeImmutable('now'),
    ) {}
}
```

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Storage;

use Psr\Http\Message\StreamInterface;

final readonly class StoredStream
{
    public function __construct(
        public StreamInterface $stream,
        public int $sizeBytes,
        public string $mimeType,
        public ?string $etag = null,
    ) {}
}
```

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Contract;

use DateTimeImmutable;
use PhrameCms\Media\Exception\MediaStorageException;
use PhrameCms\Media\Storage\StoredObject;
use PhrameCms\Media\Storage\StoredStream;
use Psr\Http\Message\StreamInterface;

interface MediaStorageInterface
{
    public const string SERVICE_TAG = 'phrame.media_storage';

    public function adapterName(): string;

    /**
     * Persist a validated binary stream under an immutable randomized storage key.
     *
     * @param array<string, string> $metadata
     * @throws MediaStorageException
     */
    public function put(string $storageKey, StreamInterface $stream, string $mimeType, array $metadata = []): StoredObject;

    /**
     * Open a readable stream for the stored object.
     *
     * @throws MediaStorageException
     */
    public function get(string $storageKey): StoredStream;

    public function exists(string $storageKey): bool;

    /**
     * Idempotently remove a blob; missing keys MUST NOT throw.
     *
     * @throws MediaStorageException
     */
    public function delete(string $storageKey): void;

    /**
     * List storage keys matching an optional prefix (used by orphan GC).
     *
     * @return iterable<int, StoredObject>
     */
    public function listObjects(string $prefix = ''): iterable;

    /**
     * Return a time-limited pre-signed URL when supported by the adapter (e.g., S3),
     * or null when the HTTP layer should proxy-stream bytes directly.
     */
    public function temporaryUrl(string $storageKey, DateTimeImmutable $expiresAt, string $downloadFilename): ?string;
}
```

### 2.3 Upload Validation Contract (`MediaUploadValidatorInterface`, `ValidatedUpload`)

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Validation;

final readonly class ValidatedUpload
{
    public function __construct(
        public string $originalFilename,
        public string $sanitizedFilename,
        public string $detectedMimeType,
        public string $canonicalExtension,
        public int $sizeBytes,
        public string $sha256,
        public ?int $width = null,
        public ?int $height = null,
    ) {}
}
```

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Contract;

use PhrameCms\Media\Exception\UploadValidationException;
use PhrameCms\Media\Validation\ValidatedUpload;
use Psr\Http\Message\StreamInterface;

interface MediaUploadValidatorInterface
{
    /**
     * Inspect magic bytes, enforce size/MIME/dimension policies, and rewind $stream.
     *
     * @throws UploadValidationException
     */
    public function validate(
        StreamInterface $stream,
        string $clientFilename,
        string $targetBundle,
    ): ValidatedUpload;
}
```

### 2.4 `LocalFilesystemStorage` & S3 Adapter Extension Point

- **`LocalFilesystemStorage`** (the default local filesystem adapter implementing `MediaStorageInterface`):
  - Stores blobs under `$rootDirectory` outside `public/` (default `var/media`, configured via `media.settings.local_root` or environment/constructor override).
  - Enforces strict root containment: resolves `realpath($rootDirectory)`, rejects any key containing `..`, `\0`, leading `/`, or characters outside `\A[a-zA-Z0-9/_-]+\.[a-z0-9]+\z`, and verifies the resolved parent path does not escape `$rootDirectory` via symlinks.
  - Writes atomically via a temporary sibling file (`tempnam` inside `$rootDirectory . '/.tmp'`) hashed incrementally (`hash_init('sha256')`) with `0640` permissions, then promotes with `rename($tmpPath, $targetPath)`.
  - `temporaryUrl()` returns `null` so all local downloads flow through the authorization-checked streaming controller (Section 5.1).
- **S3-compatible Adapter Extension Point (`S3MediaStorage` / `phrame.media_storage`)**:
  - `MediaStorageFactory` maps `media.settings.storage_adapter` (`'local'` | `'s3'`) or custom tagged adapters (`MediaStorageInterface::SERVICE_TAG = 'phrame.media_storage'`) to the active `MediaStorageInterface`.
  - An S3 adapter implements `MediaStorageInterface` using AWS Signature V4 (`aws/aws-sdk-php` or `async-aws/s3` in an optional adapter package or `suggest` block), disables public bucket ACLs (`private` object ACL), and optionally returns a short-lived pre-signed `GetObject` URL from `temporaryUrl()` with `ResponseContentDisposition` and `ResponseContentType` pinned to the validated metadata when `media.settings.delivery_mode === 'redirect'`.

### 2.5 Future Hook Boundary: `MediaVariantGeneratorInterface`

On-the-fly image resizing, WebP/AVIF transcoding, and CDN image transformation pipelines are **out of scope for v1**. To ensure future modules (e.g., `phramecms/media-variants` or project hooks) integrate cleanly without breaking entity or storage contracts, `phramecms/media` reserves the following boundary:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Contract;

use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Media\Storage\StoredStream;

interface MediaVariantGeneratorInterface
{
    public const string SERVICE_TAG = 'phrame.media_variant_generator';

    public function supports(EntityRecord $media, string $variantName): bool;

    public function resolveOrGenerate(EntityRecord $media, string $variantName): StoredStream;
}
```

Variant keys are stored under a dedicated deterministic prefix (e.g., `variants/<media_id>/<variant_name>.<ext>`) so `EntityPostDeleteEvent` cleanup and `media.gc` can purge variants alongside the source blob.

### 2.6 Configuration Schema (`MediaSettingsSchemaProvider`)

`PhrameCms\Media\Config\MediaSettingsSchemaProvider` implements `PhrameCms\Config\Contract\ConfigSchemaProviderInterface` (`SERVICE_TAG = 'phrame.config_schema'`), matching `AdminSettingsSchemaProvider` conventions:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Media\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class MediaSettingsSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string CONFIG_NAME = 'media.settings';
    public const string JSON_SCHEMA_DRAFT = 'https://json-schema.org/draft/2020-12/schema';

    public function prefix(): string
    {
        return self::CONFIG_NAME;
    }

    /** @return array<string, mixed> */
    public function schema(): array
    {
        return [
            '$schema' => self::JSON_SCHEMA_DRAFT,
            'title' => 'Media Settings',
            'type' => 'object',
            'properties' => [
                'storage_adapter' => [
                    'type' => 'string',
                    'enum' => ['local', 's3'],
                    'default' => 'local',
                ],
                'local_root' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'default' => 'var/media',
                ],
                'max_file_size_bytes' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 10_485_760,
                ],
                'max_image_width' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 10_000,
                ],
                'max_image_height' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'default' => 10_000,
                ],
                'allowed_image_mimes' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'minLength' => 3],
                    'default' => [
                        'image/jpeg',
                        'image/png',
                        'image/webp',
                        'image/gif',
                        'image/avif',
                    ],
                ],
                'allowed_document_mimes' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'minLength' => 3],
                    'default' => [
                        'application/pdf',
                        'text/plain',
                        'text/csv',
                        'application/json',
                    ],
                ],
                'allow_svg' => [
                    'type' => 'boolean',
                    'default' => false,
                ],
                'delivery_mode' => [
                    'type' => 'string',
                    'enum' => ['proxy', 'redirect'],
                    'default' => 'proxy',
                ],
                'cache_max_age_seconds' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'default' => 31_536_000,
                ],
                'gc_grace_period_seconds' => [
                    'type' => 'integer',
                    'minimum' => 60,
                    'default' => 3_600,
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
```

---

## 3. Entity Model & Metadata Schema

### 3.1 Canonical `media` Entity Type & Starter Bundles

`MediaSchemaProvisioner` registers the `media` entity type and starter bundles idempotently through `PhrameCms\Entity\Contract\EntitySchemaRegistryInterface`:

| Definition Class | Identifier / Constructor Arguments | Key Settings |
| :--- | :--- | :--- |
| `EntityTypeDefinition` | `id: 'media'`, `label: 'Media'`, `description: 'Managed binary media assets'` | `revisionable: true`, `translatable: false` |
| `BundleDefinition` | `entityType: 'media'`, `id: 'image'`, `label: 'Image'` | `defaultState: WorkflowState::Draft`, `labelTemplate: '{filename}'` |
| `BundleDefinition` | `entityType: 'media'`, `id: 'document'`, `label: 'Document'` | `defaultState: WorkflowState::Draft`, `labelTemplate: '{filename}'` |

> **Default Workflow State**: Starter bundles default to `WorkflowState::Draft` so newly uploaded assets are never prematurely exposed to `read_published` anonymous consumers until explicitly published (upload APIs/Admin UI may transition or create directly in `published` when the actor holds `entity.media.<bundle>.transition`).

### 3.2 Field Storage & Field Instance Definitions

`phramecms/entity` splits field metadata into reusable **`FieldStorageDefinition`** (`entityType`, `name`, `type`, `cardinality`, `settings`) and per-bundle **`FieldInstanceDefinition`** (`entityType`, `bundle`, `fieldName`, `label`, `required`, `defaultValue`, `constraints`, `apiVisible`).

#### Shared Storages (`entityType: 'media'`) & Instances (`image` + `document`)

| Field Name | `FieldStorageDefinition::type` | Cardinality | Attached Bundles | `required` | `apiVisible` | Constraints / Notes |
| :--- | :--- | :-: | :--- | :-: | :-: | :--- |
| `filename` | `string` | `1` | `image`, `document` | `true` | `true` | `maxLength: 255`; sanitized display filename |
| `mime_type` | `string` | `1` | `image`, `document` | `true` | `true` | `maxLength: 127`; server-detected via `finfo` |
| `size_bytes` | `integer` | `1` | `image`, `document` | `true` | `true` | `minimum: 1`; exact byte count computed on write |
| `sha256` | `string` | `1` | `image`, `document` | `true` | `true` | `pattern: '^[a-f0-9]{64}$'`; lowercase hex digest |
| `storage_key` | `string` | `1` | `image`, `document` | `true` | `false` | `maxLength: 255`; opaque random UUID/hash key outside `public/`; suppressed from JSON:API responses once `PhrameCMS/api` enforces `apiVisible: false` |

> **`apiVisible: false` Upstream Prerequisite**: `FieldInstanceDefinition::$apiVisible` already exists in `phramecms/entity`, **however** `phramecms/api` (`ResourceSerializer::serializeEntity()` and `OpenApiGenerator`) on `main` does not yet filter out fields with `apiVisible === false` (unless explicit `?fields[...]` sparse fieldsets are supplied). Enforcing `apiVisible: false` in `ResourceSerializer` and `OpenApiGenerator` is tracked as a Wave 3 prerequisite in `PhrameCMS/api` ([Section 6](#6-implementation-wave-plan)). As defense-in-depth, `storage_key` is always an opaque random UUID/hash key (`YYYY/MM/<uuid>.<ext>`) outside `public/`, never a filesystem path.

#### Image-Only Storages (`entityType: 'media'`) & Instances (`image`)

| Field Name | `FieldStorageDefinition::type` | Cardinality | Attached Bundles | `required` | `apiVisible` | Constraints / Notes |
| :--- | :--- | :-: | :--- | :-: | :-: | :--- |
| `alt` | `string` | `1` | `image` | `false` | `true` | `maxLength: 512`; accessible alternative text |
| `width` | `integer` | `1` | `image` | `true` | `true` | `minimum: 1`; extracted server-side from raster stream |
| `height` | `integer` | `1` | `image` | `true` | `true` | `minimum: 1`; extracted server-side from raster stream |
| `focal_point` | `json` | `1` | `image` | `false` | `true` | Schema: `{ "type": "object", "required": ["x", "y"], "properties": { "x": { "type": "number", "minimum": 0, "maximum": 1 }, "y": { "type": "number", "minimum": 0, "maximum": 1 } }, "additionalProperties": false }` |

#### Linking Content to Media (`entity_reference`)

- Content bundles reference `media` entities via standard **`entity_reference`** (`target_entity_type: 'media'`, `target_bundles: ['image', 'document']` or `['image']`), storing the target entity ID.
- In `phramecms/entity`, `DatabaseEntityRepository::extractEntityReferences()` / `normalizeFields()`, `DatabaseEntityFieldIndex::INDEXABLE_TYPE_COLUMNS`, and `EntityFieldPreviewer` all key specifically on `$storage->type === 'entity_reference'`, and `EntityReferenceIndexInterface` has no custom field-type registration API. Using standard `entity_reference` (rather than a separate custom field type) guarantees that `EntityReferenceIndexInterface`, `DatabaseEntityFieldIndex`, target existence/bundle validation, and `EntityReferencedException` delete protection work natively with zero bypass.
- For Admin UI form rendering, the Wave 3 `PhrameCMS/admin` media-picker prerequisite extends `SchemaFormMapper` / `FieldFormWidgetInterface` with context-aware widget resolution inspecting `$storage->settings['target_entity_type'] === 'media'` (Section 5.3).

### 3.3 Server-Owned Metadata Immutability

`MediaMetadataGuardSubscriber` (subscribing to `EntityPreSaveEvent` at high priority) prevents clients from tampering with server-computed binary invariants via `entity.update` or `/api/v1/content/media/{bundle}/{id}`:

- On updates (`!$event->isNew`), any attempt to modify `storage_key`, `sha256`, `size_bytes`, or `mime_type` without an internal upload context throws `ValidationException` (`422`), ensuring metadata always matches the underlying stored blob.
- Editable fields (`filename`, `alt`, `focal_point`, workflow `state`) remain updatable through standard `entity.update` / `entity.transition` operations and Change Proposals (`phramecms/proposal`).

### 3.4 Reference-Integrity Delete Protection

Because `media` is a first-class entity type referenced via `EntityReferenceIndexInterface`:

- `EntityDeleteOperation` (`entity.delete`) calls `$this->referenceIndex->countReferencing($id)` and throws `PhrameCms\Entity\Exception\EntityReferencedException::forTarget(...)` (HTTP `409 Conflict`, including up to 10 sample `EntityReferenceUsage` records) unless `force: true` is explicitly passed.
- Note that `DatabaseEntityRepository::delete()` itself does **not** check `EntityReferenceIndexInterface`. Therefore, `media.delete` and the Admin UI delete action **MUST** execute through `OperationBus` (`entity.delete` or `media.delete` delegating to the same `EntityReferenceIndexInterface` check) rather than calling `EntityRepositoryInterface::delete()` directly.

### 3.5 Transactional Orphan Blob Cleanup & Garbage Collection

Blob storage lives outside the relational database, so PhrameCMS uses a three-layer consistency strategy to eliminate both dangling DB rows and orphaned blobs:

1. **Failed-upload rollback (`try/finally` compensating delete)**:
   - `MediaUploadService` validates the stream, writes the blob to `MediaStorageInterface::put($storageKey, ...)`, and then invokes `EntityRepositoryInterface::create('media', $bundle, ...)`.
   - If entity validation, pre-save hooks, or the DB transaction throws any `Throwable`, the catch block immediately calls `$this->storage->delete($storageKey)` before rethrowing.
2. **Post-commit blob deletion (`EntityPreDeleteEvent` + `EntityPostDeleteEvent` + `ConnectionInterface::afterCommit()`)**:
   - `DatabaseEntityRepository::delete()` dispatches `EntityPreDeleteEvent` before `runInTransaction()` (allowing listeners to inspect or veto deletion before any DB state changes) and `EntityPostDeleteEvent` strictly **after** the transaction commits.
   - `MediaDeleteCleanupSubscriber` listens to `EntityPostDeleteEvent` for `$event->record->entityType === 'media'`. To guarantee safety even if a future caller triggers cleanup inside an outer transaction, `MediaDeleteCleanupSubscriber` schedules blob removal inside `ConnectionInterface::afterCommit(...)` (verified upstream contract in [`PhrameCMS/database#16`](https://git.itsup.dk/PhrameCMS/database/issues/16), `feat/issue-16-after-commit`):
     - If the outer transaction rolls back, the `afterCommit` callback is discarded and live blobs are never deleted.
     - If `MediaStorageInterface::delete()` fails after DB commit (e.g., transient S3 outage), the error is logged with correlation ID without throwing, leaving the blob for periodic GC.
3. **Periodic Garbage Collection (`media.gc` / `./bin/phrame media:gc`)**:
   - Scans `MediaStorageInterface::listObjects()`, skips objects newer than `media.settings.gc_grace_period_seconds` (default `3600` seconds, preventing races with concurrent uploads), cross-checks remaining `storage_key` values against the `media` entity index, and deletes unreferenced blobs (supporting `dryRun: true` previews).

---

## 4. Security Threat Model & Invariants

### 4.1 Threat Matrix & Mitigations

| Threat | Attack Vector | Required Invariant / Mitigation | Enforcement Point |
| :--- | :--- | :--- | :--- |
| **Web-shell / RCE upload** | Uploading `.php`, `.phtml`, `.phar`, or `.htaccess` into a web-served directory | Store all blobs outside `public/` under opaque randomized UUID/hash keys (`YYYY/MM/<uuid>.<ext>`, never raw filesystem paths); suppress `storage_key` from JSON:API/OpenAPI via upstream `PhrameCMS/api` `apiVisible: false` enforcement; never execute PHP on uploaded paths | `LocalFilesystemStorage`, `MediaStorageInterface`, `ResourceSerializer` (`api`) |
| **Stored XSS via SVG / HTML / Polyglot** | Uploading `image/svg+xml` with `<script>`, HTML disguised as `.png`, or polyglot payloads | Reject SVG, HTML, XHTML, JS, and executables by default (`allow_svg: false`); allowlist raster images (`jpeg`, `png`, `webp`, `gif`, `avif`) + explicit safe docs (`pdf`, `txt`, `csv`, `json`); parse raster images (`getimagesizefromstring()` / image info) | `MediaUploadValidator`, `media.settings` |
| **Future SVG opt-in XSS** | Enabling `allow_svg: true` without sanitization | Any future `allow_svg: true` implementation MUST pass a strict server-side XML/SVG sanitizer stripping `<script>`, `on*`, `<foreignObject>`, `data:` URIs, and external `xlink:href` before storage, and serve with `Content-Security-Policy: default-src 'none'; sandbox` | `MediaUploadValidator`, `MediaDownloadController` |
| **Content-Type & extension spoofing** | Sending `Content-Type: image/png` on an executable or HTML file | Ignore client `Content-Type` and client extension for type decisions; inspect raw stream bytes with `finfo(FILEINFO_MIME_TYPE)` and map MIME -> canonical extension | `MediaUploadValidator` |
| **Path traversal / null-byte injection** | Client filename `../../etc/passwd` or `avatar.png\0.php` | Never use client filename in `storage_key`; sanitize display `filename` with `basename()` + control-char stripping; `LocalFilesystemStorage` verifies `realpath` containment | `MediaUploadValidator`, `LocalFilesystemStorage` |
| **DoS (disk, memory, image bomb)** | 10 GB upload stream or 50,000x50,000 decompression bomb | Stream in `8192`-byte chunks with early byte-limit abort (`413 Payload Too Large`); reject raster images exceeding `max_image_width` / `max_image_height` (`422`) | `MediaUploadValidator`, `MediaUploadController` |
| **MIME sniffing on download** | Browser executes uploaded `text/plain` or disguised blob as HTML/JS | Always send `X-Content-Type-Options: nosniff`; send `Content-Security-Policy: default-src 'none'; sandbox` on downloads; force `Content-Disposition: attachment` for documents (`inline` allowed only for verified raster images) | `MediaDownloadController` |
| **Existence oracle & private asset leak** | Guessing UUID/ID of `draft` or `archived` media while unauthenticated | Enforce `entity.media.<bundle>.read_published`; return `404 Not Found` (never `403`) when a `.read_published`-only actor requests a non-published asset; emit `Cache-Control: private, no-store` on non-published/private responses | `MediaDownloadController`, `EntityGetOperation` |
| **Local File Inclusion (LFI) via operations** | Remote MCP/HTTP caller passing `source_path: "/etc/shadow"` | Remote `media.upload` operations MUST NOT accept arbitrary server filesystem paths; only local CLI (`media:upload`) reads local operator files before passing bytes/stream into the validator | `MediaUploadOperation`, `MediaUploadCliCommand` |
| **CSRF / XSS in Admin UI** | Forged upload/delete POST or inline script execution in `/admin/media` | Routes use `meta: ['auth' => 'session']` + `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE` (`_csrf` / `X-CSRF-Token`); all picker/library JS lives in external `'self'` scripts under `AdminSecurityHeadersMiddleware` CSP | `MediaRouteProvider`, `AdminSecurityHeadersMiddleware` |

### 4.2 RBAC Permissions & Public vs. Private Delivery

`phramecms/media` integrates with `PhrameCms\User\Security\RbacPolicyEnforcer`:

| Permission String | Purpose |
| :--- | :--- |
| `media.upload` | Upload new binary files (HTTP `POST /api/v1/media/upload`, CLI `media:upload`, MCP `media_upload`, Admin `/admin/media/upload`) |
| `entity.media.<bundle>.read` | Read metadata and download binary bytes for `media` entities in **any** workflow state (`draft`, `in_review`, `published`, `archived`) |
| `entity.media.<bundle>.read_published` | Read metadata and download binary bytes **only** when `$record->state === WorkflowState::Published` (`404` otherwise); designed for `role_anonymous` or public API consumers |
| `entity.media.<bundle>.update` | Update mutable metadata (`alt`, `filename`, `focal_point`) |
| `entity.media.<bundle>.transition` | Publish/archive media entities across workflow states |
| `entity.media.<bundle>.delete` | Delete media entities (triggers `EntityPostDeleteEvent` + `afterCommit()` blob cleanup) |
| `media.gc` | Run orphan blob garbage collection (`media.gc` / `./bin/phrame media:gc`) |

> **RBAC Wildcard Note**: `RbacPolicyEnforcer::matchesPermission()` only permits trailing prefix wildcards (`*` or `entity.media.*`) in granted role permissions — middle wildcards such as `entity.media.*.read` are rejected for role grants, whereas `OperationMetadata::$discoveryPermissionPatterns` supports segment patterns (`entity.media.*.read`, `entity.media.*.read_published`) for `OperationVisibilityEnforcerInterface::canDiscover()`.

#### Public vs. Private Media Delivery Flow (`GET /api/v1/media/{id}/download`)

1. The route sets `meta: ['optional_auth' => true]` (`PhrameCMS/user#27`):
   - Requests without an `Authorization` header receive `AuthenticatedActor::anonymous()` (resolved against `role_anonymous` in `RbacPolicyEnforcer`).
   - Requests carrying an invalid `Authorization: Bearer ...` header still fail fast with `401 Unauthorized`.
   - Admin UI thumbnail previews under `/admin/media/{id}/preview` use `meta: ['auth' => 'session']` + `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE` so browser cookie sessions work seamlessly.
2. The controller checks `PolicyEnforcerInterface`:
   - If the actor holds `entity.media.<bundle>.read`, serve any state (`Cache-Control: private, no-store` if `state !== Published`; `Cache-Control: public, max-age=<ttl>, immutable` if `Published` and unauthenticated/public).
   - Otherwise, assert `entity.media.<bundle>.read_published` (`PhrameCMS/entity#37`, `PhrameCMS/api#14`): if `$record->state !== WorkflowState::Published`, throw `404 Not Found` to prevent existence-oracle leaks.
3. Supports conditional requests (`If-None-Match` against `"<sha256>"` -> `304 Not Modified`) and streams the body via `StreamInterface` in `8192`-byte chunks (matching `ResponseEmitter`), or issues a `302` redirect to a short-lived pre-signed URL when `delivery_mode === 'redirect'` and `MediaStorageInterface::temporaryUrl()` returns non-null.

---

## 5. Transport & UX Surfaces

### 5.1 REST API & OpenAPI 3.1 (`RouteProviderInterface` + `OpenApiAlterEvent`)

| Route Name | Method & Path | Auth `meta` | Purpose |
| :--- | :--- | :--- | :--- |
| `media.api.upload` | `POST /api/v1/media/upload` | `[]` (Bearer required) | Multipart upload (`file`, `bundle`, optional `alt`, `focal_point`, `state`); returns `201 Created` JSON:API `media` resource + download link |
| `media.api.download` | `GET /api/v1/media/{id}/download` | `['optional_auth' => true]` | Authorized streaming binary download (or `302` pre-signed redirect) with `nosniff`, `ETag`, `Content-Disposition`, and `Cache-Control` |
| `media.api.upload_staged` | `POST /api/v1/media/upload-staged/{token}` | `['public' => true]` (HMAC-signed short-lived token) | Optional two-step binary upload target initiated by MCP/SDK flows (validates token signature, expiry, max size, and actor binding) |

- **JSON:API Metadata Endpoints**: Provided automatically by `phramecms/api` at `/api/v1/content/media/image` and `/api/v1/content/media/document`.
- **Upload Request Handling**: Because `skeleton/public/index.php` wires `Nyholm\Psr7Server\ServerRequestCreator` with `UploadedFileFactoryInterface`, `MediaUploadController` reads `ServerRequestInterface::getUploadedFiles()['file']` (`UploadedFileInterface`) cleanly in both SAPI and in-process `HttpKernel` tests. Errors emit RFC 9457 `application/problem+json` (`413`, `415`, `422`, `409`).
- **OpenAPI 3.1 Integration**: `MediaOpenApiSubscriber` implements `EventSubscriberInterface` listening to `PhrameCms\Api\Event\OpenApiAlterEvent` and merges the `/api/v1/media/upload` (`multipart/form-data`, `format: binary`) and `/api/v1/media/{id}/download` path items and schemas into `$event->spec`.

### 5.2 Core Operations, CLI & MCP

`phramecms/media` registers first-class operations implementing `PhrameCms\Core\Contract\OperationInterface` (`ExecutionContext`, `OperationMetadata`, `OperationResult`) under `OperationRegistry::OPERATION_TAG`:

| Canonical Operation | MCP Tool Name (`McpServer::toToolName()`) | Mutates / Dry-Run | Behavior & Binary Payload Strategy |
| :--- | :--- | :---: | :--- |
| `media.upload` | `media_upload` | `true` / `true` | Validates and stores a bounded base64 payload (capped at `<= 1 MiB` in JSON Schema) for small assets/tests, or accepts a completed `staged_upload_token` from `media.upload_init`; `dry_run: true` runs full validation without writing storage or DB |
| `media.upload_init` | `media_upload_init` | `false` / `false` | Issues a short-lived signed upload token + HTTP `POST /api/v1/media/upload-staged/{token}` URL so AI agents can hand off large binary uploads without exceeding MCP JSON-RPC limits |
| `media.list` | `media_list` | `false` / `false` | Delegates to `EntityListOperation` scoped to `entityType: 'media'`, preserving `read_published` filtering and `discoveryPermissionPatterns` |
| `media.get` | `media_get` | `false` / `false` | Delegates to `EntityGetOperation` scoped to `entityType: 'media'` and enriches output with download endpoint metadata |
| `media.delete` | `media_delete` | `true` / `true` | Delegates to `EntityDeleteOperation` (`EntityReferencedException` unless `force: true`), triggering post-commit blob deletion |
| `media.gc` | `media_gc` | `true` / `true` | Scans and purges orphan blobs past `gc_grace_period_seconds`; `dry_run: true` reports candidate keys and reclaimable bytes |

- **CLI (`CommandInterface`, tagged `CliApplication::COMMAND_TAG`)**:
  - `./bin/phrame media:upload <file> [--bundle=image|document] [--alt=...] [--publish] [--json]` — opens the operator's local file stream, validates via `MediaUploadValidatorInterface`, persists via `MediaStorageInterface`, and records metadata/audit through `OperationBus` (using an internal stream registry or service rather than exposing filesystem paths on `OperationBus`).
  - `./bin/phrame media:gc [--dry-run] [--json]` — executes `media.gc` through `OperationBus`.
- **MCP (`McpServer` + `McpResourceProviderInterface`)**:
  - Tool names follow `McpServer::toToolName()` (`media_upload`, `media_upload_init`, `media_list`, `media_get`, `media_delete`, `media_gc`).
  - `MediaMcpResourceProvider` (`McpResourceProviderInterface::SERVICE_TAG`) exposes read-only `phrame://media/settings` and `phrame://media/summary` resources guarded by `PolicyEnforcerInterface`.

### 5.3 Admin UI (`/admin/media`) & Reusable Picker (`FieldFormWidgetInterface`)

- **Navigation & Templates**:
  - `MediaAdminMenuProvider` (`AdminMenuProviderInterface::SERVICE_TAG`) registers a `Media` link at `/admin/media` in group `'content'`.
  - `MediaTemplateNamespaceProvider` (`AdminTemplateNamespaceProviderInterface::SERVICE_TAG`) registers the `@media` Twig namespace (preserving project override precedence at `templates/admin/modules/media/`).
  - All routes under `/admin/media*` set `meta: ['auth' => 'session']` + `middlewares: [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE]` (session cookie + CSRF verification), delegate CMS actions through `OperationBus` (`ActorType::Human`), and render via `AdminResponder::renderPage()`.
- **Library Features**:
  - Grid/table filterable by bundle (`image` / `document`), workflow state, and filename search.
  - Upload form (`multipart/form-data` with `_csrf` token), metadata/alt/focal-point editor, workflow publish/archive controls, usage count display, and safe delete button surfacing `EntityReferencedException` references (`409`).
- **CSP Compliance (`AdminSecurityHeadersMiddleware`)**:
  - `AdminSecurityHeadersMiddleware` enforces `script-src 'self'; style-src 'self'` on all `/admin*` routes (zero inline `<script>` or `<style>`). Interactive picker modals and thumbnail previews load external `'self'` JS/CSS served via `MediaRouteProvider` / `AdminThemeInterface` asset hooks (e.g., `/admin/assets/media-picker.js`).
- **Reusable Media Picker Widget (`MediaPickerFieldWidget`)**:
  - Because `DatabaseEntityRepository`, `DatabaseEntityFieldIndex`, and `EntityFieldPreviewer` index `entity_reference` specifically, content-to-media links use standard `entity_reference` (`target_entity_type: 'media'`). On `phramecms/admin` `main`, `SchemaFormMapper::resolveWidget(string $fieldType)` only inspects `$storage->type`, and `FormFieldDescriptor::INPUT_TYPES` restricts `inputType()` to standard HTML scalar types (`text`, `textarea`, `number`, `checkbox`, etc. — excluding `'hidden'` and `'file'`).
  - Therefore, the Wave 3 **`PhrameCMS/admin`** media-picker prerequisite extends `SchemaFormMapper` and widget resolution (e.g., an optional context-aware companion interface or optional context method inspected by `SchemaFormMapper` checking `$storage->type === 'entity_reference' && ($storage->settings['target_entity_type'] ?? null) === 'media'`, while keeping `FieldFormWidgetInterface::supports(string $fieldType): bool` backward-compatible and `inputType()` within `FormFieldDescriptor::INPUT_TYPES`).
  - `phramecms/media` registers **`MediaPickerFieldWidget`** (implementing `FieldFormWidgetInterface` plus the context-aware extension):
    - `supports(string $fieldType): bool` returns `false` so legacy type-only callers never hijack non-media `entity_reference` fields, while context-aware resolution matches `entity_reference` fields with `$storage->settings['target_entity_type'] === 'media'`.
    - `inputType(...)` returns `'text'` (valid in `FormFieldDescriptor::INPUT_TYPES`).
    - `template()` returns `'@media/widgets/media_picker.html.twig'`, which renders the bound entity ID input, live thumbnail/filename summary, and a CSP-compliant trigger button wired by `/admin/assets/media-picker.js` to browse/upload via `/admin/media/picker`.
    - `coerce()` trims and validates the submitted entity ID (`FieldCoercionResult::value()` / `empty()` / `errors()`).

### 5.4 `phramecms/php-sdk` Helpers

To support binary uploads and streaming downloads cleanly in `phramecms/php-sdk`:

1. **Extend `PhrameClientInterface` (backwards-compatible)**:
   - Add `public function media(): MediaClientInterface;` to `PhrameClientInterface`, with an optional `?MediaClientInterface $media = null` trailing constructor argument on `PhrameClient` (matching `$configs`, `$schemas`, `$content`) plus support in `FakePhrameClient` and `PhrameCmsBundle`.
2. **Extend `HttpTransportInterface` for Multipart & Raw Streams**:
   - `HttpTransport::request()` currently JSON-encodes `?array $body` and decodes JSON responses via `decodeJsonObject()`, throwing `TransportException` on binary payloads. Add dedicated non-JSON methods on `HttpTransportInterface` (or a companion `BinaryHttpTransportInterface`):
     - `uploadMultipart(string $path, string $fieldName, StreamInterface|string $streamOrPath, string $filename, array $fields = [], ?string $mimeType = null, ?string $idempotencyKey = null): ResponseData`
     - `download(string $path, array $query = [], array $headers = []): RawResponse` (returning status code, headers, and PSR-7 `StreamInterface`).
3. **`MediaClientInterface` surface**:
   - `upload(StreamInterface|string $file, string $bundle = 'image', ?string $filename = null, ?string $alt = null, ?string $state = null, ?string $idempotencyKey = null): ResourceObject`
   - `download(string $id): RawResponse`
   - `list(?ContentQuery $query = null, string $bundle = 'image'): ResourceCollection`
   - `get(string $id, string $bundle = 'image'): ResourceObject`
   - `delete(string $id, string $bundle = 'image', bool $force = false): MutationResult`

---

## 6. Implementation Wave Plan

Because `PhrameCMS/media` does not exist yet and no follow-up media issues exist in `admin`, `php-sdk`, `skeleton`, or `cms`, the work decomposes into the following ordered Forgejo issues:

### Prerequisites & Parallel Track

- **Already Split (Independent Immediate Work)**:
  - `PhrameCMS/entity#36` — Built-in `UrlFieldType`, `EmailFieldType`, `ColorFieldType`.
  - `PhrameCMS/admin#33` — HTML5 `url`/`email`/`color` form inputs & Schema Builder support.
- **Upstream Platform Dependencies**:
  - `PhrameCMS/database#16` — `ConnectionInterface::afterCommit()` (required before transactional blob cleanup in Wave 2).
  - `PhrameCMS/user#27` (merged), `PhrameCMS/entity#37` (`read_published`), `PhrameCMS/api#14` (`read_published` HTTP/OpenAPI) (required before anonymous/public download testing in Wave 3).
  - `PhrameCMS/api` follow-up (see Order 7 below) — enforce `FieldInstanceDefinition::$apiVisible === false` in `ResourceSerializer::serializeEntity()` and `OpenApiGenerator` so `storage_key` is omitted from JSON:API payloads and OpenAPI schemas.
  - `PhrameCMS/admin` follow-up (see Order 10 below) — context-aware `SchemaFormMapper` / `FieldFormWidgetInterface` resolution for `entity_reference` fields with `target_entity_type: 'media'`.

### Ordered Follow-Up Issues

| Order | Wave | Target Repo | Proposed Issue Title | Depends On |
| :-: | :--- | :--- | :--- | :--- |
| 1 | Wave 0 | `PhrameCMS/media` | `chore(media): bootstrap repository, composer.json, AGENTS.md, and Forgejo Actions CI` | `cms#13` (this RFC) |
| 2 | Wave 1 | `PhrameCMS/media` | `feat(media): define MediaStorageInterface, StoredObject, StoredStream, MediaUploadValidatorInterface, and MediaVariantGeneratorInterface contracts` (`kind/contract`) | `Order 1 (media#1)` |
| 3 | Wave 1 | `PhrameCMS/media` | `feat(media): implement LocalFilesystemStorage, finfo MediaUploadValidator, and media.settings ConfigSchemaProvider` | `Order 2 (media#2)` |
| 4 | Wave 1 | `PhrameCMS/media` | `feat(media): implement MediaStorageFactory and S3MediaStorage adapter contract` | `Order 2 (media#2)` |
| 5 | Wave 2 | `PhrameCMS/media` | `feat(media): implement MediaModule, media entity type, image/document starter bundles, and metadata guard` | `Order 3 (media#3)`, `Order 4 (media#4)` |
| 6 | Wave 2 | `PhrameCMS/media` | `feat(media): implement upload rollback, afterCommit post-delete blob cleanup, and media.gc operation` | `Order 5 (media#5)`, `database#16` |
| 7 | Wave 3 | `PhrameCMS/api` | `feat(api): enforce FieldInstanceDefinition::$apiVisible in ResourceSerializer and OpenApiGenerator` | `cms#13` |
| 8 | Wave 3 | `PhrameCMS/media` | `feat(media): add REST multipart upload, streaming download routes, RBAC/read_published delivery, and OpenApiAlterEvent integration` | `Order 5 (media#5)`, `Order 6 (media#6)`, `Order 7 (api apiVisible)`, `entity#37`, `api#14` |
| 9 | Wave 3 | `PhrameCMS/media` | `feat(media): add media.* Operations, CLI media:upload/media:gc commands, and MCP media tools/resources` | `Order 5 (media#5)`, `Order 6 (media#6)`, `Order 8 (media#7)` |
| 10 | Wave 3 | `PhrameCMS/admin` | `feat(admin): add context-aware SchemaFormMapper widget resolution for targeted entity_reference fields` | `cms#13` |
| 11 | Wave 3 | `PhrameCMS/media` | `feat(media): add /admin/media library UI, CSP-compliant assets, and MediaPickerFieldWidget` | `Order 8 (media#7)`, `Order 9 (media#8)`, `Order 10 (admin widget)` (coordinated with `admin#33` UI conventions) |
| 12 | Wave 3 | `PhrameCMS/php-sdk` | `feat(sdk): add MediaClientInterface and multipart/stream support to HttpTransportInterface` | `Order 8 (media#7)` |
| 13 | Wave 4 | `PhrameCMS/skeleton` | `feat(skeleton): add var/media storage directory, .gitignore rules, and nginx/dev configuration` | `Order 8 (media#7)` |
| 14 | Wave 4 | `PhrameCMS/cms` | `feat(cms): bundle phramecms/media in metapackage, mark RFC 001 Implemented, update README Included Modules, and add media E2E tests` | `Order 8 (media#7)`, `Order 9 (media#8)`, `Order 11 (media#9)`, `Order 13 (skeleton)` |
