# Lessons Learned & Agent Rules

## Git & Workflow Automation

### Automatic PR Merging When All Quality Gates Are Green
- **Lesson**: Do not ask the user for permission to merge a pull request after quality gates pass. When tests, linting, builds, and CI gates are green, automatically merge the pull request into `main` and pull the latest changes before reporting completion or proceeding to the next task.
- **Rule**: Once a PR is created and verified green, immediately execute `gh pr merge <PR_NUMBER> --merge`, checkout `main`, pull `origin/main`, and proceed. Do not prompt the user with "let me know if you would like me to merge PR #...".

## Quality Assurance & E2E Testing

### Exhaustive Interactive Control Verification in E2E
- **Lesson**: High-level workflow tests and happy paths are insufficient if individual secondary toggles, collapse/expand controls, and utility buttons from prototype conversions are left untested and unwired (e.g., `#aiStartToggle` Hide/Show button on `add-news`).
- **Rule**: Every interactive button, toggle, and disclosure trigger in prototype conversions must have:
  1. A verified working handler (via Alpine or component JS).
  2. An explicit E2E assertion verifying both open/closed or active/inactive states upon user click.
  3. Pre-flight verification audits checking all prototype interactive elements before declaring milestones complete.

## Documentation & Audit Hygiene

### Date All Audit Reports & Verify Date Scope
- **Lesson**: Leaving audit files undated (`docs/audit-remaining-todo.md`, `docs/security-audit-report.md`, or undated artifact `audit-report.md`) causes future coding agents to confuse historical backlogs with recent audits.
- **Rule**:
  1. Every audit report must live under `docs/audits/` with a `YYYY-MM-DD-` filename prefix (e.g., `docs/audits/2026-11-29-architecture-security-refactor-audit.md`) matching `docs/superpowers/plans/YYYY-MM-DD-<feature>.md`.
  2. Every audit report must declare `**Audit Date:** YYYY-MM-DD` (and `**Status:**` / PR links when remediated) at the top of the document.
  3. Before referencing or executing tasks from any audit report, check its `**Audit Date:**` header and confirm it matches the user's intended audit/timeframe.
