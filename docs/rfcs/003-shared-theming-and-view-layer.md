# PhrameCMS — RFC 003: Shared Theming & View Layer (`phramecms/theme`)

> **Historical Record:** This RFC was implemented in `v0.3.0` and is retained as an architectural decision record. For current contracts, APIs, and usage, treat [`PhrameCMS/theme`](https://github.com/PhrameCMS/theme), [`PhrameCMS/admin`](https://github.com/PhrameCMS/admin), and [`PhrameCMS/docs`](https://github.com/PhrameCMS/docs) as the authoritative source of truth.

- **Status**: Implemented
- **Target Package(s)**: `phramecms/theme` (`PhrameCms\Theme\`), `phramecms/admin`, `phramecms/cms`, `phramecms/skeleton`
- **Tracking Issue**: [`PhrameCMS/cms#12`](https://github.com/PhrameCMS/cms/issues/12)
- **Implemented In**: [`PhrameCMS/theme`](https://github.com/PhrameCMS/theme) (`v0.3.0`), [`PhrameCMS/admin`](https://github.com/PhrameCMS/admin) (`v0.3.0`), [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) (`v0.3.0`), [`PhrameCMS/skeleton`](https://github.com/PhrameCMS/skeleton) (`v0.3.0`), and [`PhrameCMS/docs`](https://github.com/PhrameCMS/docs)
- **Shipped Prerequisites (`v0.2.0` / `v0.2.1`)**:
  - `phramecms/routing` (`v0.2.1`): `SafeUrlValidator`, `RequestHelper`, `SessionRoute`, `SecurityHeadersMiddleware`, `CsrfMiddleware`
  - `phramecms/user` (`v0.2.0`): `ActorLabelResolver`, `HttpRequestContext`
  - `phramecms/entity` (`v0.2.0`): `EntityUrlProviderInterface`, `EntityUrlResolver`, `WorkflowState::label()` / `transitionVerb()`

This RFC specifies the architecture, PHP 8.5 contracts, isolated rendering scopes, hardened static asset pipeline, public site theme selection (`site.settings` + `/admin/appearance`), security threat model, clean-cut `phramecms/admin` migration, and implementation wave plan for a **Shared Theming & View Layer** via a dedicated Wave-1 Composer package, **`phramecms/theme`**.

---

## 1. Goals & Non-Goals

### 1.1 Why Standalone `phramecms/theme` (Separation from `phramecms/core` and `phramecms/admin`)

PhrameCMS is designed to support **both** headless deployments (for example, external Symfony/Next.js frontends consuming JSON:API via `phramecms/php-sdk`) **and** direct server-rendered websites with pluggable Admin and public themes.

Today, however, every templating, theme-registry, and static-asset primitive is trapped inside `phramecms/admin`:

1. **`phramecms/core` must remain Twig-free and HTTP-free**: Adding `twig/twig` or PSR-7 asset serving into `phramecms/core` would violate its micro-kernel boundary (`core/AGENTS.md`) and bloat pure CLI/MCP/API installations.
2. **Public themes are forced to depend on `AdminModule`**: Real-world public site modules (such as the `_sandbox` `DogSite` theme) must currently declare `AdminModule::NAME` as a hard dependency solely to borrow `TemplateRendererInterface` and `AdminTemplateNamespaceProviderInterface`. That couples the public site to Admin's Twig environment, forces site template overrides under `templates/admin/modules/<ns>/`, and breaks if `/admin` is disabled on public-facing nodes.
3. **Composer-packaged public themes cannot serve self-contained assets**: Because `AssetController` and `AdminAssetRegistry` only serve under `/admin/assets/*`, public themes must manually copy CSS/JS/SVG files into `public/assets/` instead of shipping self-contained assets inside `vendor/` with traversal/symlink safety and project overrides.
4. **No unified theme model across Admin and public surfaces**: Contributors authoring an alternative Admin theme and contributors authoring a public frontend theme should learn **one** consistent theming model (`ThemeInterface`, layered overrides, template namespaces, allowlisted static assets, and `HtmlResponder`) while keeping Admin and Site surfaces strictly isolated.

Extracting **`phramecms/theme`** as a Wave-1 foundation module solves all four gaps cleanly while staying completely inert on headless deployments that register zero public site themes.

### 1.2 Goals

- **Encapsulate Twig strictly inside `phramecms/theme`**: Move `twig/twig` (`^3.30`) and the internal `TwigTemplateRenderer` Anti-Corruption Layer out of `phramecms/admin` into `PhrameCms\Theme\Bridge\TwigTemplateRenderer`, leaving **zero `Twig\*` types** anywhere in public contracts or in `phramecms/admin`.
- **Isolated `site` and `admin` renderer scopes**: Ensure public site template overrides (`templates/site/`) and Admin overrides (`templates/admin/`) never collide, and allow `TemplateFilterProviderInterface` implementations to scope filters cleanly (`all`, `site`, `admin`).
- **Unified `ThemeInterface` & `ThemeRegistry` with surface separation**: Provide `SiteThemeInterface` (`phrame.site_theme`) for public frontend themes and `AdminThemeInterface extends ThemeInterface` (`phrame.admin_theme`) in `phramecms/admin`.
- **Zero-copy Composer-packaged theme assets**: Provide `AssetProviderInterface`, `AssetRegistry`, `StaticAssetResponder`, and `ThemeRouteProvider` serving `/theme/assets/{file}` and `/theme/assets/ext/{namespace}/{file}` with strict `realpath()` confinement and project asset overrides (`assets/site/`).
- **Turnkey `HtmlResponder` for public themes**: Eliminate repeated PSR-7 HTML/redirect/404 response boilerplate in public theme controllers while automatically injecting active `theme` metadata (`stylesheets`, `scripts`, `variables`, `site_name`).
- **First-class public site theme switching (`site.settings`)**: Register a `site.settings` JSON Schema (when `phramecms/config` is installed) and automatically expose a **Public Site Theme** section on `/admin/appearance` whenever one or more `SiteThemeInterface` themes are installed — staying completely hidden on headless sites.
- **Clean-cut `phramecms/admin` migration (`v0.3.0`)**: Remove duplicated template, theme-registry, and asset-registry classes from `phramecms/admin` with zero deprecated shims.

### 1.3 Non-Goals

- **Interactive web form engine (`phramecms/form`)**: `SchemaFormMapper`, `FormViewBuilder`, `FieldFormWidgetInterface`, and `EntityReferenceOptionResolver` remain in `phramecms/admin` during RFC 003 and are deferred to **RFC 004 (`phramecms/form`)**.
- **Read-only Field Formatters**: Public themes render stored entity field values directly in Twig templates; RFC 003 does not introduce a Field Formatter subsystem.
- **Node.js / npm / Vite asset pipelines or external CDNs**: Theme assets remain self-contained, same-origin static files.
- **Visual page builders / drag-and-drop layout editors**: Out of scope.
- **Backwards-compatibility shims in `phramecms/admin`**: PhrameCMS is in early `0.x` alpha; RFC 003 targets a clean-cut `v0.3.0` release.

---

## 2. Module Architecture, Dependency Graph & Service Tags

### 2.1 Dependency Wave Position

`phramecms/theme` lives in **Wave 1** alongside `database`, `config`, and `routing`:

```mermaid
flowchart LR
    subgraph W0["Wave 0 — Micro-Kernel"]
        core["phramecms/core\n(zero HTTP, zero Twig)"]
    end

    subgraph W1["Wave 1 — Foundation"]
        routing["phramecms/routing\n(PSR-7/15, SafeUrlValidator, CsrfMiddleware)"]
        config["phramecms/config\n(optional for site.settings)"]
        theme["phramecms/theme\n(Twig ACL, ThemeInterface, AssetRegistry, HtmlResponder)"]
    end

    subgraph W2["Wave 2 — Domain"]
        user["phramecms/user"]
        entity["phramecms/entity\n(EntityUrlProviderInterface)"]
    end

    subgraph W3["Wave 3 — Delivery & Themes"]
        admin["phramecms/admin\n(zero direct Twig dep; uses phramecms/theme)"]
        publicTheme["Composer Public Themes\n(zero admin dependency!)"]
        headless["Headless Frontends\n(e.g. website/ — 0 site themes registered)"]
    end

    core --> routing
    core --> config
    core --> theme
    routing --> theme
    config -. optional .-> theme
    theme --> admin
    routing --> admin
    user --> admin
    entity --> admin
    config --> admin
    theme --> publicTheme
    routing --> publicTheme
    entity -. typical .-> publicTheme
```

**`composer.json` dependencies of `phramecms/theme`:**
- `require`:
  - `php`: `^8.5`
  - `phramecms/core`: `^0.3`
  - `phramecms/routing`: `^0.3`
  - `twig/twig`: `^3.30`
- `suggest`:
  - `phramecms/config`: Enables JSON-Schema-validated `site.settings` persistence and `/admin/appearance` public theme switching.
- **Zero dependencies** on `phramecms/database`, `phramecms/user`, `phramecms/entity`, `phramecms/proposal`, `phramecms/api`, `phramecms/mcp`, `phramecms/cli`, or `phramecms/admin`.

### 2.2 `ThemeModule` Lifecycle & Configuration

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Theme;

use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Routing\RoutingModule;

final readonly class ThemeModule implements ModuleInterface
{
    public const string NAME = 'phrame.theme';
    public const string SITE_THEME_REGISTRY_SERVICE = 'phrame.theme.site_theme_registry';
    public const string SITE_ASSET_REGISTRY_SERVICE = 'phrame.theme.site_asset_registry';
    public const string SITE_RENDERER_SERVICE = 'phrame.theme.site_template_renderer';
    public const string DEFAULT_SITE_NAME = 'PhrameCMS';
    public const string DEFAULT_SITE_ASSETS_PREFIX = '/theme/assets';

    /**
     * @param list<string> $siteTemplateOverridePaths
     */
    public function __construct(
        private array $siteTemplateOverridePaths = [],
        private ?string $siteAssetsOverrideDir = null,
        private ?string $cacheDir = null,
        private bool $debug = false,
        private ?string $defaultSiteTheme = null,
        private string $defaultSiteName = self::DEFAULT_SITE_NAME,
        private string $siteAssetsUrlPrefix = self::DEFAULT_SITE_ASSETS_PREFIX,
    ) {}

    public function name(): string { return self::NAME; }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [RoutingModule::NAME];
    }
}
```

**Container wiring & scope isolation:**
- `ThemeModule` registers its site-scoped registries and renderer strictly under **named service IDs** (never registering bare `ThemeRegistry::class` or `AssetRegistry::class` so `ThemeModule` and `AdminModule` can never collide in `ContainerBuilder`):
  - `self::SITE_THEME_REGISTRY_SERVICE` (`ThemeRegistry<SiteThemeInterface>`) collecting `phrame.site_theme` services (no forced default theme — `isEmpty()` is `true` on headless deployments).
  - `SiteSettingsSchemaProvider` tagged `ConfigSchemaProviderInterface::SERVICE_TAG` **only when `interface_exists(ConfigSchemaProviderInterface::class)`** (same optional-integration pattern as `UserModule` + `HttpKernel`).
  - `SiteSettingsResolver` reading `site.settings` from optional `ConfigStorageInterface` and resolving against `self::SITE_THEME_REGISTRY_SERVICE`.
  - `self::SITE_ASSET_REGISTRY_SERVICE` (`AssetRegistry`) collecting `phrame.site_asset_provider` services.
  - `TwigTemplateRenderer` under `self::SITE_RENDERER_SERVICE` configured for the **`site` scope** (`templates/site/` overrides, active `SiteThemeInterface::templatePaths()`, `phrame.site_template_namespace` providers, and `phrame.template_filter_provider` filters matching `'site'`).
  - Aliases `TemplateRendererInterface::class` and `ThemeAwareTemplateRendererInterface::class` to `self::SITE_RENDERER_SERVICE` so public theme controllers can autowire `TemplateRendererInterface` directly without collision.
  - Stateless `StaticAssetResponder::class` (holding only `ResponseFactoryInterface` and `StreamFactoryInterface`, safely shared by both surfaces) + `ThemeRouteProvider` (tagged `RouteProviderInterface::SERVICE_TAG`) passing `$this->siteAssetsOverrideDir` per call and registering `/theme/assets/{file}` and `/theme/assets/ext/{namespace}/{file}` **only when at least one `SiteThemeInterface` or `SiteAssetProviderInterface` is registered**.
  - `HtmlResponder` (aliased to `HtmlResponderInterface::class`) wired with `self::SITE_RENDERER_SERVICE`, `SiteSettingsResolver`, and `self::SITE_ASSET_REGISTRY_SERVICE`.
- `AdminModule` registers its **own** isolated instances under distinct named service IDs:
  - `AdminModule::THEME_REGISTRY_SERVICE` (`'phrame.admin.theme_registry'`, `ThemeRegistry<AdminThemeInterface>` with `DefaultAdminTheme` as fallback)
  - `AdminModule::ASSET_REGISTRY_SERVICE` (`'phrame.admin.asset_registry'`, `AssetRegistry` collecting `phrame.admin_asset_provider`)
  - `AdminModule::RENDERER_SERVICE` (`'phrame.admin.template_renderer'`, `TwigTemplateRenderer` configured for the **`admin` scope**: `templates/admin/` overrides, `@admin_base`, `phrame.admin_template_namespace`, and filters matching `'admin'`)
  - **Admin and Site registries and renderers never share a container service ID or mutable `Environment` cache.**

### 2.3 Official Service Tags Introduced by `phramecms/theme`

| Tag String | Constant FQCN | Interface FQCN | Priority Behavior |
| :--- | :--- | :--- | :--- |
| `phrame.site_theme` | `PhrameCms\Theme\Contract\SiteThemeInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteThemeInterface` | Registered by unique `id()` into `ThemeModule::SITE_THEME_REGISTRY_SERVICE`; first registered becomes fallback when `site.settings` has no explicit `theme`. |
| `phrame.site_template_namespace` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface` | Higher priority providers register public Twig namespaces first; project overrides in `<siteOverride>/modules/<ns>/` take precedence. |
| `phrame.site_asset_provider` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface` | Validated unique namespaces served at `/theme/assets/ext/{namespace}/{file}` and enqueued via `HtmlResponder`. |
| `phrame.template_filter_provider` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface` | Registers Twig-free `TemplateFilterDefinition` callables filtered by scope (`'site'`, `'admin'`, or all scopes). |

Admin-specific tags stay in `phramecms/admin`, with their interfaces extending the shared base contracts from `phramecms/theme`:
- `phrame.admin_theme` → `AdminThemeInterface extends ThemeInterface`
- `phrame.admin_template_namespace` → `AdminTemplateNamespaceProviderInterface extends TemplateNamespaceProviderInterface`
- `phrame.admin_asset_provider` → `AdminAssetProviderInterface extends AssetProviderInterface`

---

## 3. Core PHP 8.5 Contracts & Twig Anti-Corruption Layer

### 3.1 Hexagonal Rendering Contracts (`PhrameCms\Theme\Contract\`)

Zero `Twig\*` types may appear in any class outside `PhrameCms\Theme\Bridge\*`.

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

use PhrameCms\Theme\Exception\TemplateException;

interface TemplateRendererInterface
{
    /**
     * @param array<string, mixed> $context
     *
     * @throws TemplateException
     */
    public function render(string $template, array $context = []): string;
}

interface ThemeAwareTemplateRendererInterface extends TemplateRendererInterface
{
    /**
     * @param array<string, mixed> $context
     * @param list<string> $activeThemePaths
     *
     * @throws TemplateException
     */
    public function renderWithThemePaths(
        string $template,
        array $context = [],
        array $activeThemePaths = [],
    ): string;
}

interface TemplateNamespaceProviderInterface
{
    /**
     * Map of template namespace name (without '@') => absolute template directory path.
     *
     * @return array<string, string>
     */
    public function namespaces(): array;
}

interface SiteTemplateNamespaceProviderInterface extends TemplateNamespaceProviderInterface
{
    public const string SERVICE_TAG = 'phrame.site_template_namespace';
}
```

**Twig-free template filter hook:**

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

use Closure;
use PhrameCms\Theme\Exception\ThemeException;

final readonly class TemplateFilterDefinition
{
    public const string NAME_PATTERN = '/\A[a-z][a-z0-9_]*\z/';

    public Closure $callable;

    /**
     * @param callable $callable
     * @param list<string> $scopes Empty list applies to all renderer scopes; e.g. ['admin'] or ['site'].
     *
     * @throws ThemeException
     */
    public function __construct(
        public string $name,
        callable $callable,
        public bool $isSafeHtml = false,
        public array $scopes = [],
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new ThemeException(sprintf('Invalid template filter name "%s".', $name));
        }

        $this->callable = Closure::fromCallable($callable);
    }

    public function appliesToScope(string $scope): bool
    {
        return $this->scopes === [] || in_array($scope, $this->scopes, true);
    }
}

interface TemplateFilterProviderInterface
{
    public const string SERVICE_TAG = 'phrame.template_filter_provider';

    /**
     * @return list<TemplateFilterDefinition>
     */
    public function filters(): array;
}
```

**Exception hierarchy (`PhrameCms\Theme\Exception\`):**
- `ThemeException extends CoreException`
- `TemplateException extends ThemeException`

### 3.2 `TwigTemplateRenderer` (Isolated Scopes & Layered Overrides)

`PhrameCms\Theme\Bridge\TwigTemplateRenderer implements ThemeAwareTemplateRendererInterface` generalizes `admin`'s existing renderer with:

- **Configurable `$scope`** (e.g. `'site'` or `'admin'`), used to filter `TemplateFilterProviderInterface` definitions.
- **Configurable optional `$baseTemplatesDir` and `$baseNamespace`** (e.g. `@admin_base` for Admin; optional `@site_base` or `null` when a site has no built-in fallback templates).
- **Empty main-namespace path support**: When `$baseTemplatesDir === null` and no project override or active theme paths are configured, `TwigTemplateRenderer` initializes Twig's `FilesystemLoader` with `[]` (rather than throwing) so module-only namespaced templates (`@my_module/...` via `SiteTemplateNamespaceProviderInterface`) still render cleanly.
- **Dynamic active-theme path resolver** (`?Closure $activeThemePathsResolver` returning `list<string>`), eliminating any coupling from `TwigTemplateRenderer` to `AdminSettingsResolver` or `SiteSettingsResolver`.
- **Layered template precedence**:
  1. Project overrides (`$projectOverridePaths`, e.g., `templates/site/` or `templates/admin/`)
  2. Active theme paths (`$activeThemePaths` from `renderWithThemePaths()` or `$activeThemePathsResolver`)
  3. Optional built-in fallback directory (`$baseTemplatesDir`, also registered under `@<baseNamespace>`)
- **Per-module namespace overrides**: For every registered namespace `@<ns>`, `<projectOverridePath>/modules/<ns>/` is automatically checked ahead of the module's own directory.
- **Non-negotiable Twig security invariants**:
  - `'autoescape' => 'html'`
  - `'strict_variables' => true`
  - Duplicate or reserved namespace names throw `TemplateException` eagerly at construction.
  - Per-layer-signature `Environment` caching so runtime theme switches take effect immediately with zero stale template caches.

### 3.3 Unified Theme Contract & Surface Separation

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface ThemeInterface
{
    /** Strict machine name matching `^[a-z][a-z0-9_]*$`. */
    public function id(): string;

    /** Human-readable display label. */
    public function label(): string;

    /**
     * Ordered template directories for this theme.
     *
     * @return list<string>
     */
    public function templatePaths(): array;

    /**
     * Explicit allowlist of static assets keyed by filename (e.g. `site.css`).
     *
     * @return array<string, array{path: string, contentType: string}>
     */
    public function assets(): array;

    /**
     * Ordered list of same-origin stylesheet URLs rendered in `<head>`.
     *
     * @return list<string>
     */
    public function stylesheets(): array;

    /**
     * Ordered list of same-origin deferred script URLs rendered in `<head>`.
     *
     * @return list<string>
     */
    public function scripts(): array;

    /**
     * Optional default template variables exposed under `theme.variables`.
     *
     * @return array<string, mixed>
     */
    public function variables(): array;
}

interface SiteThemeInterface extends ThemeInterface
{
    public const string SERVICE_TAG = 'phrame.site_theme';
}
```

**Generic `ThemeRegistry` (`PhrameCms\Theme\ThemeRegistry`, `@template T of ThemeInterface`):**
- Validates every `ThemeInterface::id()` against `self::ID_PATTERN` (`'/^[a-z][a-z0-9_]*$/D'`), rejects duplicate IDs with `ThemeException`, and validates every theme's `stylesheets()` and `scripts()` URLs as same-origin relative `/` paths (matching `AssetRegistry` parity).
- Accepts an optional `?ThemeInterface $fallbackTheme = null` (`@param ?T $fallbackTheme`). When `$fallbackTheme !== null` and its `id()` is not already in `$themes`, it is automatically prepended into the indexed registry so `all()`, `has()`, and `get()` always include it:
  - `all(): array` (`list<T>`)
  - `isEmpty(): bool`
  - `has(string $id): bool`
  - `get(string $id): ThemeInterface` (`@return T`, throws `ThemeException` if unknown)
  - `resolve(?string $id): ?ThemeInterface` (`@return ?T` — returns matching theme, else `$fallbackTheme`, else first registered theme, else `null` when empty)
  - `resolveOrDefault(?string $id, ThemeInterface $default): ThemeInterface` (`@param T $default`, `@return T` — guaranteed non-null lookup for surfaces with a built-in fallback such as `AdminSettingsResolver` passing `DefaultAdminTheme`)
- `ThemeModule::SITE_THEME_REGISTRY_SERVICE` registers `new ThemeRegistry($siteThemes, fallbackTheme: null)` (allowing `isEmpty() === true` on headless installs), while `AdminModule::THEME_REGISTRY_SERVICE` registers `new ThemeRegistry($adminThemes, fallbackTheme: $defaultAdminTheme)`.

### 3.4 Hardened Static Asset Registry & `StaticAssetResponder`

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Theme\Contract;

interface AssetProviderInterface
{
    /** Unique lowercase namespace matching `^[a-z][a-z0-9_]*$` (excluding reserved names). */
    public function namespace(): string;

    /** @return array<string, array{path: string, contentType: string}> */
    public function assets(): array;

    /** @return list<string> */
    public function stylesheets(): array;

    /** @return list<string> */
    public function scripts(): array;

    /** @return list<string> */
    public function pathPrefixes(): array;
}

interface SiteAssetProviderInterface extends AssetProviderInterface
{
    public const string SERVICE_TAG = 'phrame.site_asset_provider';
}
```

- **`PhrameCms\Theme\Asset\AssetRegistry`**: Generalized directly from `AdminAssetRegistry` (strict namespace regex, reserved namespace blocklist `['admin', 'admin_base', 'core', 'default', 'ext', 'site', 'site_base', 'theme']`, asset key regex rejecting `..`, same-origin `/` URL validation, and path-prefix matching).
- **`PhrameCms\Theme\Http\StaticAssetResponder`**: Completely stateless PSR-7 responder (depends only on `ResponseFactoryInterface` and `StreamFactoryInterface`, safely shared across `ThemeRouteProvider` and `Admin`'s `AssetController`):
  - `serveThemeAsset(ServerRequestInterface $request, ?ThemeInterface $activeTheme, array $fallbackAssets = [], ?string $overrideDirectory = null): ResponseInterface`
  - `serveExtensionAsset(ServerRequestInterface $request, AssetRegistry $assetRegistry): ResponseInterface`
  - Enforces `ASSET_KEY_PATTERN`, `ALLOWED_OVERRIDE_EXTENSIONS` MIME allowlist (`css`, `js`, `svg`, `png`, `jpg`, `jpeg`, `webp`, `ico`, `woff2`, `woff`), `realpath()` directory confinement for project override directories (`assets/site/` vs `assets/admin/`), and `realpath()` parent-directory symlink-escape rejection (`!str_starts_with($resolvedPath, $declaredDir . DIRECTORY_SEPARATOR)`) for **both** `ThemeInterface::assets()` and extension assets.
  - Emits `X-Content-Type-Options: nosniff` on every asset response (providing defense-in-depth on `/theme/assets/*` even without a site-level `SecurityHeadersMiddleware`), `Cache-Control: public, max-age=3600` on 200 responses, and `Cache-Control: no-store` on 404 responses.
- **`PhrameCms\Theme\Routing\ThemeRouteProvider`**:
  - Registers `theme.assets` (`GET <siteAssetsUrlPrefix>/{file}`) and `theme.assets.ext` (`GET <siteAssetsUrlPrefix>/ext/{namespace}/{file}`), both with `meta: ['public' => true]`, **only when `!$siteThemeRegistry->isEmpty() || $siteAssetRegistry->namespaces() !== []`**.
  - On headless installs (zero site themes and zero site asset providers), **zero routes are registered**.

### 3.5 `HtmlResponder` & `SiteSettings` (`site.settings`)

**`PhrameCms\Theme\Contract\HtmlResponderInterface` & `PhrameCms\Theme\Http\HtmlResponder`:**
- `html(string $template, array $context = [], int $status = 200, ?string $currentPath = null): ResponseInterface`
  - Resolves active `SiteSettings` and active `SiteThemeInterface` (if any), merges path-scoped `ThemeModule::SITE_ASSET_REGISTRY_SERVICE` (`AssetRegistry`) stylesheets/scripts, injects `theme` presentation context (`id`, `label`, `site_name`, `stylesheets`, `scripts`, `variables`), renders via `ThemeAwareTemplateRendererInterface` / `TemplateRendererInterface`, and returns a PSR-7 `text/html; charset=utf-8` response.
- `notFound(string $template, array $context = [], ?string $currentPath = null): ResponseInterface` — convenience wrapper returning HTTP `404`.
- `redirect(string $location, int $status = 302, bool $allowExternal = false): ResponseInterface` — validates `$location` with `PhrameCms\Routing\Http\SafeUrlValidator::isSafeRelativePath()` by default (blocking external Open Redirects as well as unsafe schemes and protocol-relative `//`), and only permits `http(s)://` URLs via `SafeUrlValidator::isSafeUrl()` when `$allowExternal === true` (throwing `ThemeException` on invalid locations).

**`site.settings` Config Schema (`PhrameCms\Theme\Config\SiteSettingsSchemaProvider`):**
```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "title": "Public Site Appearance Settings",
  "type": "object",
  "properties": {
    "theme": {
      "type": ["string", "null"],
      "pattern": "^[a-z][a-z0-9_]*$",
      "default": null
    },
    "site_name": {
      "type": "string",
      "minLength": 1,
      "maxLength": 100,
      "default": "PhrameCMS"
    }
  },
  "additionalProperties": false
}
```
- `SiteSettings` (`readonly` DTO: `?string $theme = null`, `string $siteName = ThemeModule::DEFAULT_SITE_NAME`).
- `SiteSettingsResolver`: Reads `site.settings` from optional `ConfigStorageInterface` (gracefully falling back to constructor defaults if `phramecms/config` is not installed or `site.settings` is not yet stored) and resolves the active `?SiteThemeInterface` via `ThemeModule::SITE_THEME_REGISTRY_SERVICE`.

---

## 4. Security Threat Model & Invariants

| Threat | Attack Vector | Mitigation & Architectural Invariant | Owner |
| :--- | :--- | :--- | :--- |
| **Directory Traversal / Symlink Escape** | `GET /theme/assets/../../.env` or symlinked theme/extension asset pointing outside package dir | `ASSET_KEY_PATTERN` rejects `/` and `..`; `realpath()` prefix confinement enforced on project override directories (`assets/site/`, `assets/admin/`), `ThemeInterface::assets()`, and extension asset parent directories; `X-Content-Type-Options: nosniff` emitted on every asset response | `StaticAssetResponder`, `AssetRegistry` |
| **XSS via Template Rendering** | Untrusted entity or user field rendered into public HTML | `TwigTemplateRenderer` enforces `autoescape: 'html'` and `strict_variables: true`; `Twig\*` types never leak into public contracts; `TemplateFilterDefinition::$isSafeHtml` defaults to `false` | `TwigTemplateRenderer`, `TemplateFilterDefinition` |
| **Cross-Surface Template & Override Leakage** | Public site theme accidentally overriding Admin templates (`layout.html.twig`), assets, or exposing `admin_*` filters | Strictly separate named DI services (`ThemeModule::SITE_*_SERVICE` vs `AdminModule::*_SERVICE`), separate override roots (`templates/site/` vs `templates/admin/`, per-call `$overrideDirectory` on `StaticAssetResponder`), and scoped `TemplateFilterDefinition::$scopes` | `ThemeModule`, `AdminModule`, `StaticAssetResponder` |
| **External Script / CSS Injection (CSP Bypass)** | Malicious or misconfigured theme or asset provider injecting `https://evil.example/x.js` or `//evil.example/x.js` | Both `ThemeRegistry` and `AssetRegistry` validate all `stylesheets()` and `scripts()` URLs strictly as same-origin relative `/` paths (rejecting `//`, `/\`, and control characters) | `ThemeRegistry`, `AssetRegistry` |
| **Open Redirect in Theme Controllers** | Unvalidated redirect target (including `https://evil.example/phish`) passed to `HtmlResponder::redirect()` | `HtmlResponder::redirect()` enforces `SafeUrlValidator::isSafeRelativePath()` by default (blocking external hosts, `javascript:`, `data:`, and `//`), requiring explicit `$allowExternal: true` opt-in for `http(s)://` URLs | `HtmlResponder` |
| **Unauthorized Theme Switching** | Non-admin user changing active public theme or site name | `/admin/appearance` mutates `site.settings` strictly through `OperationBus` (`config.set`), enforcing RBAC (`config.write`), `SessionAuthMiddleware` CSRF verification, `dry_run` preview, and immutable audit logging | `AppearanceAdminController`, `OperationBus` |
| **Headless Attack Surface Creep** | Headless API/MCP deployments exposing unnecessary `/theme/assets/*` endpoints | `ThemeRouteProvider` registers zero routes when no `SiteThemeInterface` or `SiteAssetProviderInterface` is present; `/admin/appearance` hides the Public Site Theme section when the site `ThemeRegistry` is empty | `ThemeRouteProvider`, `AppearanceAdminController` |
| **Public Form CSRF** | Cross-site `POST` to public theme contact/comment/member forms | Public themes attach `PhrameCms\Routing\Middleware\CsrfMiddleware` (shipped in `routing v0.2.1`) on unauthenticated `POST` routes and `SessionRoute` + `SessionAuthMiddleware` on authenticated member routes | `phramecms/routing`, `phramecms/user` |

---

## 5. `phramecms/admin` Clean-Cut Migration & UX

### 5.1 Clean-Cut Migration in `phramecms/admin` (Target `v0.3.0`)

`phramecms/admin` adds `"phramecms/theme": "^0.3"` to `require`, adds `ThemeModule::NAME` (`'phrame.theme'`) to `AdminModule::dependencies()`, and **removes `"twig/twig"`** from its own `require` — making `phramecms/admin` 100% Twig-free!

| Removed from `phramecms/admin` | Replaced by (`phramecms/theme`) |
| :--- | :--- |
| `PhrameCms\Admin\Contract\TemplateRendererInterface` | `PhrameCms\Theme\Contract\TemplateRendererInterface` |
| `PhrameCms\Admin\Contract\ThemeAwareTemplateRendererInterface` | `PhrameCms\Theme\Contract\ThemeAwareTemplateRendererInterface` |
| `PhrameCms\Admin\Exception\AdminTemplateException` | `PhrameCms\Theme\Exception\TemplateException` |
| `PhrameCms\Admin\Bridge\TwigTemplateRenderer` | `PhrameCms\Theme\Bridge\TwigTemplateRenderer` |
| `PhrameCms\Admin\Asset\AdminAssetRegistry` | `PhrameCms\Theme\Asset\AssetRegistry` |
| `PhrameCms\Admin\Theme\AdminThemeRegistry` | `PhrameCms\Theme\ThemeRegistry` |

**Retained in `phramecms/admin` (thin, Admin-scoped extensions):**
- `AdminThemeInterface extends ThemeInterface` (`SERVICE_TAG = 'phrame.admin_theme'`)
- `AdminTemplateNamespaceProviderInterface extends TemplateNamespaceProviderInterface` (`SERVICE_TAG = 'phrame.admin_template_namespace'`)
- `AdminAssetProviderInterface extends AssetProviderInterface` (`SERVICE_TAG = 'phrame.admin_asset_provider'`)
- `AdminPresenterFilterProvider implements TemplateFilterProviderInterface` (tagged `TemplateFilterProviderInterface::SERVICE_TAG`, `scopes: ['admin']`) registering `admin_state`, `admin_transition_verb`, `admin_enum_label`, `admin_time_text`, `admin_time`
- `AssetController` refactored into a thin wrapper delegating file serving to the stateless `StaticAssetResponder` with `overrideDirectory: $this->overrideDirectory` (`assets/admin/`)
- `AdminResponder` wired with `AdminModule::RENDERER_SERVICE`, `AdminModule::ASSET_REGISTRY_SERVICE`, and `AdminSettingsResolver` (which uses `ThemeRegistry::resolveOrDefault($settings->theme, $defaultAdminTheme)` against `AdminModule::THEME_REGISTRY_SERVICE` for guaranteed non-null `AdminThemeInterface` resolution)

### 5.2 `/admin/appearance` Public Site Theme Switcher

`AppearanceAdminController` accepts optional `?ThemeRegistry $siteThemeRegistry = null` (resolved from `ThemeModule::SITE_THEME_REGISTRY_SERVICE`, `@var ?ThemeRegistry<SiteThemeInterface>`) and `?SiteSettingsResolver $siteSettingsResolver = null`:

- **When `$siteThemeRegistry === null || $siteThemeRegistry->isEmpty()`** (headless installs like `website/`): `/admin/appearance` renders **only** the Admin Appearance card (`admin.settings`) — zero visual change for headless sites.
- **When one or more `SiteThemeInterface` services are installed**: `/admin/appearance` renders a second **"Public Site Theme"** card (`POST /admin/appearance/site`) allowing administrators with `config.write` permission to:
  - Select the active public theme from installed `SiteThemeInterface` options (`id` + `label`)
  - Configure `site_name`
  - Preview (`dry_run: true`) and apply changes to `site.settings` via `OperationBus` (`config.set`) with diff preview and audit logging.

### 5.3 Example: Composer-Packaged Public Theme (How `_sandbox`'s `DogSite` Simplifies)

With `phramecms/theme`, a reusable public theme package declares **zero dependency on `phramecms/admin`**:

```php
final readonly class CanineCompassTheme implements SiteThemeInterface
{
    public function id(): string { return 'canine_compass'; }
    public function label(): string { return 'Canine Compass'; }

    public function templatePaths(): array
    {
        return [dirname(__DIR__) . '/templates'];
    }

    public function assets(): array
    {
        $dir = dirname(__DIR__) . '/assets';

        return [
            'dog-site.css' => ['path' => $dir . '/dog-site.css', 'contentType' => 'text/css; charset=utf-8'],
            'breed-retriever.svg' => ['path' => $dir . '/dogs/breed-retriever.svg', 'contentType' => 'image/svg+xml'],
        ];
    }

    public function stylesheets(): array { return ['/theme/assets/dog-site.css']; }
    public function scripts(): array { return []; }
    public function variables(): array { return []; }
}
```

- `DogSiteModule::dependencies()` drops `AdminModule::NAME` completely → `[RoutingModule::NAME, ThemeModule::NAME, EntityModule::NAME]`.
- `DogSiteController` autowires `HtmlResponderInterface` (no hand-written `html()` boilerplate; `{{ theme.stylesheets }}` and `{{ theme.site_name }}` are injected automatically).
- All CSS/SVG assets live inside the package and serve safely at `/theme/assets/*` with zero copying into `public/assets/`, while site owners can still override any template in `templates/site/` or any asset in `assets/site/`.
- `DogSiteEntityUrlProvider` (`phrame.entity_url_provider`, shipped in `v0.2.0`) continues to power Admin's "View on site" links automatically whenever `phramecms/admin` *is* installed — and gracefully does nothing when `/admin` is disabled!

---

## 6. Implementation Wave Plan

### Prerequisites (Already Shipped)
- [x] Phase 1 shared utilities (`phramecms/routing`, `phramecms/user`, `phramecms/entity`, `phramecms/admin` `v0.2.0`)
- [x] Track 2A public-form `CsrfMiddleware` (`phramecms/routing` & `phramecms/admin` `v0.2.1`)

### Ordered Follow-Up Issues (Created Once RFC 003 Is `Accepted`)

1. **Wave 1 — `PhrameCMS/theme` (new repository, `kind/contract`, `wave/1-infra`)**:
   - Scaffold `phramecms/theme` (`composer.json`, PHPStan max, PER-CS, PHPUnit, Infection, CI workflow, `AGENTS.md`).
   - Implement `ThemeModule`, rendering contracts + `TemplateFilterDefinition` / `TemplateFilterProviderInterface`, `TwigTemplateRenderer` (with scope & filter support), `ThemeInterface` / `SiteThemeInterface` / `ThemeRegistry`, `AssetProviderInterface` / `SiteAssetProviderInterface` / `AssetRegistry` / `StaticAssetResponder` / `ThemeRouteProvider`, `SiteSettings` / `SiteSettingsSchemaProvider` / `SiteSettingsResolver`, `HtmlResponderInterface` / `HtmlResponder`, and contract boundary tests proving zero `Twig\*` leakage outside `Bridge\`.
2. **Wave 2 — `PhrameCMS/admin` (`kind/feature`, `wave/3-interfaces`, blocked by #1)**:
   - Clean-cut migration onto `phramecms/theme` (remove `twig/twig` direct dep and all 6 moved classes; wire `AdminModule::RENDERER_SERVICE`, `AdminPresenterFilterProvider`, and `StaticAssetResponder`).
   - Add conditional **Public Site Theme** (`site.settings`) management section on `/admin/appearance` (`POST /admin/appearance/site`) hidden when the site `ThemeRegistry` (`ThemeModule::SITE_THEME_REGISTRY_SERVICE`) is empty.
3. **Wave 3 — `PhrameCMS/cms` & `PhrameCMS/skeleton` (`kind/infra`, `wave/4-integration`, blocked by #1, #2)**:
   - Bundle `phramecms/theme` in `cms/composer.json` and add cross-module E2E tests in `cms/tests/e2e` covering: (a) a public `SiteThemeInterface` rendering HTML & `/theme/assets/*` with zero `AdminModule` loaded, (b) isolated `admin` vs `site` template overrides, and (c) `/admin/appearance` switching `site.settings` via `OperationBus` (and hiding the section on headless installs).
   - Wire `ThemeModule` into `skeleton`'s `AppBootstrap` (`templates/site/`, `assets/site/`, `PHRAME_SITE_TEMPLATES_DIR`, `PHRAME_SITE_ASSETS_DIR`).
4. **Wave 4 — `PhrameCMS/docs` (`kind/docs`, `wave/4-integration`, blocked by #2, #3)**:
   - Update `guides/architecture.md`, `guides/custom-modules.md`, `reference/service-tags.md`, `reference/env-vars.md`, and add a cookbook recipe for building a standalone Composer-packaged public theme.
5. **Coordinated `v0.3.0` Release & RFC Closure**:
   - Cut coordinated `v0.3.0` releases, verify `_sandbox`'s `DogSite` runs with zero `AdminModule` dependency, and mark RFC 003 `Implemented`.

*(Track 2C — **RFC 004: Dedicated Interactive Form Engine (`phramecms/form`)** — will follow on top of `phramecms/theme` and `CsrfMiddleware`.)*
