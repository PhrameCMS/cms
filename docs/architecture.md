# PhrameCMS — Architecture Overview

## 1. Design Goals
- **AI-First**: Every content and configuration mutation is exposed through self-describing, JSON-Schema-validated, permission-checked, auditable **Operations** supporting `dry_run` previews and rollback.
- **Plug-and-Play Headless API**: Defining an entity type, bundle, or Drupal-style field immediately updates REST/JSON:API routes, OpenAPI 3.1 specs, MCP tools/resources, and CLI introspection.
- **Micro-Kernel Modularity**: `phramecms/core` contains zero CMS business logic; every capability (Logging, DB, Config, Routing, Entity/Fields, Users/Auth, Theming/Views, Forms, API, MCP, CLI, Admin UI, Change Proposals) is a standalone Composer module.

## 2. Dependency Waves

```
Wave 0: core
Wave 1: logging (opt -> database, config, cli, mcp, admin)  |  database  |  config (optional -> database)  |  routing
        theme (-> core, routing, opt config)
Wave 2: user (-> core, database, opt routing)
        entity (-> core, database, config)
        form (-> core, entity, opt theme)
        proposal (-> core, database)
Wave 3: api (-> core, routing, entity, config, opt user)
        mcp (-> core, opt user, opt routing)
        cli (-> core)
        admin (-> core, routing, user, entity, config, theme, form, opt proposal)
Wave 4: cms (Composer metapackage pinning core + all 13 official modules) + starter project (`phramecms/skeleton`) / E2E suite
```

## 3. Centralized Operation Pipeline (Core)
All interface and governance modules (`api`, `mcp`, `cli`, `admin`, `proposal`) are **thin adapters** calling `PhrameCms\Core\Operation\OperationBus::execute(OperationRequest $request)`:
1. Resolve `OperationInterface` by name (`entity.create`, `config.import`, `field_instance.attach`, ...).
2. Enforce authorization via `PolicyEnforcerInterface` using `ExecutionContext::actor` (`human` or `agent` with explicit scopes).
3. Validate input against `OperationInterface::inputSchema()` via `SchemaValidatorInterface`.
4. Deduplicate retries if `idempotencyKey` is supplied.
5. Execute in `dryRun` mode (structured diff preview, zero side effects) or live mode.
6. Emit immutable `AuditRecord` via `AuditLoggerInterface`.

## 4. Composer Package Resolution (`^0.2` / `^0.3` on Packagist)
All official `phramecms/*` packages are published on Packagist and resolved via standard SemVer constraints (`^0.2` / `^0.3`), with no custom VCS `repositories` block required:

```json
{
  "require": {
    "php": "^8.5",
    "phramecms/cms": "^0.3"
  }
}
```

In local multi-repo development alongside `cms/`, Composer `path` repositories (`../*`) may be used for instant cross-repo iteration.

## 5. Architecture Decision Records & RFCs
- [RFC Process & Index](rfcs/README.md) — Lifecycle rules (`Proposed` → `Accepted` → `Implemented`), retention policy, and index of PhrameCMS RFCs.
- [RFC 001: Standalone Media & Asset Management Module (`phramecms/media`)](rfcs/001-media-assets.md) — Architecture, storage & upload validation contracts, `media` entity model, security threat model, transport surfaces, and implementation wave plan.
- [RFC 002: Declarative Starter Schema Recipes (`phramecms/recipes`)](rfcs/002-starter-recipes.md) — Declarative `recipe.json` Draft 2020-12 schema aligned with `schema.apply`, Composer & local discovery, starter recipes (`blog`, `docs`, `headless-catalog`), RBAC/conflict/atomicity semantics, CLI/MCP UX, and implementation wave plan.
- [RFC 003: Shared Theming & View Layer (`phramecms/theme`)](rfcs/003-shared-theming-and-view-layer.md) — Shared Twig Anti-Corruption Layer, site/admin theme and asset registries, `StaticAssetResponder`, `site.settings`, `HtmlResponder`, and `phramecms/admin` migration.
- [RFC 004: Interactive Form Engine (`phramecms/form`)](rfcs/004-interactive-form-engine.md) — Schema-driven form mapper, view builder, scoped and repeater widget contracts, standalone `FormProcessor`, optional `@form` partials, and `phramecms/admin` migration.
- [RFC 005: Structured Operational Logging & Diagnostics (`phramecms/logging`)](rfcs/005-logging.md) — Wave 0 PSR-3 channel & ambient context contracts, Monolog v3 pipeline, two-layer env/config model, `stderr,file` default + opt-in `db` ring-buffer, mandatory secret redaction, cross-module instrumentation, and queryable CLI/MCP/Admin diagnostics (`log.list`).
