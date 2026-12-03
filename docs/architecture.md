# PhrameCMS — Architecture Overview

## 1. Design Goals
- **AI-First**: Every content and configuration mutation is exposed through self-describing, JSON-Schema-validated, permission-checked, auditable **Operations** supporting `dry_run` previews and rollback.
- **Plug-and-Play Headless API**: Defining an entity type, bundle, or Drupal-style field immediately updates REST/JSON:API routes, OpenAPI 3.1 specs, MCP tools/resources, and CLI introspection.
- **Micro-Kernel Modularity**: `phramecms/core` contains zero CMS business logic; every capability (DB, Config, Routing, Entity/Fields, Users/Auth, API, MCP, CLI) is a standalone Composer module.

## 2. Dependency Waves

```
Wave 0: core
Wave 1: database  |  config (optional -> database)  |  routing
Wave 2: user (-> core, database, opt routing)  |  entity (-> core, database, config)
Wave 3: api (-> core, routing, entity, config, opt user)
        mcp (-> core, opt user, opt routing)
        cli (-> core)
Wave 4: cms (Composer metapackage pinning all official modules) + starter project / E2E suite
```

## 3. Centralized Operation Pipeline (Core)
All interface modules (`api`, `mcp`, `cli`) are **thin adapters** calling `PhrameCms\Core\Operation\OperationBus::execute(OperationRequest $request)`:
1. Resolve `OperationInterface` by name (`entity.create`, `config.import`, `field_instance.attach`, ...).
2. Enforce authorization via `PolicyEnforcerInterface` using `ExecutionContext::actor` (`human` or `agent` with explicit scopes).
3. Validate input against `OperationInterface::inputSchema()` via `SchemaValidatorInterface`.
4. Deduplicate retries if `idempotencyKey` is supplied.
5. Execute in `dryRun` mode (structured diff preview, zero side effects) or live mode.
6. Emit immutable `AuditRecord` via `AuditLoggerInterface`.

## 4. Early `0.x` Forgejo VCS Composer Pattern
During `0.x`, every module resolves sibling `phramecms/*` packages directly from Forgejo public HTTPS VCS URLs (so CI and standalone checkouts require zero SSH keys or Packagist publishing):

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://git.itsup.dk/PhrameCMS/core.git" }
  ],
  "minimum-stability": "dev",
  "prefer-stable": true
}
```

In local multi-repo development inside `cms/`, Composer `path` repositories (`../*`) may be used for instant cross-repo iteration.

## 5. Architecture Decision Records & RFCs
- [RFC Process & Index](rfcs/README.md) — Lifecycle rules (`Proposed` → `Accepted` → `Implemented`), retention policy, and index of PhrameCMS RFCs.
- [RFC 001: Standalone Media & Asset Management Module (`phramecms/media`)](rfcs/001-media-assets.md) — Architecture, storage & upload validation contracts, `media` entity model, security threat model, transport surfaces, and implementation wave plan.
- [RFC 002: Declarative Starter Schema Recipes (`phramecms/recipes`)](rfcs/002-starter-recipes.md) — Declarative `recipe.json` Draft 2020-12 schema aligned with `schema.apply`, Composer & local discovery, starter recipes (`blog`, `docs`, `headless-catalog`), RBAC/conflict/atomicity semantics, CLI/MCP UX, and implementation wave plan.
