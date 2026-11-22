#!/usr/bin/env python3
"""Post a Pull Request review to Forgejo strictly as the `ai-reviewer` user.

Security invariants:
1. Only reads the `forgejo-reviewer` token in-process (never prints or exports it).
2. Verifies via `GET /api/v1/user` that the token belongs to `ai-reviewer` before
   any write; aborts immediately if it resolves to any other account (e.g. `tommy`).
3. Only ever POSTs to `/api/v1/repos/PhrameCMS/<repo>/pulls/<pr>/reviews` with
   strictly validated arguments — cannot be used for merges, pushes, or repo writes.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

ORG = "PhrameCMS"
EXPECTED_LOGIN = "ai-reviewer"
DEFAULT_CONFIG_PATH = Path("/home/tommy/Projects/kinetistack.io/.reviewer/mcp_config.json")
ALLOWED_EVENTS = {"APPROVED", "REQUEST_CHANGES", "COMMENT"}
REPO_RE = re.compile(r"^[a-z0-9][a-z0-9-]*$")


def load_reviewer_credentials() -> tuple[str, str]:
    config_path = Path(
        os.environ.get("PHRAME_REVIEWER_MCP_CONFIG", str(DEFAULT_CONFIG_PATH))
    )
    if not config_path.is_file():
        raise RuntimeError(
            f"Reviewer MCP config not found at {config_path}. "
            "Set PHRAME_REVIEWER_MCP_CONFIG to a valid mcp_config.json."
        )

    data = json.loads(config_path.read_text(encoding="utf-8"))
    server = data.get("mcpServers", {}).get("forgejo-reviewer")
    if not isinstance(server, dict):
        raise RuntimeError(
            f"Missing `mcpServers.forgejo-reviewer` entry in {config_path}."
        )

    env = server.get("env", {})
    token = env.get("FORGEJO_TOKEN")
    base_url = env.get("FORGEJO_URL")
    if not isinstance(token, str) or not token.strip():
        raise RuntimeError("Missing `FORGEJO_TOKEN` in forgejo-reviewer config.")
    if not isinstance(base_url, str) or not base_url.startswith("https://"):
        raise RuntimeError("Missing or non-HTTPS `FORGEJO_URL` in forgejo-reviewer config.")

    return base_url.rstrip("/"), token.strip()


def api_request(
    base_url: str,
    token: str,
    method: str,
    path: str,
    payload: dict[str, Any] | None = None,
) -> dict[str, Any]:
    url = f"{base_url}{path}"
    body_bytes = json.dumps(payload).encode("utf-8") if payload is not None else None
    req = urllib.request.Request(
        url,
        data=body_bytes,
        method=method,
        headers={
            "Authorization": f"token {token}",
            "Accept": "application/json",
            "Content-Type": "application/json",
            "User-Agent": "PhrameCMS-AI-Reviewer/1.0",
        },
    )
    try:
        with urllib.request.urlopen(req, timeout=20) as resp:
            raw = resp.read().decode("utf-8")
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as exc:
        err_body = exc.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"Forgejo API HTTP {exc.code} on {method} {path}: {err_body}") from None
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Forgejo API network error on {method} {path}: {exc.reason}") from None


def verify_reviewer_identity(base_url: str, token: str) -> dict[str, Any]:
    user = api_request(base_url, token, "GET", "/api/v1/user")
    login = user.get("login")
    if login != EXPECTED_LOGIN:
        raise RuntimeError(
            f"IDENTITY MISMATCH: refusing to continue because token authenticated as "
            f"`{login}` instead of `{EXPECTED_LOGIN}`."
        )
    return user


def main() -> int:
    parser = argparse.ArgumentParser(
        description="Post a PR review to PhrameCMS Forgejo strictly as `ai-reviewer`."
    )
    parser.add_argument(
        "--verify-identity",
        action="store_true",
        help="Verify token resolves to `ai-reviewer` and can read PhrameCMS/core, then exit.",
    )
    parser.add_argument("--repo", help="Repository name under PhrameCMS (e.g. core)")
    parser.add_argument("--pr", type=int, help="Pull request number (positive integer)")
    parser.add_argument(
        "--event",
        choices=sorted(ALLOWED_EVENTS),
        help="Forgejo review event: APPROVED, REQUEST_CHANGES, or COMMENT",
    )
    parser.add_argument("--body", help="Review body markdown text")
    parser.add_argument("--body-file", help="Path to markdown file containing review body")
    parser.add_argument("--commit-id", help="Optional PR head commit SHA")
    parser.add_argument(
        "--comments-file",
        help="Optional JSON file containing inline review comments array",
    )
    args = parser.parse_args()

    try:
        base_url, token = load_reviewer_credentials()
        user = verify_reviewer_identity(base_url, token)

        if args.verify_identity:
            repo_check = api_request(base_url, token, "GET", f"/api/v1/repos/{ORG}/core")
            perms = repo_check.get("permissions", {})
            print(
                json.dumps(
                    {
                        "ok": True,
                        "login": user.get("login"),
                        "full_name": user.get("full_name"),
                        "org_repo_access": repo_check.get("full_name"),
                        "permissions": perms,
                    },
                    indent=2,
                )
            )
            return 0

        if not args.repo or not REPO_RE.match(args.repo):
            raise RuntimeError("Invalid or missing --repo (must match ^[a-z0-9][a-z0-9-]*$).")
        if not args.pr or args.pr < 1:
            raise RuntimeError("Invalid or missing --pr (must be a positive integer).")
        if not args.event or args.event not in ALLOWED_EVENTS:
            raise RuntimeError(f"Invalid or missing --event (must be one of {sorted(ALLOWED_EVENTS)}).")

        if args.body_file:
            body = Path(args.body_file).read_text(encoding="utf-8")
        elif args.body is not None:
            body = args.body
        else:
            body = sys.stdin.read()

        if not body.strip():
            raise RuntimeError("Review body cannot be empty.")

        payload: dict[str, Any] = {
            "event": args.event,
            "body": body,
        }
        if args.commit_id:
            payload["commit_id"] = args.commit_id
        if args.comments_file:
            comments = json.loads(Path(args.comments_file).read_text(encoding="utf-8"))
            if not isinstance(comments, list):
                raise RuntimeError("--comments-file must contain a JSON array.")
            payload["comments"] = comments

        result = api_request(
            base_url,
            token,
            "POST",
            f"/api/v1/repos/{ORG}/{args.repo}/pulls/{args.pr}/reviews",
            payload,
        )
        print(
            json.dumps(
                {
                    "ok": True,
                    "reviewer": EXPECTED_LOGIN,
                    "repo": f"{ORG}/{args.repo}",
                    "pr": args.pr,
                    "review_id": result.get("id"),
                    "state": result.get("state"),
                    "html_url": result.get("html_url"),
                },
                indent=2,
            )
        )
        return 0
    except Exception as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
