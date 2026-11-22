---
name: phrame-work-issue
description: >-
  End-to-end runbook for implementing a single PhrameCMS Forgejo issue on a feature branch,
  verifying with composer check and Forgejo Actions CI, running an independent AI Reviewer
  subagent audit on the PR diff, posting the review on Forgejo, and respecting the human-merge
  vs agent/auto-merge policy. Use whenever the user asks to pick up, work on, or implement a
  PhrameCMS Forgejo issue (e.g., "work on PhrameCMS/core#1").
---

# PhrameCMS Single-Issue Implementation & AI Review Workflow

Follow this exact runbook when working on a Forgejo issue `PhrameCMS/<repo>#<number>`.

## 1. Pre-Flight & Dependency Gate
1. Fetch the issue via Forgejo MCP (`get_issue`) and its blockers (`list_issue_dependencies`).
2. Verify:
   - The issue is **open**, labeled `status/ready`, and does **not** carry `human/decision`.
   - Every blocking dependency is **closed**. If any blocker is still open, stop and report the exact blocker(s) to the user.
3. Read `/home/tommy/Projects/PhrameCMS/<repo>/AGENTS.md` and `/home/tommy/Projects/PhrameCMS/cms/docs/agentic-workflow.md`.

## 2. Claim & Branch
1. Claim the issue on Forgejo:
   - Replace `status/ready` with `status/in-progress` (keeping all other labels intact).
   - Post a short claim comment (`create_issue_comment`) naming the branch to be created.
2. In `/home/tommy/Projects/PhrameCMS/<repo>`:
   - Sync `main`: `git fetch origin && git checkout main && git pull --ff-only origin main`.
   - Create a branch: `git checkout -b <type>/issue-<number>-<short-slug>` (e.g. `feat/issue-3-di-container`).

## 3. Implement & Verify Locally
1. Implement strictly within the issue's **Public Contracts & Interfaces** and **Explicitly Out of Scope** boundaries.
2. Write every test listed under **Required Tests & Edge Cases** (must pass without external DB servers).
3. Run the repo verification command (`composer check`, or `composer validate --strict` + lint/stan/cs/phpunit) until it passes with **zero** errors or warnings.

## 4. Push, Open PR & Confirm CI
1. Commit with Conventional Commits and push: `git push -u origin <branch>`.
2. Open a Pull Request via Forgejo MCP (`create_pull_request`) targeting `main` whose body includes `Closes #<number>` and a concise summary of local verification results.
3. Check Forgejo Actions CI (`list_action_runs` for the PR head SHA). If CI fails, fix on the branch, re-run `composer check`, push, and wait until CI is `success`.

## 5. Independent AI Code Review
Spawn a **fresh, read-only Reviewer subagent** (`invoke_subagent` with `TypeName: "research"`, `Role: "AI Code Reviewer"`) so it evaluates the change without author bias. Give it:
- The full issue specification (`PhrameCMS/<repo>#<number>`)
- The path to `<repo>/AGENTS.md`
- The exact diff command (`git -C /home/tommy/Projects/PhrameCMS/<repo> diff origin/main...HEAD`)

Require the Reviewer subagent to return:
- **Verdict**: `APPROVED` or `CHANGES_REQUESTED`
- **Checklist verification**: acceptance criteria, out-of-scope compliance, `AGENTS.md` boundaries, PHP 8.5 strict typing, security/RBAC/input-validation invariants, and test coverage
- **Findings**: concrete file/line items split into `Blocking` vs `Non-blocking`

If the verdict is `CHANGES_REQUESTED`:
- Fix all blocking findings, re-run `composer check`, push, wait for green CI, and re-run the Reviewer subagent until `APPROVED`.

## 6. Post Review & Finalize Hand-Off
1. Post the Reviewer's final verdict and summary on the Forgejo PR:
   - **If a dedicated `forgejo-reviewer` MCP server is available**: call `forgejo-reviewer` -> `create_pr_review` with `event: "APPROVED"` (or `"REQUEST_CHANGES"`).
   - **Otherwise (single `forgejo-coder` MCP server)**: call `forgejo-coder` -> `create_pr_review` with `event: "COMMENT"` (Forgejo disallows self-approval when PR author and reviewer share an account) formatted with a `### AI Reviewer — Verdict: APPROVED` header, plus inline file comments if relevant.
2. Update the issue label from `status/in-progress` to `status/in-review`.
3. **Merge Policy**:
   - **Default (Human Merge)**: STOP and report the PR URL, CI status, and Reviewer summary to the user.
   - **Opt-In Auto-Merge**: ONLY if the issue carries `agent/auto-merge` (and is NOT `kind/contract`, security/auth code, or `human/decision`), AND Forgejo Actions CI is `success`, AND Reviewer verdict is `APPROVED`, squash-merge the PR via `merge_pull_request` (`Do: "squash"`), delete the remote branch, and report the merged PR URL.
