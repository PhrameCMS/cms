<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-wordmark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-wordmark-light.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-wordmark-light.svg" alt="PhrameCMS" height="44">
  </picture>
</p>

# PhrameCMS (`phramecms/cms`)

Composer **metapackage** (`"type": "metapackage"`) and ecosystem architecture documentation for **PhrameCMS** — an AI-first, API-native, micro-kernel modular PHP 8.5 CMS.

Installing `phramecms/cms` pulls in `phramecms/core` together with the curated set of 13 official PhrameCMS modules (`logging`, `database`, `config`, `routing`, `entity`, `user`, `theme`, `form`, `api`, `mcp`, `cli`, `admin`, `proposal`) with compatible version constraints.

## What Lives Here

- **`composer.json` (Metapackage)**: Declares the curated bundle of official `phramecms/*` packages (no application entrypoints or library source code).
- **Ecosystem Docs (`docs/`)**:
  - [Architecture Overview](docs/architecture.md)
  - [Custom Module Extension Specification](docs/custom-modules.md)
  - [Autonomous Agentic Development Workflow](docs/agentic-workflow.md)
  - **RFCs / ADRs (`docs/rfcs/`)**:
    - [RFC Process & Index](docs/rfcs/README.md)
    - [RFC 001: Standalone Media & Asset Management (`phramecms/media`)](docs/rfcs/001-media-assets.md)
    - [RFC 002: Declarative Starter Schema Recipes (`phramecms/recipes`)](docs/rfcs/002-starter-recipes.md)
    - [RFC 003: Shared Theming & View Layer (`phramecms/theme`)](docs/rfcs/003-shared-theming-and-view-layer.md)
    - [RFC 004: Interactive Form Engine (`phramecms/form`)](docs/rfcs/004-interactive-form-engine.md)
    - [RFC 005: Structured Operational Logging & Diagnostics (`phramecms/logging`)](docs/rfcs/005-logging.md)

## Included Modules

| Repository | Composer Package | Role |
| :--- | :--- | :--- |
| [`PhrameCMS/core`](https://github.com/PhrameCMS/core) | `phramecms/core` | Micro-kernel: PSR-11 DI + tags, module DAG loader, PSR-14 events, Operation Pipeline |
| [`PhrameCMS/logging`](https://github.com/PhrameCMS/logging) | `phramecms/logging` | Structured Monolog v3 operational logging, secret redaction, JSONL/DB sinks & CLI/MCP/Admin log diagnostics |
| [`PhrameCMS/database`](https://github.com/PhrameCMS/database) | `phramecms/database` | DB abstraction: `QueryBuilder`, `SchemaBuilder`, PDO & InMemory drivers |
| [`PhrameCMS/config`](https://github.com/PhrameCMS/config) | `phramecms/config` | Config management: active store, export/import, JSON Schema validation, dry-run & rollback |
| [`PhrameCMS/routing`](https://github.com/PhrameCMS/routing) | `phramecms/routing` | PSR-7/15 HTTP router, middleware pipeline, RFC 9457 error handling |
| [`PhrameCMS/entity`](https://github.com/PhrameCMS/entity) | `phramecms/entity` | Dynamic entity types, bundles, Drupal-inspired fields, revisions & workflow states |
| [`PhrameCMS/user`](https://github.com/PhrameCMS/user) | `phramecms/user` | Users, roles, granular RBAC, scoped AI agent tokens & persistent audit trail |
| [`PhrameCMS/theme`](https://github.com/PhrameCMS/theme) | `phramecms/theme` | Shared Twig ACL, theme/asset registries, `StaticAssetResponder`, `site.settings`, and `HtmlResponder` |
| [`PhrameCMS/form`](https://github.com/PhrameCMS/form) | `phramecms/form` | Schema-driven form mapper, view builder, scoped widget contracts, standalone `FormProcessor`, and `@form` partials |
| [`PhrameCMS/api`](https://github.com/PhrameCMS/api) | `phramecms/api` | Plug-and-play REST / JSON:API endpoints & dynamic OpenAPI 3.1 generator |
| [`PhrameCMS/mcp`](https://github.com/PhrameCMS/mcp) | `phramecms/mcp` | Native MCP server (stdio & HTTP) exposing schemas, content & config to AI agents |
| [`PhrameCMS/cli`](https://github.com/PhrameCMS/cli) | `phramecms/cli` | Structured JSON-capable CLI discovering module commands |
| [`PhrameCMS/admin`](https://github.com/PhrameCMS/admin) | `phramecms/admin` | Server-rendered Admin UI (built on `theme` + `form`) for content, schema, config, appearance, access & audit governance |
| [`PhrameCMS/proposal`](https://github.com/PhrameCMS/proposal) | `phramecms/proposal` | Change proposal queue: dry-run staging, optimistic concurrency, human review & audit attribution |

## Requirements

- PHP `^8.5`
- Composer `^2.8`
