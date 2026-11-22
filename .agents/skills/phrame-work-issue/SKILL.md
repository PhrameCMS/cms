---
name: phrame-work-issue
description: >-
  End-to-end runbook for implementing a single PhrameCMS Forgejo issue on a feature branch,
  verifying with composer check and Forgejo Actions CI, running an independent AI Reviewer
  subagent audit on the PR diff, posting the review on Forgejo strictly as @ai-reviewer,
  and respecting the human-merge vs agent/auto-merge policy. Use whenever the user asks to
  pick up, work on, or implement a PhrameCMS Forgejo issue (e.g., "work on PhrameCMS/core#1").
---

# PhrameCMS Single-Issue Implementation & AI Review Workflow

Follow this exact runbook when working on a Forgejo issue `PhrameCMS/<repo>#<number>`.

## Identity Separation Rules (Non-Negotiable)
1. **Coder actions** (issue claims, labels, opening PRs, pushing branches, opt-in auto-merge) MUST use `forgejo-coder` MCP and Git SSH. NEVER touch or read the AI Reviewer token for any coder action.
2. **PR Reviews** MUST ONLY be posted via [`scripts/post-ai-review.py`](./scripts/post-ai-review.py), which authenticates strictly as `@ai-reviewer` and aborts if the token resolves to any other user.
3. **NEVER fall back to `forgejo-coder`** (`create_pr_review` or `create_issue_comment`) to post a code review. If `post-ai-review.py` fails, stop and report the error to the user.
4. **Reviewer subagent isolation**: Always launch the AI Reviewer with **no MCP tools** (`research` subagent or `define_subagent` with `EnableMCPTools: false, EnableWriteTools: false`) so it is physically incapable of using `forgejo-coder`.

---

## 1. Pre-Flight & Dependency Gate
1. Fetch the issue via `forgejo-coder:get_issue` and its blockers via `forgejo-coder:list_issue_dependencies`.
2. Verify:
   - The issue is **open**, labeled `status/ready`, and does **not** carry `human/decision`.
   - Every blocking dependency is **closed**. If any blocker is still open, stop and report the exact blocker(s) to the user.
3. Read `/home/tommy/Projects/PhrameCMS/<repo>/AGENTS.md` and `/home/tommy/Projects/PhrameCMS/cms/docs/agentic-workflow.md`.

## 2. Claim & Branch
1. Claim the issue on Forgejo (`forgejo-coder`):
   - Replace `status/ready` with `status/in-progress` (keeping all other labels intact).
   - Post a short claim comment (`create_issue_comment`) naming the feature branch.
2. In `/home/tommy/Projects/PhrameCMS/<repo>`:
   - Sync `main`: `git fetch origin && git checkout main && git pull --ff-only origin main`.
   - Create a branch: `git checkout -b <type>/issue-<number>-<short-slug>` (e.g. `feat/issue-3-di-container`).

## 3. Implement & Verify Locally
1. Implement strictly within the issue's **Public Contracts & Interfaces** and **Explicitly Out of Scope** boundaries.
2. Write every test listed under **Required Tests & Edge Cases** (must pass with zero external DB servers).
3. Run `composer check` until it exits 0 with zero errors or warnings.

## 4. Push, Open PR & Confirm CI
1. Commit with Conventional Commits and push: `git push -u origin <branch>`.
2. Open a Pull Request via `forgejo-coder:create_pull_request` targeting `main` with `Closes #<number>` and a concise summary of local verification results.
3. Verify Forgejo Actions CI (`forgejo-coder:list_action_runs` for the PR head SHA) reaches `success`. If CI fails, fix on the branch, re-run `composer check`, push, and wait for green CI.

## 5. Independent AI Code Review (Strict Severity Rubric)
Spawn a **fresh, read-only Reviewer subagent** (`invoke_subagent` with `TypeName: "research"`, `Role: "AI Code Reviewer"`) — which has no write tools and no MCP tools — and provide:
- The full issue specification (`PhrameCMS/<repo>#<number>`)
- The path to `/home/tommy/Projects/PhrameCMS/<repo>/AGENTS.md`
- The diff to inspect (`git -C /home/tommy/Projects/PhrameCMS/<repo> diff origin/main...HEAD`)

Require the Reviewer to apply the **Strict Severity Rubric (Anti-Inflation Rules)** — never grade on a curve or promote Medium/Low/Nitpick items into Critical/High:
- **Critical**: Exploitable auth/RBAC bypass, SQL/command/path injection, leaked secrets/tokens, guaranteed data loss/corruption, unhandled fatal crash on primary path.
- **High**: Violated acceptance criteria or broken public contract, non-idempotent retry side-effects, PHPStan/type bug causing runtime `TypeError`, broken module boundary (`AGENTS.md` violation).
- **Medium**: Missing edge-case test coverage (when happy path works), incomplete validation constraint, suboptimal query/error code.
- **Low**: Minor DRY/naming/PHPDoc cleanup or redundant defensive checks.
- **Nitpick**: Pure style preference.

Require the Reviewer to return:
- **Verdict**: `APPROVED` (0 Critical, 0 High, 0 Medium) or `REQUEST_CHANGES` (any Critical, High, or Medium finding)
- **Prioritized Summary Table** + concrete `file:line` findings

### Remediation Loop
- If the Reviewer returns `REQUEST_CHANGES`:
  1. Post the `REQUEST_CHANGES` review on the Forgejo PR via `scripts/post-ai-review.py` (so the audit trail is preserved).
  2. Fix all Critical, High, and Medium findings on the branch, re-run `composer check`, push, and confirm CI is green.
  3. Spawn a fresh Reviewer subagent to re-audit the updated diff until `APPROVED`.

## 6. Post Final Review as `@ai-reviewer` & Finalize Hand-Off
1. Post the final `APPROVED` review strictly via the helper script (NEVER via `forgejo-coder`):
   ```bash
   python3 /home/tommy/Projects/PhrameCMS/.agents/skills/phrame-work-issue/scripts/post-ai-review.py \
     --repo "<repo>" \
     --pr "<pr_number>" \
     --event APPROVED \
     --commit-id "<head_sha>" \
     --body-file "<review_markdown_file>"
   ```
2. Update the issue label via `forgejo-coder` from `status/in-progress` to `status/in-review`.
3. **Merge Policy**:
   - **Default (Human Merge)**: STOP and report the PR URL, CI run status, and `@ai-reviewer` review URL to the user.
   - **Opt-In Auto-Merge**: ONLY if the issue carries `agent/auto-merge` (and is NOT `kind/contract`, `phramecms/user` security/auth code, or `human/decision`), AND Forgejo Actions CI is `success`, AND `@ai-reviewer` posted `APPROVED`, squash-merge via `forgejo-coder:merge_pull_request` (`Do: "squash"`), delete the remote branch, and report the merged PR URL.
