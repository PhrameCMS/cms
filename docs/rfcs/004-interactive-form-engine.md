# PhrameCMS — RFC 004: Interactive Form Engine (`phramecms/form`)

> **Historical Record:** This RFC was implemented in `v0.3.0` and is retained as an architectural decision record. For current contracts, APIs, and usage, treat [`PhrameCMS/form`](https://github.com/PhrameCMS/form), [`PhrameCMS/admin`](https://github.com/PhrameCMS/admin), and [`PhrameCMS/docs`](https://github.com/PhrameCMS/docs) as the authoritative source of truth.

- **Status**: Implemented
- **Target Package(s)**: `phramecms/form` (`PhrameCms\Form\`), `phramecms/admin`, `phramecms/cms`, `phramecms/skeleton`
- **Tracking Issue**: [`PhrameCMS/cms#15`](https://github.com/PhrameCMS/cms/issues/15)
- **Implemented In**: [`PhrameCMS/form`](https://github.com/PhrameCMS/form) (`v0.3.0`), [`PhrameCMS/admin`](https://github.com/PhrameCMS/admin) (`v0.3.0`), [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) (`v0.3.0`), [`PhrameCMS/skeleton`](https://github.com/PhrameCMS/skeleton) (`v0.3.0`), and [`PhrameCMS/docs`](https://github.com/PhrameCMS/docs)
- **Prerequisites**:
  - `phramecms/routing` (`v0.2.1`): `CsrfMiddleware`, `RequestHelper`, `SafeUrlValidator`, `SessionRoute`
  - `phramecms/user` (`v0.2.0`): `SessionAuthMiddleware`, `HttpRequestContext`
  - `phramecms/theme` ([RFC 003](003-shared-theming-and-view-layer.md), Wave 1): `TemplateRendererInterface`, `SiteTemplateNamespaceProviderInterface`, `SiteAssetProviderInterface`, `TemplateFilterProviderInterface`, `HtmlResponderInterface`

This RFC specifies the architecture, PHP 8.5 contracts, scoped widget system, standalone public-form workflow, optional `phramecms/theme` rendering bridge, security threat model, clean-cut `phramecms/admin` migration, and implementation wave plan for a dedicated **Interactive Form Engine** package, **`phramecms/form`**.

---

## 1. Goals & Non-Goals

### 1.1 Why Standalone `phramecms/form` (Separation from `phramecms/admin` and `phramecms/theme`)

Once [RFC 003 (`phramecms/theme`)](003-shared-theming-and-view-layer.md) extracts Twig rendering, themes, and static asset serving out of `phramecms/admin`, the remaining obstacle for public frontend themes and custom modules that need **interactive web forms** is that the entire form engine still lives inside `phramecms/admin`:

1. **Custom field widgets are coupled to `phramecms/admin`**: Third-party modules defining a custom `FieldTypeInterface` (such as a `money` or `rating` field) must depend on `phramecms/admin` just to implement `FieldFormWidgetInterface` and tag `phrame.admin_field_widget` — even when they want that widget to work in public member/submission forms or on installations where `/admin` is disabled.
2. **Public themes cannot reuse PhrameCMS's schema-driven form coercion, validation, or controls**: Building a public contact form, user profile form, or front-end entity submission form currently forces theme authors to hand-roll input coercion, checkbox/number/color/repeater normalization, JSON Schema validation, error mapping, and HTML form markup.
3. **Admin-only form assumptions are baked into the current form layer**: `admin/templates/partials/form_fields.html.twig` hardcodes `name="fields[...]"`, `id="field_..."`, Admin-specific CSS classes, `admin_enum_label`, and Admin's rich Markdown/JSON editor toolbars. Public themes need configurable field-name prefixes (including flat `name="email"`), collision-free DOM ID prefixes for multi-form pages, `'password'`/`'hidden'` inputs, and clean separation between Admin-only editor widgets and public site controls.
4. **`phramecms/form` must stay Twig-free and HTTP-free**: Keeping `phramecms/form`'s required dependency footprint limited to `phramecms/core` and `phramecms/entity` lets headless, CLI, API, and custom-renderer setups use schema mapping, coercion, and widget contracts without pulling in Twig or PSR-7/15, while optional `@form` Twig partials and vanilla `form.js` auto-wire whenever `phramecms/theme` is installed.

Extracting **`phramecms/form`** as a Wave-2 package solves all four gaps cleanly while keeping headless deployments 100% route-free.

### 1.2 Goals

- **Twig-free, HTTP-free interactive form engine**: Extract `SchemaFormMapper`, `FormViewBuilder`, `FormFieldDescriptor`, `FieldCoercionResult`, `FieldWidgetContext`, `FieldWidgetResolver`, `EntityReferenceOptions`, `EntityReferenceOptionResolver`, and all three widget contracts (`FieldFormWidgetInterface`, `ContextAwareFieldFormWidgetInterface`, `RepeaterItemFieldFormWidgetInterface`) out of `phramecms/admin` into `PhrameCms\Form\*`, requiring only `phramecms/core` and `phramecms/entity`.
- **Scoped widgets (`admin` vs. `site`)**: Add `FieldWidgetContext::$scope` (`'admin'`, `'site'`, or `null`) so generic widgets (such as `MoneyFieldWidget`) work everywhere while Admin-only widgets (such as Admin's Markdown toolbar, JSON formatter, or a future Media picker) never leak into public frontend forms.
- **Standalone public web forms**: Add lightweight, immutable `FormDefinition`, `FormView`, `FormSubmission`, and `FormProcessor` types so public themes and custom modules can build non-entity forms (contact, registration, profile, search) or entity-backed forms with configurable `fieldNamePrefix`, unique `idPrefix`, JSON Schema + custom validation, automatic `password` wipe-on-error, and optional `_csrf` hidden-input rendering.
- **Optional `phramecms/theme` rendering bridge**: Ship lean, accessible, progressive-enhancement `@form` Twig partials (`@form/form.html.twig`, `@form/fields.html.twig`) and vanilla `assets/form.js` (`[data-repeater]`, optional color toggle, auto-slug) that integrate cleanly when `phramecms/theme` is present — with **zero `/theme/assets/*` routes exposed on headless installs**.
- **Clean-cut `phramecms/admin` migration (`v0.3.0`)**: Remove all moved form classes and contracts from `phramecms/admin`, move Admin's diff/revision helpers (`buildDiffPreview()`, `buildRevisionFieldDiff()`, `formatDisplayValue()`) out of `FormViewBuilder` into `PhrameCms\Admin\Http\DiffViewBuilder`, extract Admin's Markdown and JSON editor toolbars into Admin-scoped widgets, and drop duplicated repeater/color/slug JS from `admin/assets/admin.js`.

### 1.3 Non-Goals

- **Read-only Field Formatters**: `phramecms/form` covers **interactive web form inputs only** (rendering editable controls and coercing/validating submissions). Rendering saved entity field values on public pages remains the responsibility of each theme's templates.
- **HTTP routing, CSRF validation, or session handling**: CSRF enforcement remains strictly in `phramecms/routing` (`CsrfMiddleware` for unauthenticated public `POST` forms) and `phramecms/user` (`SessionAuthMiddleware` for authenticated `SessionRoute` forms). `phramecms/form` only renders a caller-supplied CSRF token string into a hidden input.
- **File uploads / multipart media pipelines**: Managed file/media uploads and pickers belong in [RFC 001 (`phramecms/media`)](001-media-assets.md), which will plug into `phramecms/form` via `ContextAwareFieldFormWidgetInterface` + `RepeaterItemFieldFormWidgetInterface`.
- **Multi-step wizard persistence, drag-and-drop form builders, or email delivery**: Out of scope; controllers decide what to do with validated `$submission->data` (for example, invoking `OperationBus`, sending mail, or writing a custom record).
- **Backwards-compatibility shims in `phramecms/admin`**: PhrameCMS is in early `0.x` alpha; RFC 004 targets a clean-cut `v0.3.0` release alongside RFC 003.

---

## 2. Module Architecture, Dependency Graph & Service Tags

### 2.1 Dependency Wave Position

`phramecms/form` lives in **Wave 2** alongside `user`, `entity`, and `proposal`, depending only on `phramecms/core` and `phramecms/entity` (with an optional bridge to Wave-1 `phramecms/theme`):

```mermaid
flowchart LR
    subgraph W0["Wave 0 — Micro-Kernel"]
        core["phramecms/core\n(SchemaValidatorInterface, JsonSchemaValidator, OperationBus)"]
    end

    subgraph W1["Wave 1 — Foundation"]
        routing["phramecms/routing\n(CsrfMiddleware, SessionRoute)"]
        theme["phramecms/theme\n(Twig ACL, SiteTemplateNamespaceProvider, SiteAssetProvider)"]
    end

    subgraph W2["Wave 2 — Domain"]
        entity["phramecms/entity\n(FieldStorageDefinition, FieldInstanceDefinition)"]
        form["phramecms/form\n(SchemaFormMapper, FormViewBuilder, FormProcessor, phrame.field_widget)"]
    end

    subgraph W3["Wave 3 — Delivery & Themes"]
        admin["phramecms/admin\n(Admin-scoped mapper/widgets, DiffViewBuilder)"]
        publicTheme["Public Site Themes & Modules\n(Contact, Profile, Submission Forms)"]
        headless["Headless / API / CLI Apps\n(zero Twig, zero HTTP, zero /theme/assets routes)"]
    end

    core --> routing
    core --> theme
    routing --> theme
    core --> entity
    core --> form
    entity --> form
    theme -. optional bridge .-> form
    theme --> admin
    form --> admin
    entity --> admin
    theme --> publicTheme
    form --> publicTheme
    routing --> publicTheme
    form -. optional .-> headless
```

**`composer.json` dependencies of `phramecms/form`:**
- `require`:
  - `php`: `^8.5`
  - `phramecms/core`: `^0.3`
  - `phramecms/entity`: `^0.3`
- `suggest`:
  - `phramecms/theme`: Enables automatic `@form` Twig template namespace registration, `form_enum_label` filter registration, and opt-in `/theme/assets/ext/form/form.js` serving.
- `require-dev`:
  - `phramecms/theme`: `^0.3` (for PHPStan max analysis and optional bridge unit tests)
- **Zero required dependencies** on `twig/twig`, `psr/http-message`, `psr/http-server-handler`, `phramecms/routing`, `phramecms/theme`, `phramecms/config`, `phramecms/user`, or `phramecms/admin`.

### 2.2 `FormModule` Lifecycle & Container Wiring

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Entity\EntityModule;

final readonly class FormModule implements ModuleInterface
{
    public const string NAME = 'phrame.form';
    public const string TEMPLATE_NAMESPACE = 'form';
    public const string ASSET_NAMESPACE = 'form';
    public const string SITE_SCOPE = 'site';
    public const string ADMIN_SCOPE = 'admin';
    public const string DEFAULT_SITE_ASSETS_PREFIX = '/theme/assets';

    /**
     * @param list<string> $siteAssetPathPrefixes Path prefixes where form.js is enqueued when $exposeSiteAssets is true.
     */
    public function __construct(
        private bool $exposeSiteAssets = false,
        private array $siteAssetPathPrefixes = ['/'],
        private string $siteAssetsUrlPrefix = self::DEFAULT_SITE_ASSETS_PREFIX,
        private int $maxInlineReferenceOptions = EntityReferenceOptionResolver::DEFAULT_MAX_INLINE_OPTIONS,
    ) {}

    public function name(): string { return self::NAME; }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [EntityModule::NAME];
    }

    /** Absolute path to bundled @form Twig partials (`templates/`). */
    public static function templatesDir(): string
    {
        return dirname(__DIR__) . '/templates';
    }

    /** Absolute path to bundled progressive-enhancement assets (`assets/`). */
    public static function assetsDir(): string
    {
        return dirname(__DIR__) . '/assets';
    }
}
```

**Container wiring & scope isolation:**
- `FormModule` always registers (Twig-free, HTTP-free):
  - `SchemaFormMapper::class` collecting all `FieldFormWidgetInterface::SERVICE_TAG` (`phrame.field_widget`) services in priority order, configured with `defaultScope: FormModule::SITE_SCOPE` (`'site'`).
  - `FormViewBuilder::class` collecting all `phrame.field_widget` services in priority order, configured with `defaultScope: FormModule::SITE_SCOPE` (`'site'`).
  - `EntityReferenceOptionResolver::class` wired with `OperationBus::class` and `$this->maxInlineReferenceOptions`.
  - `FormProcessor::class` wired with `SchemaFormMapper::class`, `FormViewBuilder::class`, and optional `SchemaValidatorInterface::class` (defaulting to `new JsonSchemaValidator()`).
- Optional `phramecms/theme` bridge (auto-wired only when the corresponding `PhrameCms\Theme\Contract\*` interfaces exist):
  - When `interface_exists(SiteTemplateNamespaceProviderInterface::class)`: registers `FormSiteTemplateNamespaceProvider` mapping `['form' => FormModule::templatesDir()]` tagged `SiteTemplateNamespaceProviderInterface::SERVICE_TAG` (`phrame.site_template_namespace`). Registers **zero HTTP routes**.
  - When `interface_exists(TemplateFilterProviderInterface::class)`: registers `FormTemplateFilterProvider` providing the Twig-free `form_enum_label` filter (`scopes: []`, applying to both `site` and `admin` scopes) tagged `TemplateFilterProviderInterface::SERVICE_TAG`. Registers **zero HTTP routes**.
  - When `$this->exposeSiteAssets && interface_exists(SiteAssetProviderInterface::class)`: registers `FormSiteAssetProvider` (namespace `'form'`, serving `form.js` at `<siteAssetsUrlPrefix>/ext/form/form.js`, scoped to `$this->siteAssetPathPrefixes` with configurable `$assetsUrlPrefix = $this->siteAssetsUrlPrefix` to align with RFC 003's `ThemeModule::$siteAssetsUrlPrefix`) tagged `SiteAssetProviderInterface::SERVICE_TAG`.
    - **Headless safety guarantee**: Because `$exposeSiteAssets` defaults to `false`, bundling `phramecms/form` in `phramecms/cms` NEVER causes RFC 003's `ThemeRouteProvider` to register `/theme/assets/*` routes on headless sites, and never injects `form.js` onto read-only public pages that do not use repeaters, color toggles, or auto-slug. Public themes or custom form modules that want `form.js` either enable `new FormModule(exposeSiteAssets: true, siteAssetPathPrefixes: ['/contact', '/profile'])` or tag `new FormSiteAssetProvider(pathPrefixes: ['/contact'], assetsUrlPrefix: '/theme/assets')` directly in their own module.
- `AdminModule` (which depends on both `ThemeModule` and `FormModule`) wires its own isolated **`admin`-scoped** services:
  - `AdminModule::FORM_MAPPER_SERVICE` (`'phrame.admin.form_mapper'`): `SchemaFormMapper` with `defaultScope: FormModule::ADMIN_SCOPE` (`'admin'`).
  - `AdminModule::FORM_VIEW_BUILDER_SERVICE` (`'phrame.admin.form_view_builder'`): `FormViewBuilder` with `defaultScope: FormModule::ADMIN_SCOPE` (`'admin'`).
  - `FormAdminTemplateNamespaceProvider` exposing `['form' => FormModule::templatesDir()]` under `AdminTemplateNamespaceProviderInterface::SERVICE_TAG` (`phrame.admin_template_namespace`).
  - `FormAdminAssetProvider` exposing `FormModule::assetsDir() . '/form.js'` under `AdminAssetProviderInterface::SERVICE_TAG` (`phrame.admin_asset_provider`, path prefix `['/admin/content']`).
  - `AdminMarkdownFieldWidget` and `AdminJsonFieldWidget` tagged `FieldFormWidgetInterface::SERVICE_TAG` (`phrame.field_widget`), gated strictly to `$context->scope === FormModule::ADMIN_SCOPE`.

### 2.3 Official Service Tag Introduced by `phramecms/form`

| Tag String | Constant FQCN | Interface FQCN | Priority Behavior |
| :--- | :--- | :--- | :--- |
| `phrame.field_widget` | `PhrameCms\Form\Contract\FieldFormWidgetInterface::SERVICE_TAG` | `PhrameCms\Form\Contract\FieldFormWidgetInterface` | Collected in container priority order. `FieldWidgetResolver` evaluates `ContextAwareFieldFormWidgetInterface::supportsContext()` first (including `$context->scope`), then type-only `FieldFormWidgetInterface::supports()`. |

*(Clean cut in `v0.3.0`: replaces `phrame.admin_field_widget` in `phramecms/admin` with zero deprecated aliases.)*

---

## 3. Core PHP 8.5 Contracts & Form Engine

### 3.1 Exception Hierarchy (`PhrameCms\Form\Exception\`)

- `FormException extends CoreException` — thrown on invalid `FormFieldDescriptor`, `FieldWidgetContext`, `EntityReferenceOptions`, `EntityReferenceOptionResolver` bounds, `FormDefinition` invariants, or invalid widget registrations.
- Form validation failures continue to use `PhrameCms\Core\Exception\ValidationException`, `ValidationError`, and `ValidationResult` so error structures stay 100% consistent across Operations, JSON:API, MCP, Admin, and public forms.

### 3.2 Scoped Widget Contracts (`PhrameCms\Form\Contract\`)

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Form\Contract;

use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FieldWidgetContext;
use PhrameCms\Form\FormFieldDescriptor;

interface FieldFormWidgetInterface
{
    public const string SERVICE_TAG = 'phrame.field_widget';

    public function supports(string $fieldType): bool;

    /**
     * Resolves the HTML input type for this widget.
     * Both $storage and $instance are null for standalone (non-entity) forms.
     */
    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string;

    /**
     * Optional template partial (e.g., "@my_module/widgets/money.html.twig").
     * Return null to render using the built-in @form/fields.html.twig control.
     */
    public function template(): ?string;

    /**
     * Coerce a submitted HTML input value into a typed field value.
     * Return {@see FieldCoercionResult::delegate()} to fall back to built-in field coercion
     * (useful for presentation-only widgets such as rich text or JSON editors).
     */
    public function coerce(
        mixed $rawValue,
        FormFieldDescriptor $descriptor,
        string $path,
    ): FieldCoercionResult;

    /**
     * Format a stored/default field value for HTML form display.
     * Return null to fall back to FormViewBuilder's built-in formatting.
     */
    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string;
}

interface ContextAwareFieldFormWidgetInterface extends FieldFormWidgetInterface
{
    public function supportsContext(FieldWidgetContext $context): bool;
}

interface RepeaterItemFieldFormWidgetInterface extends FieldFormWidgetInterface
{
    /**
     * Optional single-item template partial (e.g. "@my_module/widgets/media_item.html.twig")
     * rendered inside the built-in [data-repeater] wrapper for multi-value fields.
     *
     * Receives: `field`, `item_value`, `input_name`, `input_id`, `aria_label`, `is_template`, `index`.
     */
    public function itemTemplate(): ?string;
}
```

**`FieldWidgetContext` scope & format upgrade:**
- Retains all immutable field metadata (`fieldName`, `fieldType`, `multiple`, `cardinality`, `schemaType`, `targetEntityType`, `targetBundles`, `enumOptions`, `pattern`, `required`) and adds:
  - `public ?string $textFormat = null` — populated from `FormFieldDescriptor::$textFormat` (e.g., `'plain'`, `'markdown'`, `'html'`) so context-aware widgets such as `AdminMarkdownFieldWidget` can match specific text formats cleanly in `supportsContext()`.
  - `public ?string $scope = null` — validated against `/\A[a-z][a-z0-9_]*\z/` when non-null (typically `'admin'` or `'site'`).
  - `FieldWidgetContext::fromDescriptor(FormFieldDescriptor $descriptor, ?string $scope = null): self`.
- **`FieldCoercionResult::delegate()` for presentation-only widgets:**
  - Adds a `FieldCoercionResult::delegate()` factory (`isDelegated(): bool`) alongside `value()`, `empty()`, and `errors()`. `FieldCoercionResult::isEmpty()` MUST return `false` for `delegate()` (so callers never confuse delegation with an empty submission), while `isValid()` returns `true`. When a widget returns `FieldCoercionResult::delegate()` from `coerce()`, `SchemaFormMapper` seamlessly falls through to its built-in coercion for the field. Likewise, when a widget returns `null` from `formatForForm()` (valid alongside `: string` implementations via PHP 8.5 return-type covariance), `FormViewBuilder` falls back to its built-in formatting — including populating `checked` for `boolean` fields and `color_enabled` / hex normalization for `color` fields rather than skipping those branches solely because `$widget !== null`. This eliminates duplicate JSON/text/scalar logic in presentation-only widgets (such as Admin's Markdown and JSON toolbars or third-party rating/tag-chip widgets).
- **Two-tier deterministic resolution (`FieldWidgetResolver::resolve()`):**
  1. First matching `ContextAwareFieldFormWidgetInterface` where `$widget->supportsContext($context)` returns `true` (preserving container priority order).
  2. Otherwise, first matching non-context-aware `FieldFormWidgetInterface` where `$widget->supports($context->fieldType)` returns `true`.
  3. Otherwise, `null` (built-in control).
- Because `SchemaFormMapper` (mapping + coercion) and `FormViewBuilder` (rendering) both pass the exact same `$scope` into `FieldWidgetContext`, all three phases deterministically resolve the identical widget.
- **Standalone widget behavior**: Making `$storage` and `$instance` nullable on `FieldFormWidgetInterface::inputType()` allows widgets to customize `inputType()` for standalone JSON-Schema forms as well as entity-backed forms.

### 3.3 `FormFieldDescriptor`, `SchemaFormMapper`, `FormViewBuilder` & `EntityReferenceOptionResolver`

#### `FormFieldDescriptor` upgrades
Moved from `PhrameCms\Admin\Form\FormFieldDescriptor` to `PhrameCms\Form\FormFieldDescriptor` with three public-form additions:
- `INPUT_TYPES` adds `'password'` and `'hidden'` alongside the existing 14 HTML input types (`text`, `textarea`, `number`, `checkbox`, `datetime-local`, `json`, `color`, `date`, `time`, `email`, `url`, `tel`, `range`, `search`).
- Optional `public ?string $placeholder = null` (rejecting ASCII control characters `/[\x00-\x1F\x7F]/`).
- Optional `public ?string $autocomplete = null` (non-empty trimmed token string, rejecting ASCII control characters).

#### `SchemaFormMapper` upgrades
Moved from `PhrameCms\Admin\Form\SchemaFormMapper` to `PhrameCms\Form\SchemaFormMapper`:
- Constructor: `public function __construct(iterable $widgets = [], private ?string $defaultScope = null)` (validates `$defaultScope` when non-null).
- Methods accept optional `?string $scope = null` (falling back to `$this->defaultScope`):
  - `mapFields(array $bundleSchema, iterable $instances = [], iterable $storages = [], ?string $scope = null): array`
  - `coerceSubmission(array $descriptors, array $submitted, bool $includeNullForEmptyOptional = false, bool $rejectEmptyRequired = false, ?string $scope = null): array`
  - `coerceFullUpdateSubmission(array $descriptors, array $submitted, ?string $scope = null): array`
- Adding `bool $rejectEmptyRequired = false` to `coerceSubmission()` preserves existing entity-create behavior (`false`, where `EntityFieldValidator` enforces schema rules downstream) while enabling `FormProcessor` to enforce `required: true` on descriptor-only standalone forms (`true`).
- Infers `placeholder` / `autocomplete` hints when explicitly declared via JSON Schema metadata (`x-phrame-placeholder`, `x-phrame-autocomplete`) or preserves them when constructed via `FormFieldDescriptor`.

#### `FormViewBuilder` cleanup & public-form upgrades
Moved from `PhrameCms\Admin\Form\FormViewBuilder` to `PhrameCms\Form\FormViewBuilder`:
- **Removed from `FormViewBuilder` (stays in `phramecms/admin`)**: `buildDiffPreview()`, `buildRevisionFieldDiff()`, and `formatDisplayValue()` are Admin diff/revision presentation helpers, not interactive form builders; they move to `PhrameCms\Admin\Http\DiffViewBuilder`.
- Constructor: `public function __construct(iterable $widgets = [], private ?string $defaultScope = null)`.
- `buildFieldViews()` adds configurable `$fieldNamePrefix`, `$idPrefix`, and `$scope`:

```php
/**
 * @param list<FormFieldDescriptor> $descriptors
 * @param array<string, mixed> $values
 * @param array<string, list<string>> $fieldErrors
 * @param array<string, EntityReferenceOptions> $referenceOptions
 *
 * @return list<array<string, mixed>>
 */
public function buildFieldViews(
    array $descriptors,
    array $values = [],
    array $fieldErrors = [],
    bool $isRawSubmission = false,
    array $referenceOptions = [],
    ?string $labelTemplate = null,
    bool $autoSlug = false,
    string $fieldNamePrefix = 'fields',
    string $idPrefix = 'field_',
    ?string $scope = null,
): array;
```

- **Computed per-field naming & ID keys** added to each returned field view array:
  - `input_name`: `$fieldNamePrefix !== '' ? sprintf('%s[%s]', $fieldNamePrefix, $descriptor->name) : $descriptor->name`
  - `item_input_name`: `$inputName . '[]'`
  - `input_id`: `$idPrefix . $descriptor->name` (and `slug_source_id` uses `$idPrefix . $slugSourceField` instead of hardcoded `'field_'`)
  - `placeholder`: `$descriptor->placeholder`
  - `autocomplete`: `$descriptor->autocomplete`
- **Password safety invariant**: Whenever `$descriptor->inputType === 'password'`, `FormViewBuilder` ALWAYS emits `'value' => ''` (and `'values' => ['']` if multiple), regardless of `$values` or `$isRawSubmission`, so passwords are never echoed back into HTML responses.
- Retains `mapValidationException(ValidationException $exception, array $descriptors)` and `mapEntityException(EntityException $exception, array $descriptors)` with RFC 6901 JSON Pointer support for both `/fields/<name>` and `/<name>`.

#### `EntityReferenceOptions` & `EntityReferenceOptionResolver`
Moved cleanly from `PhrameCms\Admin\Form\*` to `PhrameCms\Form\*` with identical RBAC-respecting `OperationBus` behavior (`select` ≤ cap, `datalist` > cap, `text` fallback on `AuthorizationException` or unknown target). Public themes building authenticated entity-reference forms reuse the exact same bounded resolver.

### 3.4 Standalone Public Form API (`FormDefinition`, `FormView`, `FormSubmission`, `FormProcessor`)

To make building non-entity public forms (contact, registration, member profile, filter/search) concise and safe without coupling `phramecms/form` to PSR-7:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Form;

use PhrameCms\Core\Contract\SchemaValidatorInterface;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationResult;

final readonly class FormDefinition
{
    public const string DEFAULT_CSRF_FIELD = '_csrf';

    /**
     * @param 'POST'|'GET' $method
     * @param list<FormFieldDescriptor> $descriptors
     * @param array<string, mixed>|null $jsonSchema
     *
     * @throws Exception\FormException
     */
    public function __construct(
        public string $id,
        public array $descriptors,
        public string $action = '',
        public string $method = 'POST',
        public string $fieldNamePrefix = '',
        public ?string $idPrefix = null,
        public string $submitLabel = 'Submit',
        public ?array $jsonSchema = null,
        public string $csrfFieldName = self::DEFAULT_CSRF_FIELD,
        public ?string $scope = FormModule::SITE_SCOPE,
    ) {}

    public function resolvedIdPrefix(): string
    {
        return $this->idPrefix ?? ($this->id . '_');
    }

    /**
     * @param array<string, mixed> $jsonSchema
     * @param 'POST'|'GET' $method
     */
    public static function fromSchema(
        string $id,
        array $jsonSchema,
        SchemaFormMapper $mapper,
        string $action = '',
        string $method = 'POST',
        string $fieldNamePrefix = '',
        ?string $idPrefix = null,
        string $submitLabel = 'Submit',
        string $csrfFieldName = self::DEFAULT_CSRF_FIELD,
        ?string $scope = FormModule::SITE_SCOPE,
    ): self {
        return new self(
            id: $id,
            descriptors: $mapper->mapFields($jsonSchema, scope: $scope),
            action: $action,
            method: $method,
            fieldNamePrefix: $fieldNamePrefix,
            idPrefix: $idPrefix,
            submitLabel: $submitLabel,
            jsonSchema: $jsonSchema,
            csrfFieldName: $csrfFieldName,
            scope: $scope,
        );
    }
}

final readonly class FormView
{
    /**
     * @param 'POST'|'GET' $method
     * @param list<array<string, mixed>> $fields
     * @param array<string, list<string>> $fieldErrors
     * @param list<string> $formErrors
     */
    public function __construct(
        public string $id,
        public string $action,
        public string $method,
        public string $submitLabel,
        public string $fieldNamePrefix,
        public string $idPrefix,
        public ?string $csrfToken,
        public string $csrfFieldName,
        public array $fields,
        public array $fieldErrors = [],
        public array $formErrors = [],
        public bool $submitted = false,
        public bool $valid = true,
    ) {}

    public function hasErrors(): bool
    {
        return $this->formErrors !== [] || $this->fieldErrors !== [];
    }
}

final readonly class FormSubmission
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, list<string>> $fieldErrors
     * @param list<string> $formErrors
     */
    public function __construct(
        public bool $valid,
        public array $data,
        public array $fieldErrors,
        public array $formErrors,
        public FormView $view,
    ) {}
}

final readonly class FormProcessor
{
    public function __construct(
        private SchemaFormMapper $mapper,
        private FormViewBuilder $viewBuilder,
        private SchemaValidatorInterface $schemaValidator = new JsonSchemaValidator(),
    ) {}

    /**
     * @param array<string, mixed> $initialValues
     * @param array<string, EntityReferenceOptions> $referenceOptions
     */
    public function createView(
        FormDefinition $definition,
        array $initialValues = [],
        ?string $csrfToken = null,
        array $referenceOptions = [],
        ?string $labelTemplate = null,
        bool $autoSlug = false,
    ): FormView;

    /**
     * @param array<array-key, mixed> $rawBody Raw parsed form body (e.g. from RequestHelper::extractFormData()).
     * @param (callable(array<string, mixed>): ValidationResult)|null $customValidator
     * @param array<string, EntityReferenceOptions> $referenceOptions
     */
    public function process(
        FormDefinition $definition,
        array $rawBody,
        ?string $csrfToken = null,
        bool $fullUpdate = false,
        ?callable $customValidator = null,
        array $referenceOptions = [],
        ?string $labelTemplate = null,
        bool $autoSlug = false,
    ): FormSubmission;
}
```

**`FormDefinition` constructor invariants (all throw `FormException`):**
- `$id`: must match `/\A[a-z][a-z0-9_]*\z/`.
- `$action`: must be `''` or a same-origin relative path matching `/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/` (rejects `http://`, `https://`, protocol-relative `//`, backslash-relative `/\`, `javascript:`, `data:`, and control characters, matching `SafeUrlValidator::RELATIVE_PATH_REGEX` with zero dependency on `phramecms/routing`).
- `$method`: must be strictly `'POST'` or `'GET'`.
- `$fieldNamePrefix`: must be `''` or match `/\A[a-z][a-z0-9_]*\z/`.
- `$idPrefix`: when non-null, must match `/\A[a-zA-Z][a-zA-Z0-9_-]*\z/`.
- `$csrfFieldName`: must match `/\A[a-zA-Z_][a-zA-Z0-9_-]*\z/`.
- `$scope`: when non-null, must match `/\A[a-z][a-z0-9_]*\z/`.
- `$descriptors`: duplicate `$descriptor->name` entries are rejected eagerly; additionally, when `$method === 'POST'` and `$fieldNamePrefix === ''`, any `$descriptor->name === $csrfFieldName` is rejected eagerly to prevent silent duplicate `<input name="_csrf">` collisions.

**`FormProcessor::process()` execution pipeline:**
1. Extract and normalize string-keyed field inputs (`array<string, mixed>`): if `$definition->fieldNamePrefix !== ''`, take `$rawBody[$definition->fieldNamePrefix]` when it is an array (filtering to string keys; otherwise `[]`); if `''`, filter `$rawBody` to string keys directly. This accepts `array<array-key, mixed>` directly from PSR-7 `getParsedBody()` or `RequestHelper::extractFormData()` cleanly under PHPStan `max`.
2. Coerce via `SchemaFormMapper::coerceFullUpdateSubmission()` (when `$fullUpdate === true`) or `SchemaFormMapper::coerceSubmission(..., rejectEmptyRequired: true)` (when `$fullUpdate === false`), using `$definition->scope`.
3. If coercion succeeds and `$definition->jsonSchema !== null`, validate `$coerced` with `$this->schemaValidator->validate($coerced, $definition->jsonSchema)`.
4. If still valid and `$customValidator !== null`, invoke `$customValidator($coerced)` returning a `ValidationResult`.
5. If any step produced validation errors, map them via `FormViewBuilder::mapValidationException()`, rebuild `FormView` with `$isRawSubmission = true` (preserving user input while `FormViewBuilder` unconditionally clears `'password'` values to `''`), and return `new FormSubmission(valid: false, data: [], ...)`.
6. Otherwise, build a valid `FormView` from `$coerced` and return `new FormSubmission(valid: true, data: $coerced, ...)`.

### 3.5 Optional `@form` Twig Partials & `assets/form.js`

When `phramecms/theme` is installed, `@form` provides clean, accessible, semantic base partials that work with **zero JavaScript** and progressively enhance when `form.js` is loaded:

- **`@form/fields.html.twig`** — renders a list of field views (`fields`) using each item's `input_name`, `item_input_name`, `input_id`, `placeholder`, `autocomplete`, and `widget_template` / `widget_item_template` hooks:
  - Supports `hidden` (rendered without wrapper chrome), `password` (never pre-populated), `checkbox` (with hidden `0` fallback), `textarea`, `select` (enum using `form_enum_label` + entity_reference select), `datalist` (entity_reference capped mode), `color` (required + optional toggle), `json` (plain monospace `<textarea>` — no Admin toolbar), standard HTML5 input types (`text`, `number`, `datetime-local`, `date`, `time`, `email`, `url`, `tel`, `range`, `search`), and multi-value `[data-repeater]` wrappers with `<template data-repeater-template>`.
  - Uses clean semantic classes (`phrame-form-field`, `phrame-form-label`, `phrame-form-input`, `phrame-form-select`, `phrame-form-textarea`, `phrame-form-checkbox`, `phrame-form-help`, `phrame-form-error`, `phrame-form-repeater`, `phrame-form-btn`) so public themes can style forms with minimal CSS or override `@form/fields.html.twig` cleanly in `templates/site/modules/form/fields.html.twig`!
- **`@form/form.html.twig`** — renders a complete `<form>` from a `FormView` (`form`):
  - Renders form-level errors (`role="alert"`), automatic `<input type="hidden" name="{{ form.csrfFieldName }}" value="{{ form.csrfToken }}">` when `form.method == 'POST' and form.csrfToken is not null`, `{% include '@form/fields.html.twig' with { fields: form.fields } only %}`, and a submit button (`form.submitLabel`).
- **`assets/form.js`** — small, zero-dependency vanilla ES5/ES6 progressive enhancement script handling **only** generic form interactions:
  - `[data-repeater]` add/remove rows respecting `data-repeater-max` and dispatching `phrame:repeater-row-added` / `phrame:repeater-row-removed`.
  - `[data-color-field]` native picker ↔ hex input sync and optional toggle/clear.
  - `[data-slug-target]` automatic slug derivation from `data-slug-source` until manually edited.
- **`FormTemplateFilterProvider`** — registers `form_enum_label` (calling a pure static `EnumLabelFormatter::humanize(string $value): string` helper inside `phramecms/form`, zero Twig coupling) across all scopes (`scopes: []`).

---

## 4. Security Threat Model & Invariants

| Threat | Attack Vector | Mitigation & Architectural Invariant | Owner |
| :--- | :--- | :--- | :--- |
| **CSRF on Public Forms** | Cross-site `POST` to a public contact/profile/submission form | `phramecms/routing::CsrfMiddleware` (public unauthenticated routes) and `phramecms/user::SessionAuthMiddleware` (authenticated `SessionRoute`) enforce CSRF verification at the HTTP layer; `FormView` + `@form/form.html.twig` render the `_csrf` hidden field when given the middleware token | `CsrfMiddleware`, `SessionAuthMiddleware`, `FormView` |
| **Password Echo / Credential Leak** | Validation error re-rendering a submitted `password` field back into HTML `value="..."` | `FormViewBuilder` unconditionally clears `'value' => ''` (and `'values' => ['']`) for any field with `inputType === 'password'` before template rendering | `FormViewBuilder` |
| **Form Action Injection / Open Post** | Untrusted or external `$action` (`javascript:...`, `//evil.example`, `/\evil.example`, `https://evil.example/steal`) passed to `FormDefinition` | `FormDefinition` validates `$action` strictly as `''` or a same-origin relative path matching `/\A\/(?![\/\\\\])[^\x00-\x1F\x7F]*\z/` (rejecting both `//` and `/\`, matching `SafeUrlValidator::RELATIVE_PATH_REGEX`) | `FormDefinition` |
| **Cross-Surface Widget Leakage** | Admin-only widget (e.g., Admin Markdown/JSON editor or `/admin/media` picker) rendering inside a public site form | `FieldWidgetContext::$scope` (`'admin'` vs. `'site'`) gates `ContextAwareFieldFormWidgetInterface::supportsContext()`; `FormModule` defaults `SchemaFormMapper` and `FormViewBuilder` to `'site'`, while `AdminModule` wires dedicated `'admin'`-scoped instances | `FieldWidgetContext`, `FieldWidgetResolver`, `FormModule`, `AdminModule` |
| **XSS via Form Values, Labels, or Errors** | Untrusted raw submission echoed back on validation error | `@form` templates render through `phramecms/theme`'s `TwigTemplateRenderer` (`autoescape: 'html'`, `strict_variables: true`); `FormFieldDescriptor` rejects control characters in `placeholder`/`autocomplete`; `FormDefinition` restricts `fieldNamePrefix`, `idPrefix`, and `csrfFieldName` to strict identifier patterns | `TwigTemplateRenderer`, `FormDefinition`, `FormFieldDescriptor` |
| **Mass Assignment / Type Confusion** | Extra POST keys or unexpected nested arrays injected into `$rawBody` | `SchemaFormMapper` iterates strictly over declared `$descriptors` (ignoring undeclared keys), enforces strict scalar/numeric/boolean/JSON/color/datetime coercion, and `FormProcessor` validates against optional `$jsonSchema` | `SchemaFormMapper`, `FormProcessor` |
| **Unauthorized Entity Reference Enumeration** | Low-privilege or public user querying restricted target bundles via `entity_reference` dropdowns | `EntityReferenceOptionResolver` queries strictly via `OperationBus` (`entity.list` / `entity.schema`) with the caller's `ExecutionContext`, falling back silently to plain text input on `AuthorizationException` | `EntityReferenceOptionResolver`, `OperationBus` |
| **Headless Attack Surface Creep** | Bundling `phramecms/form` in `phramecms/cms` accidentally exposing `/theme/assets/ext/form/form.js` on headless API/MCP sites | `FormModule::$exposeSiteAssets` defaults to `false`; template namespace and filter providers register zero HTTP routes | `FormModule`, `ThemeRouteProvider` |

---

## 5. `phramecms/admin` Clean-Cut Migration & Public Theme Usage

### 5.1 Clean-Cut Migration in `phramecms/admin` (Target `v0.3.0`)

`phramecms/admin` adds `"phramecms/form": "^0.3"` to `require` and `FormModule::NAME` (`'phrame.form'`) to `AdminModule::dependencies()`:

| Removed from `phramecms/admin` | Replaced by |
| :--- | :--- |
| `PhrameCms\Admin\Contract\FieldFormWidgetInterface` (`phrame.admin_field_widget`) | `PhrameCms\Form\Contract\FieldFormWidgetInterface` (`phrame.field_widget`) |
| `PhrameCms\Admin\Contract\ContextAwareFieldFormWidgetInterface` | `PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface` |
| `PhrameCms\Admin\Contract\RepeaterItemFieldFormWidgetInterface` | `PhrameCms\Form\Contract\RepeaterItemFieldFormWidgetInterface` |
| `PhrameCms\Admin\Form\FormFieldDescriptor` | `PhrameCms\Form\FormFieldDescriptor` |
| `PhrameCms\Admin\Form\FieldCoercionResult` | `PhrameCms\Form\FieldCoercionResult` |
| `PhrameCms\Admin\Form\FieldWidgetContext` | `PhrameCms\Form\FieldWidgetContext` |
| `PhrameCms\Admin\Form\FieldWidgetResolver` | `PhrameCms\Form\FieldWidgetResolver` |
| `PhrameCms\Admin\Form\SchemaFormMapper` | `PhrameCms\Form\SchemaFormMapper` |
| `PhrameCms\Admin\Form\FormViewBuilder` (form methods) | `PhrameCms\Form\FormViewBuilder` |
| `PhrameCms\Admin\Form\EntityReferenceOptions` | `PhrameCms\Form\EntityReferenceOptions` |
| `PhrameCms\Admin\Form\EntityReferenceOptionResolver` | `PhrameCms\Form\EntityReferenceOptionResolver` |

**Retained / refactored inside `phramecms/admin`:**
- **Diff & revision helpers**: `buildDiffPreview()`, `buildRevisionFieldDiff()`, and `formatDisplayValue()` move from `FormViewBuilder` into `PhrameCms\Admin\Http\DiffViewBuilder` (alongside `buildConfigDiff()` and `buildObjectDiff()`).
- **Admin-scoped rich editor widgets**:
  - `PhrameCms\Admin\Widget\AdminMarkdownFieldWidget` (`ContextAwareFieldFormWidgetInterface` + `RepeaterItemFieldFormWidgetInterface`, matching `$context->scope === FormModule::ADMIN_SCOPE && $context->fieldType === 'text' && $context->textFormat === 'markdown'`).
  - `PhrameCms\Admin\Widget\AdminJsonFieldWidget` (`ContextAwareFieldFormWidgetInterface` + `RepeaterItemFieldFormWidgetInterface`, matching strictly `$context->scope === FormModule::ADMIN_SCOPE && $context->fieldType === 'json'`). Restricting Tier-1 matching to `fieldType === 'json'` ensures built-in `json` fields and standalone JSON Schema `object`/`array` properties (inferred as `'json'` by `SchemaFormMapper`) receive Admin's JSON toolbar without shadowing custom `object`/`array`-backed `FieldFormWidgetInterface` implementations such as `MoneyFieldWidget` (`fieldType: 'money'`). Any unknown custom `object`/`array` field with no custom widget can still fall back cleanly to the JSON editor in Admin's template when `field.input_type == 'json' and not field.has_custom_widget`.
  - Both return `FieldCoercionResult::delegate()` from `coerce()` and `null` from `formatForForm()` so they inherit `SchemaFormMapper` and `FormViewBuilder`'s built-in `text`/`json` coercion and formatting with zero duplication, while rendering Admin's Markdown toolbar/preview and JSON status/formatter partials and keeping their rich toolbar JS in `admin/assets/admin.js`. Generic repeater/color/slug JS is served from `FormModule::assetsDir() . '/form.js'` via `FormAdminAssetProvider`.
- **`AdminPresenter::humanizeEnumValue()`**: Delegates to `PhrameCms\Form\EnumLabelFormatter::humanize()` so Admin and `@form` share one canonical humanization implementation.
- **`admin/templates/partials/form_fields.html.twig`**: Either delegates directly to `@form/fields.html.twig` (with Admin CSS styling `phrame-form-*` classes) or remains an Admin-styled template consuming the exact same `FormViewBuilder` view-model contract.
- **`skeleton` custom-module fixture (`MoneyFieldWidget`)**: Migrates cleanly to `PhrameCms\Form\Contract\FieldFormWidgetInterface` (`phrame.field_widget`) with nullable `$storage`/`$instance` on `inputType()` and uses `field.input_id` / `field.input_name`.

### 5.2 Example: Public Contact Form Using `phramecms/form` + `phramecms/theme` + `CsrfMiddleware`

With `phramecms/form` and `phramecms/theme`, a public site controller builds a CSRF-protected, JSON-Schema-validated contact form with **zero dependency on `phramecms/admin`**:

```php
<?php

declare(strict_types=1);

namespace MySite\Http;

use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ContactController
{
    public function __construct(
        private FormProcessor $forms,
        private HtmlResponderInterface $responder,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->forms->createView(
            definition: self::definition(),
            csrfToken: $this->csrfToken($request),
        );

        return $this->responder->html('contact.html.twig', ['form' => $view], currentPath: '/contact');
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $submission = $this->forms->process(
            definition: self::definition(),
            rawBody: RequestHelper::extractFormData($request),
            csrfToken: $this->csrfToken($request),
        );

        if (!$submission->valid) {
            return $this->responder->html(
                'contact.html.twig',
                ['form' => $submission->view],
                status: 422,
                currentPath: '/contact',
            );
        }

        // $submission->data is strictly coerced & validated: ['name' => string, 'email' => string, 'message' => string]
        return $this->responder->redirect('/contact?sent=1', status: 303);
    }

    private static function definition(): FormDefinition
    {
        return new FormDefinition(
            id: 'contact',
            action: '/contact',
            submitLabel: 'Send message',
            descriptors: [
                new FormFieldDescriptor(
                    name: 'name',
                    label: 'Your name',
                    fieldType: 'string',
                    inputType: 'text',
                    required: true,
                    maxLength: 120,
                    placeholder: 'Ada Lovelace',
                    autocomplete: 'name',
                ),
                new FormFieldDescriptor(
                    name: 'email',
                    label: 'Email address',
                    fieldType: 'email',
                    inputType: 'email',
                    required: true,
                    placeholder: 'ada@example.com',
                    autocomplete: 'email',
                ),
                new FormFieldDescriptor(
                    name: 'message',
                    label: 'Message',
                    fieldType: 'text',
                    inputType: 'textarea',
                    required: true,
                    minLength: 10,
                    maxLength: 2000,
                ),
            ],
            jsonSchema: [
                'type' => 'object',
                'required' => ['name', 'email', 'message'],
                'properties' => [
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                    'email' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 254],
                    'message' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 2000],
                ],
                'additionalProperties' => false,
            ],
        );
    }

    private function csrfToken(ServerRequestInterface $request): ?string
    {
        $token = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);

        return is_string($token) ? $token : null;
    }
}
```

And `contact.html.twig` renders the complete accessible form in one line:

```twig
{% extends 'layout.html.twig' %}

{% block content %}
    <h1>Contact Us</h1>
    {% include '@form/form.html.twig' with { form: form } only %}
{% endblock %}
```

---

## 6. Implementation Wave Plan

RFC 004 executes right alongside [RFC 003 (`phramecms/theme`)](003-shared-theming-and-view-layer.md) to ship together in one coordinated **`v0.3.0`** release (avoiding two consecutive breaking releases on `phramecms/admin`):

### Prerequisites
- [x] Phase 1 shared utilities (`v0.2.0`)
- [x] Track 2A `CsrfMiddleware` (`routing` & `admin` `v0.2.1`)
- [ ] RFC 003 Wave 1: `PhrameCMS/theme` scaffold & core implementation (needed by `phramecms/form`'s optional theme bridge tests and `phramecms/admin` migration)

### Ordered Follow-Up Issues (Created Once RFC 004 Is `Accepted`)

1. **Wave 1 — `PhrameCMS/form` (new repository, `kind/contract`, `wave/2-domain`, blocked by RFC 003 `theme` Wave 1 for optional bridge dev-dependency)**:
   - Scaffold `phramecms/form` (`composer.json`, PHPStan max, PER-CS, PHPUnit, Infection, CI workflow, `AGENTS.md`).
   - Implement `FormModule`, `FormException`, scoped widget contracts (`FieldFormWidgetInterface` with `phrame.field_widget`, `ContextAwareFieldFormWidgetInterface`, `RepeaterItemFieldFormWidgetInterface`), `FieldWidgetContext` (with `$scope` and `$textFormat`), `FieldWidgetResolver`, `FormFieldDescriptor` (with `password`, `hidden`, `placeholder`, `autocomplete`), `FieldCoercionResult`, `SchemaFormMapper`, `FormViewBuilder` (with `$fieldNamePrefix`, `$idPrefix`, `$scope`, and password wipe-on-error), `EntityReferenceOptions`, `EntityReferenceOptionResolver`, `EnumLabelFormatter`, standalone `FormDefinition` / `FormView` / `FormSubmission` / `FormProcessor`, optional `phramecms/theme` bridge (`FormSiteTemplateNamespaceProvider`, `FormTemplateFilterProvider`, `FormSiteAssetProvider`), bundled `@form` Twig partials, `assets/form.js`, and `ContractBoundaryTest` proving zero `Twig\*` and zero `Psr\Http\*` imports in `src/`.
2. **Wave 2 — `PhrameCMS/admin` (`kind/feature`, `wave/3-interfaces`, combined with or directly following RFC 003's `admin` migration, blocked by #1)**:
   - Clean-cut migration onto `phramecms/form` (remove `admin/src/Form/*` and all 3 moved widget contracts; wire `AdminModule::FORM_MAPPER_SERVICE` and `AdminModule::FORM_VIEW_BUILDER_SERVICE` with `scope: 'admin'`).
   - Move `buildDiffPreview()`, `buildRevisionFieldDiff()`, and `formatDisplayValue()` into `PhrameCms\Admin\Http\DiffViewBuilder`.
   - Extract `AdminMarkdownFieldWidget` and `AdminJsonFieldWidget` as `'admin'`-scoped widgets (`phrame.field_widget`), register `FormAdminTemplateNamespaceProvider` and `FormAdminAssetProvider`, and remove duplicated repeater/color/slug JS from `admin/assets/admin.js`.
3. **Wave 3 — `PhrameCMS/cms` & `PhrameCMS/skeleton` (`kind/infra`, `wave/4-integration`, blocked by #1, #2)**:
   - Bundle `phramecms/form` in `cms/composer.json` and add cross-module E2E tests in `cms/tests/e2e` covering: (a) a public CSRF-protected standalone form rendered via `@form/form.html.twig` + `FormProcessor` + `CsrfMiddleware` with zero `AdminModule` loaded, (b) `'admin'`-scoped widgets not leaking into `'site'` forms, (c) `password` fields wiped on validation failure, (d) headless install exposing zero `/theme/assets/*` routes with `FormModule` loaded, and (e) Admin content forms using `phramecms/form` + `AdminMarkdownFieldWidget` / `AdminJsonFieldWidget`.
   - Wire `FormModule` into `skeleton`'s `AppBootstrap` and migrate `MoneyFieldWidget` fixture onto `PhrameCms\Form\Contract\FieldFormWidgetInterface`.
4. **Wave 4 — `PhrameCMS/docs` (`kind/docs`, `wave/4-integration`, blocked by #2, #3)**:
   - Update `docs/reference/service-tags.md` (`phrame.field_widget` replacing `phrame.admin_field_widget`), `docs/guides/architecture.md`, `docs/guides/custom-modules.md`, and add a cookbook recipe for building a CSRF-protected public web form with `phramecms/form` + `phramecms/theme` + `CsrfMiddleware`.
5. **Coordinated `v0.3.0` Release & RFC Closure**:
   - Cut coordinated `v0.3.0` releases across `theme`, `form`, `admin`, `cms`, and `skeleton` (plus any other bumped packages), verify `_sandbox`, and mark both RFC 003 and RFC 004 `Implemented`.
