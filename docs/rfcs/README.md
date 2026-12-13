# PhrameCMS — RFC Process & Index

This directory (`docs/rfcs/`) contains **Requests for Comments (RFCs)** and major **Architecture Decision Records (ADRs)** for cross-repository changes in PhrameCMS.

> Because `phramecms/cms` is a Composer metapackage (`"type": "metapackage"`), nothing in `docs/` is ever installed into downstream projects' `vendor/` directories.

---

## 1. When to Write an RFC vs. an Issue

- **Write an RFC** when proposing:
  - A new official `phramecms/*` module intended to be bundled in `phramecms/cms`.
  - Cross-repository architectural changes or shared contracts spanning multiple official packages.
  - Major security, governance, or lifecycle model changes.
- **Use a GitHub Issue** for single-repository features, bug fixes, refactors, or incremental improvements.
- **Third-party modules** do **not** need an RFC — follow the [Custom Module Extension Specification](../custom-modules.md) and publish directly to Packagist.

### Pre-RFC Brainstorming in Discussions

Before investing time in a full numbered RFC specification, start a lightweight **Pre-RFC** thread in [PhrameCMS Discussions](https://github.com/orgs/PhrameCMS/discussions) (under **Ideas**):

1. Share the problem statement, motivation, and high-level direction to gather early community feedback and check alignment with maintainers.
2. Once the direction has consensus, promote it to a formal RFC Pull Request (`docs/rfcs/NNN-kebab-case-slug.md`) in `PhrameCMS/cms` for line-by-line contract review and permanent ADR retention.
3. Link the Pre-RFC discussion thread from the RFC header (and optionally share the open RFC PR back in Discussions to invite wider review).

---

## 2. File Naming & Required Header

Name new RFC files sequentially with a zero-padded 3-digit prefix:

```text
docs/rfcs/NNN-kebab-case-slug.md
```

Every RFC must start with a metadata block directly under its `#` title:

```markdown
- **Status**: Proposed | Accepted | Implemented | Superseded | Rejected | Withdrawn
- **Target Package(s)**: `phramecms/<name>`
- **Discussion**: (optional — link to the Pre-RFC thread in [PhrameCMS Discussions](https://github.com/orgs/PhrameCMS/discussions))
- **Tracking Issue**: [`PhrameCMS/cms#<id>`](https://github.com/PhrameCMS/cms/issues/<id>)
- **Implemented In**: (add once `Implemented` — link to the shipped package/docs)
- **Superseded By**: (add if `Superseded` — link to the replacement RFC)
```

---

## 3. Lifecycle Statuses

| Status | Meaning |
| :--- | :--- |
| **`Proposed`** | Drafted and open for design review via PR in `PhrameCMS/cms`. |
| **`Accepted`** | Design agreed upon by maintainers; ready for implementation across target repositories. |
| **`Implemented`** | Feature or module has shipped (and, if official, been bundled in `cms/composer.json`). Frozen as a historical design record. |
| **`Superseded`** | Replaced by a newer RFC (must link to the replacement in `Superseded By`). |
| **`Rejected`** | Reviewed and declined; preserved so future contributors understand why. |
| **`Withdrawn`** | Retracted by the author before acceptance. |

---

## 4. Retention & Closure Rules

1. **Never delete RFCs**: Once merged, RFCs stay in `docs/rfcs/` permanently as a historical record explaining *why* architectural decisions were made.
2. **Mark `Implemented` when shipping**: The final integration PR that completes an RFC (for example, bundling a new official module into `cms/composer.json`) **must**:
   - Change the RFC's `Status` from `Proposed`/`Accepted` to `Implemented`.
   - Add an `Implemented In` link pointing to the shipped module's repository and living documentation.
   - Add a short banner at the top of the RFC noting that it is now a historical record and that the module's own docs/code are the authoritative source of truth.
   - Update the [RFC Index](#5-rfc-index) table below.
3. **Live code overrides historical RFCs**: Once an RFC is marked `Implemented`, neither human contributors nor AI agents should treat its pre-implementation signatures or wave checklists as overriding the live codebase or module documentation.

---

## 5. RFC Index

| RFC | Title | Status | Target Package(s) | Tracking Issue |
| :---: | :--- | :---: | :--- | :--- |
| **001** | [Standalone Media & Asset Management Module](001-media-assets.md) | `Proposed` | `phramecms/media` | [`PhrameCMS/cms#17`](https://github.com/PhrameCMS/cms/issues/17) |
| **002** | [Declarative Starter Schema Recipes](002-starter-recipes.md) | `Proposed` | `phramecms/recipes` | [`PhrameCMS/cms#18`](https://github.com/PhrameCMS/cms/issues/18) |
| **003** | [Shared Theming & View Layer](003-shared-theming-and-view-layer.md) | `Implemented` | `phramecms/theme`, `phramecms/admin`, `phramecms/cms`, `phramecms/skeleton` | [`PhrameCMS/cms#12`](https://github.com/PhrameCMS/cms/issues/12) |
| **004** | [Interactive Form Engine](004-interactive-form-engine.md) | `Implemented` | `phramecms/form`, `phramecms/admin`, `phramecms/cms`, `phramecms/skeleton` | [`PhrameCMS/cms#15`](https://github.com/PhrameCMS/cms/issues/15) |
| **005** | [Structured Operational Logging & Diagnostics](005-logging.md) | `Implemented` | `phramecms/core`, `phramecms/logging`, `phramecms/cms`, `phramecms/skeleton` | [`PhrameCMS/cms#27`](https://github.com/PhrameCMS/cms/issues/27) |
