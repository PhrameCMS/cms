# AGENTS.md — `phramecms/cms`

> Ecosystem architecture, extension, workflow & RFC docs live in `docs/architecture.md`, `docs/custom-modules.md`, `docs/agentic-workflow.md`, and `docs/rfcs/README.md`.

## Repository Purpose
`phramecms/cms` is a **pure Composer metapackage** (`"type": "metapackage"`) that bundles `phramecms/core` and all 10 official PhrameCMS modules (`database`, `config`, `routing`, `entity`, `user`, `api`, `mcp`, `cli`, `admin`, `proposal`), plus ecosystem-wide documentation under `docs/`.

## Strict Boundaries (Non-Goals)
- **Zero library or application source code**: Keep module code in its dedicated `PhrameCMS/<module>` repository and runnable starter project files (`public/index.php`, `bin/phrame`) in a separate starter project template.
- **Zero local machine paths, secrets, or personal `.agents/` scripts**: Keep local agent skills/scripts in the parent workspace `.agents/` directory, never committed here.
- **RFC lifecycle**: Follow `docs/rfcs/README.md`. Never delete merged RFCs; mark them `Implemented` (and update the index in `docs/rfcs/README.md`) in the final integration PR, and treat `Implemented` RFCs as historical records rather than overriding live module code or docs.

## Dependencies (Early `0.x`)
- Resolves official `phramecms/*` modules via Forgejo HTTPS VCS repositories (`https://git.itsup.dk/PhrameCMS/*.git`).

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, update `composer.json` / `docs/`.
3. Run `composer validate --strict` (and `composer check` once configured) before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
