# PhrameCMS (`phramecms/cms`)

Composer **metapackage** (`"type": "metapackage"`) and ecosystem architecture documentation for **PhrameCMS** — an AI-first, API-native, micro-kernel modular PHP 8.5 CMS.

Installing `phramecms/cms` pulls in `phramecms/core` together with the curated set of official PhrameCMS modules (`database`, `config`, `routing`, `entity`, `user`, `api`, `mcp`, `cli`, `admin`, `proposal`) with compatible version constraints.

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

## Included Modules

| Repository | Composer Package | Role |
| :--- | :--- | :--- |
| [`PhrameCMS/core`](https://git.itsup.dk/PhrameCMS/core) | `phramecms/core` | Micro-kernel: PSR-11 DI + tags, module DAG loader, PSR-14 events, Operation Pipeline |
| [`PhrameCMS/database`](https://git.itsup.dk/PhrameCMS/database) | `phramecms/database` | DB abstraction: `QueryBuilder`, `SchemaBuilder`, PDO & InMemory drivers |
| [`PhrameCMS/config`](https://git.itsup.dk/PhrameCMS/config) | `phramecms/config` | Config management: active store, export/import, JSON Schema validation, dry-run & rollback |
| [`PhrameCMS/routing`](https://git.itsup.dk/PhrameCMS/routing) | `phramecms/routing` | PSR-7/15 HTTP router, middleware pipeline, RFC 9457 error handling |
| [`PhrameCMS/entity`](https://git.itsup.dk/PhrameCMS/entity) | `phramecms/entity` | Dynamic entity types, bundles, Drupal-inspired fields, revisions & workflow states |
| [`PhrameCMS/user`](https://git.itsup.dk/PhrameCMS/user) | `phramecms/user` | Users, roles, granular RBAC, scoped AI agent tokens & persistent audit trail |
| [`PhrameCMS/api`](https://git.itsup.dk/PhrameCMS/api) | `phramecms/api` | Plug-and-play REST / JSON:API endpoints & dynamic OpenAPI 3.1 generator |
| [`PhrameCMS/mcp`](https://git.itsup.dk/PhrameCMS/mcp) | `phramecms/mcp` | Native MCP server (stdio & HTTP) exposing schemas, content & config to AI agents |
| [`PhrameCMS/cli`](https://git.itsup.dk/PhrameCMS/cli) | `phramecms/cli` | Structured JSON-capable CLI discovering module commands |
| [`PhrameCMS/admin`](https://git.itsup.dk/PhrameCMS/admin) | `phramecms/admin` | Server-rendered Twig Admin UI for content, schema, config, access & audit governance |
| [`PhrameCMS/proposal`](https://git.itsup.dk/PhrameCMS/proposal) | `phramecms/proposal` | Change proposal queue: dry-run staging, optimistic concurrency, human review & audit attribution |

## Requirements

- PHP `^8.5`
- Composer `^2.8`
