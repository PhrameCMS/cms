# Autonomous Agentic Development Workflow

PhrameCMS is structured so autonomous coding agents can reliably build, verify, and propose changes across all 10 repositories with minimal coordination friction.

## 1. Source of Truth
- **Issues & Dependencies**: Tracked exclusively in Forgejo under `https://git.itsup.dk/org/PhrameCMS` using native Forgejo cross-repo issue dependencies.
- **Contracts**: Public interfaces, DTOs, and JSON Schemas are specified in `kind/contract` issues and locked per wave before downstream modules implement against them.

## 2. Org-Wide Label State Machine

| Scope | Labels | Meaning |
| :--- | :--- | :--- |
| **Status** (exclusive) | `status/draft`, `status/ready`, `status/in-progress`, `status/in-review`, `status/blocked` | Lifecycle state of an issue |
| **Autonomy** | `agent/autonomous`, `agent/auto-merge`, `human/decision` | Who may execute and whether low-risk auto-merge is permitted |
| **Kind** (exclusive) | `kind/contract`, `kind/feature`, `kind/test`, `kind/infra`, `kind/docs` | Work classification |
| **Wave** (exclusive) | `wave/0-core`, `wave/1-infra`, `wave/2-domain`, `wave/3-interfaces`, `wave/4-integration` | Dependency sequencing wave |

## 3. Autonomous Agent Loop
1. **Select**: Query open issues labeled `status/ready` + `agent/autonomous` that have **zero open Forgejo dependencies** and do NOT have `human/decision`.
2. **Claim**: Switch label to `status/in-progress` and comment with agent identifier + branch name.
3. **Implement**:
   - Create branch from `main`: `<type>/issue-<id>-<short-slug>` (e.g., `feat/issue-3-operation-bus`).
   - Strictly respect the repository's `AGENTS.md` scope and non-goals.
   - Implement code and all required unit/edge-case tests.
4. **Verify**: Run `composer check` locally (`php -l`, PHPStan max, PER-CS check, PHPUnit). Fix all warnings/errors before pushing.
5. **Open PR**: Push branch, open a Pull Request targeting `main` with `Closes #<id>` and a summary of verification output. Switch issue label to `status/in-review`.
6. **Wait for CI**: Confirm `.github/workflows/ci.yml` passes on `itsup-runner-1` (and GitHub Actions if mirrored).

## 4. AI Code Review, Pushback & Stop Conditions
- **Independent Review**: PRs are reviewed by `@ai-reviewer` using a strict severity rubric (`Critical`, `High`, `Medium`, `Low`, `Nitpick`). Only `Critical`, `High`, and `Medium` findings may block approval (`REQUEST_CHANGES`).
- **No Blind Nitpick Churn**: Coding agents MUST NOT churn code for `Low` or `Nitpick` items, and SHOULD push back with concrete technical counter-arguments on the PR when a requested change is unnecessary or out of scope.
- **Hard Stop / Human Escalation**: Review loops are capped at **3 rounds max** (or stop immediately on a disputed finding deadlock or scope/contract conflict). On escalation, the issue is labeled `status/blocked` + `human/decision` and handed to a human developer.

## 5. Merge Policy
- **Default (Human Merge)**: All PRs wait in `status/in-review` for human review and squash-merge.
- **Opt-In Auto-Merge (`agent/auto-merge`)**: Only allowed for explicitly tagged low-risk tasks (e.g., docs, pure test additions, formatting, non-security chores) AFTER Forgejo Actions CI is green and `@ai-reviewer` posts `APPROVED`.
- **Never Auto-Merge**: Any `kind/contract` issue, security/auth/RBAC code (`phramecms/user`), or anything tagged `human/decision`.

## 6. Standardized `composer.json` Scripts & CI Gates
Every PHP module repository MUST define these exact Composer scripts once scaffolded:
- `composer lint` — PHP syntax check across `src/` and `tests/`
- `composer stan` — PHPStan max level (`treatPhpDocTypesAsCertain: false`, `reportUnmatchedIgnoredErrors: true`, plus `spaze/phpstan-disallowed-calls` banning dangerous/weak calls like `eval`, `exec`, `shell_exec`, `unserialize`, `md5`, `sha1`, `rand`, `extract`, `var_dump`)
- `composer cs:check` / `composer cs:fix` — PER-CS + strict PHP-CS-Fixer rules (`declare_strict_types`, `strict_comparison`, `strict_param`, `no_unused_imports`)
- `composer test` — PHPUnit test suite (must pass with zero external DB services)
- `composer check` — runs `@lint`, `@stan`, `@cs:check`, and `@test`

In addition, `.github/workflows/ci.yml` automatically enforces across all repositories:
- **`secrets` job (directly on `ubuntu-latest`)**: runs **Gitleaks** secret scanning on every push and PR
- **`check` job (inside `git.itsup.dk/phramecms/ci-php:8.5`)**: uses the pre-baked container image (maintained in `PhrameCMS/.github` with PHP 8.5, PCOV, PDO drivers, Composer 2, and Node 24) and runs **`composer audit`** dependency vulnerability checking, `composer check`, and **Infection Mutation Testing** (`pcov`, min MSI 70%) whenever `infection.json.dist` and `src/*.php` exist (**differential (`--git-diff-lines`) on PRs** for fast feedback, and the **full suite on merge (`push` to `main`)**)
