# PhrameCMS (`phramecms/cms`)

Starter distribution, multi-repo integration workspace, architecture documentation, and end-to-end test suite for **PhrameCMS** — an AI-first, API-native, micro-kernel modular PHP 8.5 CMS.

## What Lives Here

- **Starter Application Entrypoints**: `public/index.php` (HTTP/API/MCP) and `bin/phrame` (CLI & MCP stdio).
- **Module Composition**: Wires `phramecms/core` and official modules together via Composer (`path` repositories for local sibling checkouts, Forgejo VCS/package registry for standalone installs).
- **Architecture & RFCs**: Cross-cutting design specifications, module contract standards, and autonomous agentic development conventions.
- **Cross-Module E2E Test Suite**: Verifies that `core`, `database`, `config`, `routing`, `entity`, `user`, `api`, `mcp`, and `cli` work seamlessly together.

## Module Ecosystem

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

## Requirements

- PHP `^8.5`
- Composer `^2.8`
