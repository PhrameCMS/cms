# AGENTS.md — `phramecms/cms`

> Ecosystem architecture & workflow docs live in `docs/architecture.md` and `docs/agentic-workflow.md`.

## Repository Purpose
`phramecms/cms` is the starter distribution, local multi-repo integration workspace, architecture handbook, and end-to-end test harness for the entire PhrameCMS ecosystem.

## Strict Boundaries (Non-Goals)
- Keep reusable library/module code in its dedicated `PhrameCMS/<module>` repository — NOT here.
- This repo ONLY holds: starter entrypoints (`public/index.php`, `bin/phrame`), Composer wiring (path/VCS repos), architecture docs, and cross-module E2E tests.

## Dependencies (Early `0.x`)
- Local workspace uses Composer `path` repositories (`../*`) when sibling checkouts exist; CI/standalone installs use Forgejo VCS repositories (`https://git.itsup.dk/PhrameCMS/*.git`).

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + E2E tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
