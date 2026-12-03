# PhrameCMS — RFC 002: Declarative Starter Schema Recipes (`phramecms/recipes`)

- **Status**: Proposed
- **Target Package(s)**: `phramecms/recipes` (`PhrameCms\Recipes\`), plus integration in `phramecms/skeleton` and `phramecms/cms`
- **Tracking Issue**: [`PhrameCMS/cms#14`](https://git.itsup.dk/PhrameCMS/cms/issues/14)
- **Upstream Prerequisites**: [`PhrameCMS/entity#34`](https://git.itsup.dk/PhrameCMS/entity/issues/34) (`schema.apply` — merged), [`PhrameCMS/database#16`](https://git.itsup.dk/PhrameCMS/database/issues/16) (`ConnectionInterface::afterCommit()` — merged), [`PhrameCMS/user#27`](https://git.itsup.dk/PhrameCMS/user/issues/27) (`AuthenticatedActor::anonymous()`, `role_anonymous` — merged), [`PhrameCMS/entity#35`](https://git.itsup.dk/PhrameCMS/entity/issues/35) (`entity.upsert` / `entity.batch_create` — prerequisite for idempotent `--with-seed` application)

This RFC specifies the manifest format, Draft 2020-12 JSON Schema, Composer & project-local discovery contract, execution and conflict semantics, RBAC security invariants, CLI/MCP UX, and implementation wave plan for **Declarative Starter Schema Recipes** in PhrameCMS via a dedicated module and starter pack, **`phramecms/recipes`**.

---

## 1. Goals & Non-Goals

### 1.1 Why Apply-Once Declarative Recipes (vs. Rigid Install Profiles)

Every new PhrameCMS project or AI session currently has to scaffold recurring content models (`taxonomy.category`, `content.article`, `content.page`, `docs.page`, `catalog.product`) field-by-field before writing a single record. Traditional CMS "install profiles" solve bootstrapping by locking a site into a monolithic profile selected once at install time — preventing sites from combining multiple domain starters (e.g., `blog` + `docs`) or evolving their schemas independently afterward.

Inspired by **Drupal Recipes**, PhrameCMS Recipes are **declarative, composable, apply-once configuration packages** layered directly onto PhrameCMS's existing primitives (`schema.apply`, `config/sync/` JSON, `ConfigManager`, `OperationBus`, and `EntityRepositoryInterface`):

1. **Composable, not mutually exclusive**: A project can apply `blog`, then later apply `docs` or a custom internal recipe — or compose a meta-recipe whose `requires.recipes` DAG pulls in shared base recipes automatically.
2. **Apply-once with zero ongoing runtime state**: Recipes do **not** register themselves as "installed modules" or own database tables/schema state after application. Once `recipe.apply` commits, the resulting entity types, bundles, fields, config objects, roles, and optional seed records belong entirely to the project's active configuration (`config/sync/`) and database. Site owners and AI agents can freely rename labels, add fields, adjust permissions, or delete bundles without fighting a recipe's runtime lifecycle.
3. **1-to-1 alignment with `schema.apply` (`PhrameCMS/entity#34`)**: A recipe's `schema` section uses the exact declarative JSON structure accepted by `SchemaApplyOperation`, eliminating impedance mismatch between ad-hoc AI schema authoring and reusable starter packs.
4. **Safe, auditable, previewable automation**: Because recipe application runs through `OperationBus` (`recipe.apply`), every execution inherits JSON Schema validation, deny-by-default RBAC enforcement, `dry_run: true` diff previews, idempotency keys, immutable `AuditRecord` logging, and single-snapshot rollback via `config.rollback`.

### 1.2 Goals

- **Canonical `recipe.json` format** validated by a strict JSON Schema Draft 2020-12 specification supporting metadata, dependency DAGs (`requires.modules`, `requires.recipes`), `schema` (`schema.apply`), canonical `config/*.json` objects, opt-in additive `roles` grants, and opt-in idempotent `seed_entities`.
- **Dual discovery & distribution**: Reusable Composer packages declaring `extra.phramecms.recipes` (discovered from `vendor/composer/installed.json`, mirroring `App\ModuleDiscovery`) plus project-local overrides under `recipes/<name>/recipe.json`.
- **Official starter pack (`phramecms/recipes`)** shipping three production-ready starter recipes: **`blog`**, **`docs`**, and **`headless-catalog`**.
- **Strict idempotency & atomic safety**: Identical re-runs are zero-snapshot no-ops; incompatible pre-existing field storage `type` or `cardinality` conflicts fail atomically (`SchemaConflictException`) with zero partial writes; live execution wraps schema + config + roles + seeds in a single `ConfigSnapshot` and database transaction.
- **Zero privilege escalation**: `recipe.apply` requires `schema.modify` + `config.import` upfront and dynamically asserts `role.admin` and per-bundle `entity.<type>.<bundle>.{create,update,publish,transition}` permissions whenever `include_roles` or `include_seed` is enabled.

### 1.3 Non-Goals

- **Zero PHP source code in `phramecms/cms`**: `phramecms/cms` remains a pure Composer metapackage (`"type": "metapackage"`). All runtime PHP code and bundled starter recipe JSON files live in `PhrameCMS/recipes` (with minimal optional bootstrap/directory wiring in `PhrameCMS/skeleton`).
- **No recipe "uninstall" or destructive rollback**: Because recipes maintain no ongoing installed-state registry, there is no `recipe.uninstall` operation. Reverting configuration/schema changes uses existing `config.rollback` with the `snapshot_id` returned by `recipe.apply`.
- **No remote marketplace or URL fetching at runtime**: `recipe.apply` never downloads recipes from HTTP/HTTPS URLs or arbitrary filesystem paths. Distribution is strictly via Composer packages (`vendor/`) or Git-tracked project-local `recipes/`.
- **No executable PHP hooks or imperative migrations inside recipes**: Recipes are purely declarative JSON. Behavior that requires custom PHP code belongs in a `ModuleInterface` package ([Custom Module Extension Specification](../custom-modules.md)).

---

## 2. Canonical `recipe.json` Format, JSON Schema & Composition

### 2.1 Recipe Directory Layout

Each recipe is a self-contained directory containing a required `recipe.json` manifest and an optional flat `config/` subdirectory holding canonical PhrameCMS configuration files (matching `FileConfigStorage` naming):

```text
recipes/
└── blog/
    ├── recipe.json                # Required manifest (Draft 2020-12 validated)
    └── config/                    # Optional flat directory of canonical config objects
        └── admin.settings.json    # Filename stem must match ConfigNameValidator
```

Rules for `config/*.json` files:
- Every file inside `<recipe-dir>/config/` MUST be a regular file (never a symlink escaping the recipe root) with a `.json` suffix whose stem passes `PhrameCms\Config\ConfigNameValidator::assertValid()` (`^[a-z0-9_]+(\.[a-z0-9_]+)+$`).
- Subdirectories inside `config/` are ignored/rejected (flat namespace matching `FileConfigStorage`).
- A recipe MAY declare non-schema config objects inline under `recipe.json`'s `config` object OR as files under `config/*.json` (or both), **provided no config key is declared twice** across `schema`, inline `config`, and `config/*.json`. Declaring a `entity.type.*`, `bundle.*`, `field.storage.*`, or `field.instance.*` key in `config` that collides with an entry generated from `schema` fails validation cleanly before any write.

### 2.2 Canonical `recipe.json` JSON Schema (Draft 2020-12)

The `schema` property in `recipe.json` aligns **1-to-1** with the merged `PhrameCms\Entity\Operation\SchemaApplyOperation` (`PhrameCMS/entity#34`) input schema:
- Machine names follow `EntityOperationSchemas::MACHINE_NAME_PATTERN` (`^[a-z][a-z0-9_]*$`).
- `bundles[].default_state` matches `WorkflowState::values()` (`draft`, `in_review`, `published`, `archived`).
- `bundles[].label_template` enforces `BundleDefinition::MAX_LABEL_TEMPLATE_LENGTH` (`255`).
- `fields[].cardinality` enforces `FieldStorageDefinition::UNLIMITED_CARDINALITY` (`-1`, `1`, or `> 1`; `0` is disallowed).
- `fields[].type` accepts any of the 12 built-in field types (`string`, `text`, `integer`, `float`, `boolean`, `datetime`, `json`, `slug`, `url`, `email`, `color`, `entity_reference`) or any custom `FieldTypeInterface` registered by a required module.
- `fields[].instances[]` matches `SchemaApplyOperation`'s exact property set (`bundle`, `label`, `description`, `required`, `default_value`, `constraints`, `api_visible`, `additionalProperties: false`).

> **`FieldInstanceDefinition::$weight` Alignment Note**: Merged `SchemaApplyOperation` (`PhrameCMS/entity#34`) preserves an existing instance's `$weight` (defaulting to `0` on new instances) and sets `additionalProperties: false` on `fields[].instances[]` without a `weight` input property yet. Accordingly, RFC 002 omits `weight` from the v1 `recipe.json` `schema` block so every recipe's `schema` object is 100% directly executable via `schema.apply` today. Adding optional integer `weight` to `SchemaApplyOperation` is tracked as an optional non-blocking enhancement in [Section 6](#6-implementation-wave-plan).
>
> **`JsonSchemaValidator` Subset Note**: `PhrameCms\Core\Schema\JsonSchemaValidator` implements a lightweight Draft 2020-12 subset (`type`, `required`, `properties`, `additionalProperties`, `enum`, `const`, `allOf`, `if`/`then`/`else`, `minLength`, `maxLength`, `pattern`, `minimum`, `maximum`, `items`, `minItems`, `maxItems`). While `recipe.list` and `recipe.apply` `OperationMetadata` schemas stay strictly within that subset, the canonical `recipe.v1.schema.json` document below uses `$ref`/`$defs`, `not`, `oneOf`, `uniqueItems`, `propertyNames`, and `format` for external tooling and IDE autocompletion. `RecipeManifestValidator` MUST dereference `$defs` (or validate structural rules directly) and explicitly enforce `not`, `oneOf`, `uniqueItems`, `propertyNames`, and `format` in PHP rather than relying on `JsonSchemaValidator` alone.

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://phramecms.dev/schemas/recipe.v1.schema.json",
  "title": "PhrameCMS Starter Recipe Manifest",
  "description": "Declarative, composable, apply-once PhrameCMS starter recipe manifest aligned with schema.apply (PhrameCMS/entity#34).",
  "type": "object",
  "required": ["name", "version", "description"],
  "properties": {
    "$schema": {
      "type": "string",
      "format": "uri",
      "description": "Optional URI reference to this JSON Schema."
    },
    "name": {
      "type": "string",
      "pattern": "^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$",
      "minLength": 2,
      "maxLength": 64,
      "description": "Canonical single-segment kebab-case recipe identifier (e.g. \"blog\", \"docs\", \"headless-catalog\")."
    },
    "version": {
      "type": "string",
      "pattern": "^(?:0|[1-9]\\d*)\\.(?:0|[1-9]\\d*)\\.(?:0|[1-9]\\d*)(?:-[0-9A-Za-z-]+(?:\\.[0-9A-Za-z-]+)*)?(?:\\+[0-9A-Za-z-]+(?:\\.[0-9A-Za-z-]+)*)?$",
      "description": "Semantic Version (SemVer 2.0.0) of the recipe."
    },
    "description": {
      "type": "string",
      "minLength": 1,
      "maxLength": 500,
      "description": "Human- and agent-readable summary of what this recipe scaffolds."
    },
    "tags": {
      "type": "array",
      "description": "Optional discovery tags for recipe.list filtering.",
      "items": {
        "type": "string",
        "pattern": "^[a-z0-9]+(?:-[a-z0-9]+)*$",
        "minLength": 1,
        "maxLength": 32
      },
      "uniqueItems": true
    },
    "requires": {
      "type": "object",
      "description": "Optional runtime module and parent recipe dependencies.",
      "properties": {
        "modules": {
          "type": "array",
          "description": "Booted PhrameCMS ModuleInterface::name() identifiers required before applying (e.g. \"phrame.entity\", \"phrame.user\").",
          "items": {
            "type": "string",
            "pattern": "^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+$"
          },
          "uniqueItems": true
        },
        "recipes": {
          "type": "array",
          "description": "Dependent recipe names resolved in topological order prior to this recipe.",
          "items": {
            "type": "string",
            "pattern": "^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$",
            "minLength": 2,
            "maxLength": 64
          },
          "uniqueItems": true
        }
      },
      "additionalProperties": false
    },
    "schema": {
      "$ref": "#/$defs/schemaApplyPayload"
    },
    "config": {
      "type": "object",
      "description": "Optional inline canonical configuration objects keyed by valid ConfigNameValidator names (merged with optional config/*.json files).",
      "propertyNames": {
        "pattern": "^[a-z0-9_]+(\\.[a-z0-9_]+)+$"
      },
      "additionalProperties": {
        "type": "object"
      }
    },
    "roles": {
      "type": "array",
      "description": "Optional additive RBAC permission grants (applied ONLY when include_roles: true / --with-roles).",
      "items": {
        "$ref": "#/$defs/roleGrant"
      }
    },
    "seed_entities": {
      "type": "array",
      "description": "Optional idempotent starter content records in dependency order (applied ONLY when include_seed: true / --with-seed).",
      "items": {
        "$ref": "#/$defs/seedEntity"
      }
    }
  },
  "additionalProperties": false,
  "$defs": {
    "machineName": {
      "type": "string",
      "pattern": "^[a-z][a-z0-9_]*$"
    },
    "workflowState": {
      "type": "string",
      "enum": ["draft", "in_review", "published", "archived"]
    },
    "schemaApplyPayload": {
      "type": "object",
      "description": "1-to-1 match with PhrameCms\\Entity\\Operation\\SchemaApplyOperation inputSchema.",
      "properties": {
        "entity_types": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["id", "label"],
            "properties": {
              "id": { "$ref": "#/$defs/machineName" },
              "label": { "type": "string", "minLength": 1 },
              "description": { "type": "string" },
              "revisionable": { "type": "boolean" },
              "translatable": { "type": "boolean" }
            },
            "additionalProperties": false
          }
        },
        "bundles": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["entity_type", "id", "label"],
            "properties": {
              "entity_type": { "$ref": "#/$defs/machineName" },
              "id": { "$ref": "#/$defs/machineName" },
              "label": { "type": "string", "minLength": 1 },
              "description": { "type": "string" },
              "default_state": { "$ref": "#/$defs/workflowState" },
              "label_template": {
                "type": ["string", "null"],
                "maxLength": 255
              }
            },
            "additionalProperties": false
          }
        },
        "fields": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["entity_type", "name", "type"],
            "properties": {
              "entity_type": { "$ref": "#/$defs/machineName" },
              "name": { "$ref": "#/$defs/machineName" },
              "type": { "type": "string", "minLength": 1 },
              "cardinality": {
                "type": "integer",
                "minimum": -1,
                "not": { "const": 0 }
              },
              "settings": { "type": "object" },
              "instances": {
                "type": "array",
                "items": {
                  "type": "object",
                  "required": ["bundle", "label"],
                  "properties": {
                    "bundle": { "$ref": "#/$defs/machineName" },
                    "label": { "type": "string", "minLength": 1 },
                    "description": { "type": "string" },
                    "required": { "type": "boolean" },
                    "default_value": {
                      "type": ["string", "integer", "number", "boolean", "array", "object", "null"]
                    },
                    "constraints": {
                      "type": "object",
                      "properties": {
                        "unique": { "type": "boolean" }
                      }
                    },
                    "api_visible": { "type": "boolean" }
                  },
                  "additionalProperties": false
                }
              }
            },
            "additionalProperties": false
          }
        }
      },
      "additionalProperties": false
    },
    "roleGrant": {
      "type": "object",
      "required": ["id", "permissions"],
      "if": {
        "properties": { "create_if_missing": { "const": true } },
        "required": ["create_if_missing"]
      },
      "then": {
        "required": ["name", "label"]
      },
      "properties": {
        "id": {
          "type": "string",
          "pattern": "^role_[a-z][a-z0-9_]*$",
          "not": { "const": "role_admin" },
          "maxLength": 64,
          "description": "Target Role ID (e.g. \"role_anonymous\", \"role_editor\"). Mutating \"role_admin\" from a recipe is prohibited."
        },
        "name": {
          "type": "string",
          "pattern": "^[a-z][a-z0-9_-]*$",
          "maxLength": 64,
          "description": "Role machine name (required when create_if_missing is true)."
        },
        "label": {
          "type": "string",
          "minLength": 1,
          "maxLength": 128,
          "description": "Human-readable role label (required when create_if_missing is true)."
        },
        "create_if_missing": {
          "type": "boolean",
          "default": false,
          "description": "When true, create the role if it does not exist. When false, skip with a notice if the role is absent."
        },
        "permissions": {
          "type": "array",
          "minItems": 1,
          "uniqueItems": true,
          "description": "Additive permission strings compatible with RbacPolicyEnforcer::matchesPermission(). Global \"*\" wildcard is forbidden.",
          "items": {
            "type": "string",
            "pattern": "^[a-z][a-z0-9_]*(?:\\.[a-z][a-z0-9_]*)*(?:\\.\\*)?$"
          }
        }
      },
      "additionalProperties": false
    },
    "seedEntity": {
      "type": "object",
      "required": ["entity_type", "bundle", "fields"],
      "oneOf": [
        { "required": ["id"] },
        { "required": ["match_by"] }
      ],
      "properties": {
        "entity_type": { "$ref": "#/$defs/machineName" },
        "bundle": { "$ref": "#/$defs/machineName" },
        "id": {
          "type": "string",
          "minLength": 1,
          "maxLength": 64,
          "pattern": "^[A-Za-z0-9][A-Za-z0-9._:-]*$",
          "description": "Deterministic entity ID for idempotent upsert (recommended when other seed_entities reference this record)."
        },
        "match_by": {
          "$ref": "#/$defs/machineName",
          "description": "Unique single-value field name (constraints.unique === true) used for idempotent lookup via entity.upsert."
        },
        "state": {
          "$ref": "#/$defs/workflowState",
          "description": "Optional workflow state (defaults to bundle default_state on create; preserved on update unless explicitly changed)."
        },
        "fields": {
          "type": "object",
          "description": "Field values conforming to the compiled target bundle JSON Schema."
        },
        "log_message": {
          "type": "string",
          "maxLength": 255,
          "description": "Optional revision log message (defaults to \"Seeded by recipe <name>@<version>\")."
        }
      },
      "additionalProperties": false
    }
  }
}
```

### 2.3 Composition (`requires`) DAG Resolution & Merge Semantics

Recipes can compose other recipes via `requires.recipes` and declare module prerequisites via `requires.modules`:

1. **Module prerequisite gate**: Before planning any changes, `RecipeDependencyResolver` verifies every entry in `requires.modules` across the resolved DAG is registered in the booted `PhrameCms\Core\Kernel` (via `Kernel::modules()`). Any missing module throws `MissingModuleDependencyException` listing the recipe name and missing module ID(s).
2. **Topological DAG resolution (Kahn's algorithm)**: Mirroring `PhrameCms\Core\Module\ModuleResolver`, `RecipeDependencyResolver` walks `requires.recipes` recursively and sorts the induced subgraph using Kahn's algorithm with a deterministic lexical tie-breaker on recipe name:
   - Missing dependent recipe -> throws `MissingRecipeDependencyException`.
   - Cycle (including self-dependency `A -> A` or multi-hop `A -> B -> A`) -> throws `CircularRecipeDependencyException` containing the exact cycle path (`a -> b -> a`).
   - Output is a flat ordered `RecipePlan` list `[dep_1, dep_2, ..., target_recipe]`.
3. **Cross-recipe merge rules within a single `RecipePlan`**:
   - **Entity types & bundles**: Later recipes in the DAG may add new entity types/bundles or refine metadata (`label`, `description`, `label_template`, `default_state`) of earlier ones. Identical declarations deduplicate cleanly.
   - **Field storages**: If two recipes in the DAG declare the same `(entity_type, name)` field storage with identical `type` and `cardinality` (and compatible `settings`), they merge cleanly and combine their `instances` lists. If they disagree on `type` or `cardinality`, resolution fails fast with `SchemaConflictException` before any write.
   - **Field instances**: Later recipes may attach additional bundles or refine instance metadata for the same `(entity_type, bundle, field_name)`.
   - **Config objects (`config` + `config/*.json`)**: Merged in DAG order (later recipe wins on identical non-schema config key if intentionally overriding a base recipe's setting, while any collision inside a *single* recipe between `schema`, inline `config`, and `config/*.json` is rejected as an authoring error).
   - **Roles**: Merged by `role.id` via set-union of `permissions` (preserving deterministic sorted order; `create_if_missing: true` in any recipe in the DAG enables creation).
   - **Seed entities**: Concatenated in DAG order (`dep_1` seeds first, then `target_recipe` seeds), preserving intra-recipe ordering so referenced taxonomy/parent records are always created before referencing records. Duplicate explicit `id`s across seeds referencing different `(entity_type, bundle)` fail fast before execution.

---

## 3. Discovery, Distribution & Starter Pack (`phramecms/recipes`)

### 3.1 Composer Package Distribution (`extra.phramecms.recipes`)

Third-party and official recipe packs distribute as standard Composer packages (typically `"type": "library"` or `"type": "phramecms-recipe"`) declaring relative recipe directories in `composer.json` under `extra.phramecms.recipes` — mirroring `extra.phramecms.modules` in `phramecms/skeleton` (`App\ModuleDiscovery`).

For example, the official **`phramecms/recipes`** package ships both the runtime `RecipesModule` and the three official starter recipes:

```json
{
  "name": "phramecms/recipes",
  "description": "Declarative starter schema recipe engine and official starter recipes (blog, docs, headless-catalog) for PhrameCMS.",
  "type": "library",
  "license": "MIT",
  "require": {
    "php": "^8.5",
    "phramecms/config": "^0.1 || dev-main",
    "phramecms/core": "^0.1 || dev-main",
    "phramecms/database": "^0.1 || dev-main",
    "phramecms/entity": "^0.1 || dev-main"
  },
  "suggest": {
    "phramecms/user": "Enables opt-in additive RBAC role permission grants (--with-roles) and policy enforcement.",
    "phramecms/cli": "Enables dedicated ./bin/phrame recipe:list and recipe:apply CLI commands.",
    "phramecms/mcp": "Enables the phrame://recipes/catalog MCP resource."
  },
  "autoload": {
    "psr-4": {
      "PhrameCms\\Recipes\\": "src/"
    }
  },
  "extra": {
    "phramecms": {
      "modules": [
        "PhrameCms\\Recipes\\RecipesModule"
      ],
      "recipes": [
        "recipes/blog",
        "recipes/docs",
        "recipes/headless-catalog"
      ]
    }
  }
}
```

#### `vendor/composer/installed.json` Discovery Rules

`ComposerRecipeDiscovery` mirrors `App\ModuleDiscovery::discoverComposerModules()` (`skeleton/src/ModuleDiscovery.php`):
1. Reads `<projectRoot>/vendor/composer/installed.json` (tolerating missing `installed.json` by returning `[]`, so in-memory unit tests without `vendor/` work cleanly).
2. Supports both Composer 2 object format (`{ "packages": [...] }`) and legacy top-level array format.
3. Sorts packages deterministically by Composer package `name` (`strcmp`).
4. For each package containing `extra.phramecms.recipes`:
   - Requires `extra.phramecms.recipes` to be a sequential JSON list (`array_is_list`) of non-empty relative directory strings (no leading `/`, no `..`, no `\0`).
   - Resolves the package root from Composer's `install-path` (relative to `vendor/composer/`, fallback `<projectRoot>/vendor/<packageName>`).
   - Verifies via `realpath()` that each declared recipe directory and its `recipe.json` stay strictly inside the package root (Section 4.6).
   - Parses and validates `recipe.json` against the Draft 2020-12 schema and indexes it by `manifest.name`.
5. Can be disabled via environment variable `PHRAME_DISCOVER_COMPOSER_RECIPES=0` (default `true`, matching `PHRAME_DISCOVER_COMPOSER_MODULES`).

### 3.2 Project-Local Recipes (`recipes/<name>/recipe.json`) & Precedence

Projects can author custom recipes or override any Composer-provided starter recipe by placing a directory under `<projectRoot>/recipes/<name>/recipe.json` (configurable via `PHRAME_RECIPES_DIR`):

- **Directory name parity**: For project-local recipes, the directory name `<name>` MUST equal `recipe.json`'s `name` field (mismatch throws `RecipeValidationException` to prevent confusing shadow lookups).
- **Precedence**:
  1. **Project-local `recipes/<name>/recipe.json`** (highest precedence — overrides any Composer package recipe of the same `name`, setting `overridden: true` in `recipe.list` metadata).
  2. **Explicitly registered recipe directories** passed to `RecipesModule::__construct(recipePaths: [...])` (for tests or programmatic setups).
  3. **Composer `extra.phramecms.recipes`** (sorted deterministically by Composer package name).
- **Cross-package collision handling**: If two *different* Composer packages declare the same recipe `name` and no project-local override resolves the ambiguity, discovery fails fast with `DuplicateRecipeException` naming both packages.

### 3.3 Official Starter Pack (`phramecms/recipes`) Examples

All three official starter recipes below are strictly valid against the `recipe.json` Draft 2020-12 schema (Section 2.2) AND against merged `SchemaApplyOperation` (`PhrameCMS/entity#34`), `ConfigEntitySchemaRegistry`, `BundleSchemaCompiler`, and `RbacPolicyEnforcer`.

> **Seed Reference Pattern**: Referenced starter records (e.g., taxonomy terms or documentation sections) declare deterministic `id` values (`<= 64` chars) so dependent seed records can reference them directly through standard `entity_reference` fields without introducing template-interpolation syntax. Standalone/leaf seed records use `match_by: "slug"` (backed by `constraints.unique: true`) to demonstrate field-based idempotent upserts.

#### 3.3.1 `blog` Starter Recipe (`recipes/blog/recipe.json`)

Scaffolds a complete editorial blog with shared `taxonomy` (`category`, `tag`) and `content` (`article`, `page`) bundles, shared `content` field storages (`title`, `slug`, `summary`, `body`, `canonical_url`), opt-in anonymous `read_published` grants, and idempotent seed content:

```json
{
  "$schema": "https://phramecms.dev/schemas/recipe.v1.schema.json",
  "name": "blog",
  "version": "1.0.0",
  "description": "Starter editorial blog content model with taxonomy categories, tags, articles, and static pages.",
  "tags": ["blog", "content", "editorial", "taxonomy"],
  "requires": {
    "modules": ["phrame.entity"]
  },
  "schema": {
    "entity_types": [
      {
        "id": "taxonomy",
        "label": "Taxonomy",
        "description": "Reusable classification terms.",
        "revisionable": true,
        "translatable": false
      },
      {
        "id": "content",
        "label": "Content",
        "description": "Primary editorial content types.",
        "revisionable": true,
        "translatable": false
      }
    ],
    "bundles": [
      {
        "entity_type": "taxonomy",
        "id": "category",
        "label": "Category",
        "description": "Primary topic classification for articles.",
        "default_state": "published",
        "label_template": "{name}"
      },
      {
        "entity_type": "taxonomy",
        "id": "tag",
        "label": "Tag",
        "description": "Free-form topic labels attached to articles.",
        "default_state": "published",
        "label_template": "{name}"
      },
      {
        "entity_type": "content",
        "id": "article",
        "label": "Article",
        "description": "Long-form blog post with categories, tags, and publish timestamp.",
        "default_state": "draft",
        "label_template": "{title}"
      },
      {
        "entity_type": "content",
        "id": "page",
        "label": "Page",
        "description": "Evergreen informational page (e.g. About, Contact).",
        "default_state": "draft",
        "label_template": "{title}"
      }
    ],
    "fields": [
      {
        "entity_type": "taxonomy",
        "name": "name",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "category",
            "label": "Name",
            "description": "Display name of the category.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 120 },
            "api_visible": true
          },
          {
            "bundle": "tag",
            "label": "Name",
            "description": "Display name of the tag.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 80 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "taxonomy",
        "name": "slug",
        "type": "slug",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "category",
            "label": "Slug",
            "description": "Unique URL-safe category identifier.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 120 },
            "api_visible": true
          },
          {
            "bundle": "tag",
            "label": "Slug",
            "description": "Unique URL-safe tag identifier.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 80 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "taxonomy",
        "name": "description",
        "type": "text",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "category",
            "label": "Description",
            "description": "Short overview shown on category archive listings.",
            "required": false,
            "constraints": { "format": "plain", "maxLength": 500 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "title",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "article",
            "label": "Title",
            "description": "Headline of the article.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 200 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Title",
            "description": "Title of the page.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 200 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "slug",
        "type": "slug",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "article",
            "label": "Slug",
            "description": "Unique URL slug for this article.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 160 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Slug",
            "description": "Unique URL slug for this page.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 160 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "summary",
        "type": "text",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "article",
            "label": "Summary",
            "description": "Excerpt used in cards, feeds, and meta descriptions.",
            "required": false,
            "constraints": { "format": "plain", "maxLength": 400 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Summary",
            "description": "Meta description for search engines.",
            "required": false,
            "constraints": { "format": "plain", "maxLength": 400 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "body",
        "type": "text",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "article",
            "label": "Body",
            "description": "Main article content in Markdown.",
            "required": true,
            "constraints": { "format": "markdown" },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Body",
            "description": "Main page content in Markdown.",
            "required": true,
            "constraints": { "format": "markdown" },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "published_at",
        "type": "datetime",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "article",
            "label": "Published At",
            "description": "Public editorial publication timestamp (RFC 3339).",
            "required": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "featured",
        "type": "boolean",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "article",
            "label": "Featured",
            "description": "Highlight this article on the blog landing page.",
            "required": false,
            "default_value": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "canonical_url",
        "type": "url",
        "cardinality": 1,
        "settings": { "allowed_schemes": ["http", "https"] },
        "instances": [
          {
            "bundle": "article",
            "label": "Canonical URL",
            "description": "Optional canonical URL when syndicated from another source.",
            "required": false,
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Canonical URL",
            "description": "Optional canonical URL override.",
            "required": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "categories",
        "type": "entity_reference",
        "cardinality": -1,
        "settings": {
          "target_entity_type": "taxonomy",
          "target_bundles": ["category"]
        },
        "instances": [
          {
            "bundle": "article",
            "label": "Categories",
            "description": "Primary categories assigned to this article.",
            "required": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "content",
        "name": "tags",
        "type": "entity_reference",
        "cardinality": -1,
        "settings": {
          "target_entity_type": "taxonomy",
          "target_bundles": ["tag"]
        },
        "instances": [
          {
            "bundle": "article",
            "label": "Tags",
            "description": "Optional topic tags assigned to this article.",
            "required": false,
            "api_visible": true
          }
        ]
      }
    ]
  },
  "roles": [
    {
      "id": "role_anonymous",
      "name": "anonymous",
      "label": "Anonymous",
      "create_if_missing": true,
      "permissions": [
        "entity.taxonomy.category.read_published",
        "entity.taxonomy.tag.read_published",
        "entity.content.article.read_published",
        "entity.content.page.read_published"
      ]
    }
  ],
  "seed_entities": [
    {
      "entity_type": "taxonomy",
      "bundle": "category",
      "id": "seed_blog_category_announcements",
      "state": "published",
      "fields": {
        "name": "Announcements",
        "slug": "announcements",
        "description": "Release updates and platform announcements."
      }
    },
    {
      "entity_type": "taxonomy",
      "bundle": "tag",
      "id": "seed_blog_tag_getting_started",
      "state": "published",
      "fields": {
        "name": "Getting Started",
        "slug": "getting-started"
      }
    },
    {
      "entity_type": "content",
      "bundle": "article",
      "match_by": "slug",
      "state": "published",
      "fields": {
        "title": "Welcome to PhrameCMS",
        "slug": "welcome-to-phramecms",
        "summary": "Your blog starter schema is live across REST JSON:API, OpenAPI 3.1, MCP, CLI, and Admin UI.",
        "body": "# Welcome to PhrameCMS\n\nThis starter article was scaffolded by the `blog` recipe.",
        "published_at": "2026-01-15T09:00:00Z",
        "featured": true,
        "categories": ["seed_blog_category_announcements"],
        "tags": ["seed_blog_tag_getting_started"]
      }
    },
    {
      "entity_type": "content",
      "bundle": "page",
      "match_by": "slug",
      "state": "published",
      "fields": {
        "title": "About",
        "slug": "about",
        "summary": "About this publication.",
        "body": "# About\n\nEdit this page in `/admin/content` or via MCP `entity_update`."
      }
    }
  ]
}
```

#### 3.3.2 `docs` Starter Recipe (`recipes/docs/recipe.json`)

Scaffolds a structured documentation site (`docs.section` and `docs.page`) with ordered navigation (`nav_order`), hierarchical parent references, release stability badges, opt-in anonymous `read_published` grants, and seed documentation:

```json
{
  "$schema": "https://phramecms.dev/schemas/recipe.v1.schema.json",
  "name": "docs",
  "version": "1.0.0",
  "description": "Starter technical documentation site with ordered sections, nested documentation pages, and stability badges.",
  "tags": ["docs", "documentation", "knowledge-base"],
  "requires": {
    "modules": ["phrame.entity"]
  },
  "schema": {
    "entity_types": [
      {
        "id": "docs",
        "label": "Documentation",
        "description": "Structured technical documentation sections and pages.",
        "revisionable": true,
        "translatable": false
      }
    ],
    "bundles": [
      {
        "entity_type": "docs",
        "id": "section",
        "label": "Section",
        "description": "Top-level documentation sidebar section.",
        "default_state": "published",
        "label_template": "{title}"
      },
      {
        "entity_type": "docs",
        "id": "page",
        "label": "Documentation Page",
        "description": "Versioned Markdown documentation page.",
        "default_state": "draft",
        "label_template": "{title}"
      }
    ],
    "fields": [
      {
        "entity_type": "docs",
        "name": "title",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "section",
            "label": "Title",
            "description": "Sidebar heading for this documentation section.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 120 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Title",
            "description": "Title of the documentation page.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 180 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "slug",
        "type": "slug",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "section",
            "label": "Slug",
            "description": "Unique URL segment for the section.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 100 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Slug",
            "description": "Unique URL slug for the documentation page.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 160 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "nav_order",
        "type": "integer",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "section",
            "label": "Navigation Order",
            "description": "Ascending sort order in the documentation sidebar.",
            "required": false,
            "default_value": 0,
            "constraints": { "minimum": 0 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Navigation Order",
            "description": "Ascending sort order within the parent section.",
            "required": false,
            "default_value": 0,
            "constraints": { "minimum": 0 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "summary",
        "type": "text",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "section",
            "label": "Summary",
            "description": "Short overview of what this section covers.",
            "required": false,
            "constraints": { "format": "plain", "maxLength": 300 },
            "api_visible": true
          },
          {
            "bundle": "page",
            "label": "Summary",
            "description": "Concise summary shown in search results and cards.",
            "required": false,
            "constraints": { "format": "plain", "maxLength": 300 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "body",
        "type": "text",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "page",
            "label": "Body",
            "description": "Documentation body authored in Markdown.",
            "required": true,
            "constraints": { "format": "markdown" },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "section",
        "type": "entity_reference",
        "cardinality": 1,
        "settings": {
          "target_entity_type": "docs",
          "target_bundles": ["section"]
        },
        "instances": [
          {
            "bundle": "page",
            "label": "Section",
            "description": "Parent documentation section.",
            "required": true,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "parent_page",
        "type": "entity_reference",
        "cardinality": 1,
        "settings": {
          "target_entity_type": "docs",
          "target_bundles": ["page"]
        },
        "instances": [
          {
            "bundle": "page",
            "label": "Parent Page",
            "description": "Optional parent page for nested sidebar navigation.",
            "required": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "status_badge",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "page",
            "label": "Status Badge",
            "description": "Lifecycle maturity indicator for the documented feature.",
            "required": false,
            "default_value": "stable",
            "constraints": { "enum": ["stable", "beta", "deprecated"] },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "docs",
        "name": "reference_url",
        "type": "url",
        "cardinality": 1,
        "settings": { "allowed_schemes": ["https"] },
        "instances": [
          {
            "bundle": "page",
            "label": "External Reference URL",
            "description": "Optional HTTPS link to OpenAPI specs, RFCs, or source repositories.",
            "required": false,
            "api_visible": true
          }
        ]
      }
    ]
  },
  "roles": [
    {
      "id": "role_anonymous",
      "name": "anonymous",
      "label": "Anonymous",
      "create_if_missing": true,
      "permissions": [
        "entity.docs.section.read_published",
        "entity.docs.page.read_published"
      ]
    }
  ],
  "seed_entities": [
    {
      "entity_type": "docs",
      "bundle": "section",
      "id": "seed_docs_section_getting_started",
      "state": "published",
      "fields": {
        "title": "Getting Started",
        "slug": "getting-started",
        "nav_order": 1,
        "summary": "Installation, first schema, and API fundamentals."
      }
    },
    {
      "entity_type": "docs",
      "bundle": "page",
      "id": "seed_docs_page_quickstart",
      "state": "published",
      "fields": {
        "title": "Quickstart",
        "slug": "quickstart",
        "nav_order": 1,
        "summary": "Boot PhrameCMS and query your first headless API endpoint.",
        "body": "# Quickstart\n\nRun `./bin/phrame site:install` and fetch `/api/v1/openapi.json`.",
        "section": "seed_docs_section_getting_started",
        "status_badge": "stable"
      }
    }
  ]
}
```

#### 3.3.3 `headless-catalog` Starter Recipe (`recipes/headless-catalog/recipe.json`)

Scaffolds a structured headless product catalog (`taxonomy.product_category`, `catalog.product`, and `catalog.variant`) using unique SKUs, integer minor-unit pricing, color swatches (`color`), strict structured JSON specs (`json` with embedded JSON Schema), and idempotent seed records:

```json
{
  "$schema": "https://phramecms.dev/schemas/recipe.v1.schema.json",
  "name": "headless-catalog",
  "version": "1.0.0",
  "description": "Starter headless commerce product catalog with product categories, products, and priced SKU variants.",
  "tags": ["catalog", "commerce", "headless", "products"],
  "requires": {
    "modules": ["phrame.entity"]
  },
  "schema": {
    "entity_types": [
      {
        "id": "taxonomy",
        "label": "Taxonomy",
        "description": "Reusable classification terms.",
        "revisionable": true,
        "translatable": false
      },
      {
        "id": "catalog",
        "label": "Catalog",
        "description": "Headless commerce products and SKU variants.",
        "revisionable": true,
        "translatable": false
      }
    ],
    "bundles": [
      {
        "entity_type": "taxonomy",
        "id": "product_category",
        "label": "Product Category",
        "description": "Storefront category grouping products.",
        "default_state": "published",
        "label_template": "{name}"
      },
      {
        "entity_type": "catalog",
        "id": "product",
        "label": "Product",
        "description": "Canonical storefront product entry.",
        "default_state": "draft",
        "label_template": "{name} ({sku})"
      },
      {
        "entity_type": "catalog",
        "id": "variant",
        "label": "Product Variant",
        "description": "Purchasable SKU variant linked to a parent product.",
        "default_state": "draft",
        "label_template": "{name} ({sku})"
      }
    ],
    "fields": [
      {
        "entity_type": "taxonomy",
        "name": "name",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product_category",
            "label": "Name",
            "description": "Display name of the product category.",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 120 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "taxonomy",
        "name": "slug",
        "type": "slug",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product_category",
            "label": "Slug",
            "description": "Unique URL-safe product category slug.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 120 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "sku",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product",
            "label": "SKU",
            "description": "Unique base stock-keeping unit code.",
            "required": true,
            "constraints": {
              "unique": true,
              "minLength": 3,
              "maxLength": 64,
              "pattern": "^[A-Z0-9][A-Z0-9_-]*$"
            },
            "api_visible": true
          },
          {
            "bundle": "variant",
            "label": "Variant SKU",
            "description": "Unique purchasable variant SKU code.",
            "required": true,
            "constraints": {
              "unique": true,
              "minLength": 3,
              "maxLength": 64,
              "pattern": "^[A-Z0-9][A-Z0-9_-]*$"
            },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "name",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product",
            "label": "Product Name",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 180 },
            "api_visible": true
          },
          {
            "bundle": "variant",
            "label": "Variant Name",
            "required": true,
            "constraints": { "minLength": 1, "maxLength": 180 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "slug",
        "type": "slug",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product",
            "label": "Slug",
            "description": "Unique storefront URL slug for the product.",
            "required": true,
            "constraints": { "unique": true, "maxLength": 160 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "description",
        "type": "text",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "product",
            "label": "Description",
            "description": "Detailed product copy in Markdown.",
            "required": false,
            "constraints": { "format": "markdown" },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "price_cents",
        "type": "integer",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product",
            "label": "Base Price (minor units)",
            "description": "Base price in minor currency units (e.g. cents).",
            "required": true,
            "constraints": { "minimum": 0 },
            "api_visible": true
          },
          {
            "bundle": "variant",
            "label": "Variant Price (minor units)",
            "description": "Variant price in minor currency units (e.g. cents).",
            "required": true,
            "constraints": { "minimum": 0 },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "currency",
        "type": "string",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product",
            "label": "Currency",
            "description": "ISO 4217 3-letter currency code.",
            "required": true,
            "default_value": "USD",
            "constraints": { "enum": ["USD", "EUR", "GBP", "DKK"] },
            "api_visible": true
          },
          {
            "bundle": "variant",
            "label": "Currency",
            "description": "ISO 4217 3-letter currency code.",
            "required": true,
            "default_value": "USD",
            "constraints": { "enum": ["USD", "EUR", "GBP", "DKK"] },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "in_stock",
        "type": "boolean",
        "cardinality": 1,
        "settings": { "indexed": true },
        "instances": [
          {
            "bundle": "product",
            "label": "In Stock",
            "required": false,
            "default_value": true,
            "api_visible": true
          },
          {
            "bundle": "variant",
            "label": "In Stock",
            "required": false,
            "default_value": true,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "swatch_color",
        "type": "color",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "variant",
            "label": "Swatch Color",
            "description": "Optional 6-digit hex color swatch (#rrggbb).",
            "required": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "attributes",
        "type": "json",
        "cardinality": 1,
        "instances": [
          {
            "bundle": "product",
            "label": "Specifications",
            "description": "Structured key-value product specifications.",
            "required": false,
            "constraints": {
              "schema": {
                "type": "object",
                "additionalProperties": {
                  "type": ["string", "number", "boolean"]
                }
              }
            },
            "api_visible": true
          },
          {
            "bundle": "variant",
            "label": "Variant Options",
            "description": "Option selectors such as size or material.",
            "required": false,
            "constraints": {
              "schema": {
                "type": "object",
                "additionalProperties": {
                  "type": "string"
                }
              }
            },
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "categories",
        "type": "entity_reference",
        "cardinality": -1,
        "settings": {
          "target_entity_type": "taxonomy",
          "target_bundles": ["product_category"]
        },
        "instances": [
          {
            "bundle": "product",
            "label": "Categories",
            "description": "Catalog categories this product belongs to.",
            "required": false,
            "api_visible": true
          }
        ]
      },
      {
        "entity_type": "catalog",
        "name": "product",
        "type": "entity_reference",
        "cardinality": 1,
        "settings": {
          "target_entity_type": "catalog",
          "target_bundles": ["product"]
        },
        "instances": [
          {
            "bundle": "variant",
            "label": "Parent Product",
            "description": "Canonical parent product for this variant.",
            "required": true,
            "api_visible": true
          }
        ]
      }
    ]
  },
  "roles": [
    {
      "id": "role_anonymous",
      "name": "anonymous",
      "label": "Anonymous",
      "create_if_missing": true,
      "permissions": [
        "entity.taxonomy.product_category.read_published",
        "entity.catalog.product.read_published",
        "entity.catalog.variant.read_published"
      ]
    }
  ],
  "seed_entities": [
    {
      "entity_type": "taxonomy",
      "bundle": "product_category",
      "id": "seed_catalog_category_apparel",
      "state": "published",
      "fields": {
        "name": "Apparel",
        "slug": "apparel"
      }
    },
    {
      "entity_type": "catalog",
      "bundle": "product",
      "id": "seed_catalog_product_phrame_tee",
      "state": "published",
      "fields": {
        "sku": "PHRAME-TEE",
        "name": "PhrameCMS Heavyweight Tee",
        "slug": "phramecms-heavyweight-tee",
        "description": "Organic cotton heavyweight t-shirt for PhrameCMS builders.",
        "price_cents": 2900,
        "currency": "USD",
        "in_stock": true,
        "attributes": {
          "material": "100% Organic Cotton",
          "weight_gsm": 220
        },
        "categories": ["seed_catalog_category_apparel"]
      }
    },
    {
      "entity_type": "catalog",
      "bundle": "variant",
      "match_by": "sku",
      "state": "published",
      "fields": {
        "sku": "PHRAME-TEE-BLK-L",
        "name": "PhrameCMS Heavyweight Tee — Obsidian / L",
        "price_cents": 2900,
        "currency": "USD",
        "in_stock": true,
        "swatch_color": "#111827",
        "attributes": {
          "color": "Obsidian",
          "size": "L"
        },
        "product": "seed_catalog_product_phrame_tee"
      }
    }
  ]
}
```

> **Cross-Recipe Composability Verification**: Notice that both `blog` and `headless-catalog` declare `taxonomy` (`name`, `slug` with `type: string`/`slug`, `cardinality: 1`). Because `taxonomy.name` and `taxonomy.slug` have identical storage types and cardinalities, applying `blog` followed by `headless-catalog` (in either order!) cleanly attaches `product_category` to the shared `taxonomy` entity type with zero conflicts.

---

## 4. Execution, Idempotency, Security & Rollback Semantics

### 4.1 `RecipesModule` & Core PHP 8.5 Contracts

`PhrameCms\Recipes\RecipesModule` implements `PhrameCms\Core\Contract\ModuleInterface` with zero required constructor parameters so `App\ModuleDiscovery` auto-instantiates it from `extra.phramecms.modules`:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Recipes;

use PhrameCms\Cli\CliApplication;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Recipes\Cli\RecipeApplyCommand;
use PhrameCms\Recipes\Cli\RecipeListCommand;
use PhrameCms\Recipes\Contract\RecipeApplicatorInterface;
use PhrameCms\Recipes\Contract\RecipeDiscoveryInterface;
use PhrameCms\Recipes\Discovery\CompositeRecipeDiscovery;
use PhrameCms\Recipes\Mcp\RecipesCatalogResourceProvider;
use PhrameCms\Recipes\Operation\RecipeApplyOperation;
use PhrameCms\Recipes\Operation\RecipeListOperation;
use Psr\Container\ContainerInterface;

final readonly class RecipesModule implements ModuleInterface
{
    public const string NAME = 'phrame.recipes';

    /**
     * @param list<string> $recipePaths Optional explicit recipe directories (for tests/overrides).
     */
    public function __construct(
        private ?string $projectRoot = null,
        private array $recipePaths = [],
        private bool $discoverComposerRecipes = true,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [
            DatabaseModule::NAME,
            ConfigModule::NAME,
            EntityModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(
            RecipeDiscoveryInterface::class,
            fn(): RecipeDiscoveryInterface => CompositeRecipeDiscovery::fromConfig(
                projectRoot: $this->projectRoot,
                explicitRecipePaths: $this->recipePaths,
                discoverComposerRecipes: $this->discoverComposerRecipes,
            ),
        );

        $builder->autowire(RecipeDependencyResolver::class);
        $builder->autowire(RecipeManifestValidator::class);
        $builder->autowire(RecipeApplicator::class);
        $builder->alias(RecipeApplicatorInterface::class, RecipeApplicator::class);

        $builder->autowire(RecipeListOperation::class, [OperationRegistry::OPERATION_TAG]);
        $builder->autowire(RecipeApplyOperation::class, [OperationRegistry::OPERATION_TAG]);

        if (class_exists(CliApplication::class)) {
            $builder->autowire(RecipeListCommand::class, [CliApplication::COMMAND_TAG]);
            $builder->autowire(RecipeApplyCommand::class, [CliApplication::COMMAND_TAG]);
        }

        if (interface_exists(McpResourceProviderInterface::class)) {
            $builder->autowire(RecipesCatalogResourceProvider::class, [McpResourceProviderInterface::SERVICE_TAG]);
        }
    }

    public function boot(ContainerInterface $container): void {}
}
```

#### Exception Hierarchy (`PhrameCms\Recipes\Exception\*`)

- `RecipeException` (base, extends `CoreException`)
  - `RecipeNotFoundException` — requested recipe name is not discovered
  - `DuplicateRecipeException` — two Composer packages declare the same recipe name without a project-local override
  - `MissingRecipeDependencyException` — a `requires.recipes` target is missing
  - `MissingModuleDependencyException` — a `requires.modules` target is not booted in `Kernel`
  - `CircularRecipeDependencyException` — cycle detected during Kahn topological resolution
  - `RecipeValidationException` — manifest fails Draft 2020-12 schema, path-containment, symlink, or config-key-overlap validation
- Schema/storage conflicts rethrow `PhrameCms\Entity\Exception\SchemaConflictException` directly so HTTP/CLI/MCP callers receive consistent `409 Conflict` / structured schema-conflict diagnostics.

### 4.2 `OperationInterface` Contracts (`recipe.list` & `recipe.apply`)

#### `recipe.list` (`PhrameCms\Recipes\Operation\RecipeListOperation`)

| Property | Value |
| :--- | :--- |
| **Canonical Name** | `recipe.list` (MCP tool: `recipe_list`) |
| **`mutatesState`** | `false` |
| **`supportsDryRun`** | `false` |
| **`requiredPermissions`** | `['schema.read']` |

- **`inputSchema`**:
  ```json
  {
    "type": "object",
    "properties": {
      "tag": {
        "type": "string",
        "pattern": "^[a-z0-9]+(?:-[a-z0-9]+)*$",
        "description": "Optional tag filter."
      }
    },
    "additionalProperties": false
  }
  ```
- **`outputSchema`**:
  ```json
  {
    "type": "object",
    "required": ["count", "recipes"],
    "properties": {
      "count": { "type": "integer", "minimum": 0 },
      "recipes": {
        "type": "array",
        "items": {
          "type": "object",
          "required": [
            "name",
            "version",
            "description",
            "source",
            "overridden",
            "tags",
            "requires",
            "has_schema",
            "has_config",
            "has_roles",
            "has_seed_entities"
          ],
          "properties": {
            "name": { "type": "string" },
            "version": { "type": "string" },
            "description": { "type": "string" },
            "source": { "type": "string" },
            "overridden": { "type": "boolean" },
            "tags": { "type": "array", "items": { "type": "string" } },
            "requires": {
              "type": "object",
              "required": ["modules", "recipes"],
              "properties": {
                "modules": { "type": "array", "items": { "type": "string" } },
                "recipes": { "type": "array", "items": { "type": "string" } }
              },
              "additionalProperties": false
            },
            "has_schema": { "type": "boolean" },
            "has_config": { "type": "boolean" },
            "has_roles": { "type": "boolean" },
            "has_seed_entities": { "type": "boolean" }
          },
          "additionalProperties": false
        }
      }
    },
    "additionalProperties": false
  }
  ```
  *(Note: `source` reports logical origin such as `"composer:phramecms/recipes"` or `"project:recipes/blog"` — never leaking absolute server filesystem paths over MCP/HTTP!)*

#### `recipe.apply` (`PhrameCms\Recipes\Operation\RecipeApplyOperation`)

| Property | Value |
| :--- | :--- |
| **Canonical Name** | `recipe.apply` (MCP tool: `recipe_apply`) |
| **`mutatesState`** | `true` |
| **`supportsDryRun`** | `true` (`McpServer` auto-injects `dry_run` and `idempotency_key`) |
| **`requiredPermissions`** | `['schema.modify', 'config.import']` (base static gate; plus upfront dynamic RBAC assertions inside `execute()` — Section 4.3) |

- **`inputSchema`**:
  ```json
  {
    "type": "object",
    "required": ["name"],
    "properties": {
      "name": {
        "type": "string",
        "pattern": "^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$",
        "minLength": 2,
        "maxLength": 64,
        "description": "Logical recipe identifier from recipe.list (never a filesystem path or URL)."
      },
      "include_roles": {
        "type": "boolean",
        "default": false,
        "description": "When true, apply additive role permission grants declared in the recipe DAG (requires role.admin)."
      },
      "include_seed": {
        "type": "boolean",
        "default": false,
        "description": "When true, idempotently apply seed_entities declared in the recipe DAG (requires bundle-scoped entity permissions)."
      }
    },
    "additionalProperties": false
  }
  ```
- **`outputSchema`**:
  ```json
  {
    "type": "object",
    "required": [
      "recipe",
      "applied_chain",
      "changed",
      "snapshot_id",
      "summary",
      "diff"
    ],
    "properties": {
      "recipe": { "type": "string" },
      "applied_chain": {
        "type": "array",
        "items": { "type": "string" },
        "description": "Topologically ordered list of recipe names applied in this execution."
      },
      "changed": { "type": "boolean" },
      "snapshot_id": { "type": ["string", "null"] },
      "summary": {
        "type": "object",
        "required": ["schema_and_config", "roles", "seed_entities"],
        "properties": {
          "schema_and_config": {
            "type": "object",
            "required": ["created", "updated", "unchanged"],
            "properties": {
              "created": { "type": "array", "items": { "type": "string" } },
              "updated": { "type": "array", "items": { "type": "string" } },
              "unchanged": { "type": "array", "items": { "type": "string" } }
            },
            "additionalProperties": false
          },
          "roles": {
            "type": "object",
            "required": ["created", "updated", "unchanged", "skipped"],
            "properties": {
              "created": { "type": "array", "items": { "type": "string" } },
              "updated": { "type": "array", "items": { "type": "string" } },
              "unchanged": { "type": "array", "items": { "type": "string" } },
              "skipped": { "type": "array", "items": { "type": "string" } }
            },
            "additionalProperties": false
          },
          "seed_entities": {
            "type": "object",
            "required": ["created", "updated", "unchanged", "skipped"],
            "properties": {
              "created": { "type": "integer", "minimum": 0 },
              "updated": { "type": "integer", "minimum": 0 },
              "unchanged": { "type": "integer", "minimum": 0 },
              "skipped": { "type": "integer", "minimum": 0 }
            },
            "additionalProperties": false
          }
        },
        "additionalProperties": false
      },
      "diff": {
        "type": "object",
        "required": ["schema_and_config", "roles", "seed_entities"],
        "properties": {
          "schema_and_config": {
            "type": "object",
            "required": ["added", "modified", "removed"],
            "properties": {
              "added": { "type": "array", "items": { "type": "object" } },
              "modified": { "type": "array", "items": { "type": "object" } },
              "removed": { "type": "array", "items": { "type": "object" } }
            },
            "additionalProperties": false
          },
          "roles": { "type": "array", "items": { "type": "object" } },
          "seed_entities": { "type": "array", "items": { "type": "object" } }
        },
        "additionalProperties": false
      }
    },
    "additionalProperties": false
  }
  ```

### 4.3 Zero Privilege Escalation RBAC Model

`recipe.apply` MUST NEVER bypass or elevate the calling actor's privileges. Before executing any write (and even during `dry_run: true`, so dry-run never leaks privilege boundaries), `RecipeApplyOperation` computes the full set of required permissions across the resolved recipe DAG and passes them to `PolicyEnforcerInterface::assertAllowed(...)`:

| Recipe Section / Flag | Required Permission(s) | Notes |
| :--- | :--- | :--- |
| Base `recipe.apply` (`OperationMetadata`) | `schema.modify`, `config.import` | Checked by `OperationBus` before `execute()` is entered. |
| `include_roles: true` (when DAG defines `roles`) | `role.admin` | Matches `RoleCreateOperation`. Recipes are additionally prohibited from granting `*` super-admin wildcard or modifying `role_admin`. When `phramecms/user` (`RoleRepositoryInterface`) is not installed, `include_roles: true` fails cleanly with `MissingModuleDependencyException('phrame.user')`. |
| `include_seed: true` — creating a seed entity | `entity.<type>.<bundle>.create` | Matches `EntityCreateOperation`. |
| `include_seed: true` — seed created in `published` state (explicit `state: "published"` OR bundle `default_state: "published"`) | `entity.<type>.<bundle>.publish` | Matches `EntityCreateOperation` lines 115–147. |
| `include_seed: true` — updating an existing matched seed entity whose fields differ | `entity.<type>.<bundle>.update` | Matches `EntityUpdateOperation` and `PhrameCMS/entity#35` (`entity.upsert`). |
| `include_seed: true` — transitioning an existing matched seed entity's workflow state | `entity.<type>.<bundle>.transition` *(or `.publish`/`.update` per final `PhrameCMS/entity#35` contract)* | Matches `PhrameCMS/entity#35` (`entity.upsert`); merged `EntityTransitionOperation` currently checks `.publish`/`.update`, so Wave 2 stays aligned with the final permission shipped by `entity#35` and validates `WorkflowState::canTransitionTo()`. |

- **`ActorType::Agent` safety**: `RbacPolicyEnforcer` strictly evaluates AI Agent actors against their explicit token `scopes()` (never inheriting human role permissions). An agent scoped only to `["schema.modify", "config.import"]` can apply schemas and configs cleanly, and will receive `AuthorizationException` if it passes `include_roles: true` or `include_seed: true` without also holding `role.admin` or the relevant `entity.<type>.<bundle>.*` scopes.
- **No silent skipping of unauthorized sections**: If a caller explicitly requests `include_roles: true` or `include_seed: true` without the required permissions, `recipe.apply` throws `AuthorizationException` immediately rather than silently skipping those sections.

### 4.4 Conflict & Idempotency Matrix

Every item in the resolved `RecipePlan` is classified deterministically during the read-only planning phase:

| Target Kind | Absent in Active State | Identical in Active State | Compatible Additive Difference | Incompatible Conflict (Fail Atomically) |
| :--- | :--- | :--- | :--- | :--- |
| **`entity_types[]`** (`entity.type.<id>`) | Create | Skip (`unchanged`) | Update `label`, `description`, `revisionable`, `translatable` | Invalid machine name or duplicate `id` with conflicting flags in same DAG -> `SchemaConflictException` |
| **`bundles[]`** (`bundle.<type>.<id>`) | Create (parent type in active or DAG) | Skip (`unchanged`) | Update `label`, `description`, `default_state`, `label_template` | Missing parent entity type -> `SchemaConflictException` |
| **`fields[]` storage** (`field.storage.<type>.<name>`) | Create (type registered in `FieldTypeRegistryInterface`) | Skip (`unchanged`) | Non-breaking `settings` update (e.g., enabling `indexed: true` or expanding `target_bundles`) | **Pre-existing storage has different `type` OR different `cardinality`** (even if unattached or non-unique!), unknown field type, or breaking unique eligibility on attached unique instances -> **`SchemaConflictException`** |
| **`fields[].instances[]`** (`field.instance.<type>.<bundle>.<name>`) | Attach | Skip (`unchanged`) | Update `label`, `description`, `required`, `default_value`, `constraints`, `api_visible` (preserves existing `weight`) | Missing target bundle/storage, `unique: true` on multi-value or non-unique-eligible field type, or invalid field-type constraint schema -> **`SchemaConflictException` / `EntityException`** |
| **`config/*.json` & inline `config`** | Create | Skip (`unchanged`) | Upsert config object (passes `ConfigManager::validate()`) | Invalid config name, JSON Schema violation (`ConfigValidationException`), or config key colliding with `schema`-generated keys in the same recipe -> **`RecipeValidationException` / `ConfigValidationException`** |
| **`roles[]`** (when `include_roles: true`) | Create if `create_if_missing: true`; otherwise `skipped` | Skip (`unchanged`) | Union-add missing permissions only (NEVER revokes existing permissions) | Target is `role_admin`, permission is `*` or invalid per `RbacPolicyEnforcer`, or `create_if_missing: true` omits `name`/`label` -> **`RecipeValidationException`** |
| **`seed_entities[]`** (when `include_seed: true`) | Create via `entity.upsert` semantics | Skip (`unchanged`, zero new revision) | Update differing fields (and valid `state` transition if requested) | Cross-bundle `id` collision, `match_by` field lacks `constraints.unique === true`, missing `match_by` field value, schema/reference validation failure, or disallowed workflow transition -> **`SchemaConflictException` / `ValidationException` / `InvalidWorkflowTransitionException`** |

> **Why `RecipeApplicator` Enforces Storage Cardinality Pre-Flight**: Merged `ConfigEntitySchemaRegistry::applySchemaBatch()` rejects `type` changes on already-attached storages and cardinality changes that break `unique` instances, but does not block changing `cardinality` on an existing non-unique storage or changing `type` on an unattached storage. `RecipeApplicator` therefore runs a dedicated pre-flight check comparing every incoming `FieldStorageDefinition` against existing active storage definitions: if `$existing->type !== $incoming->type || $existing->cardinality !== $incoming->cardinality`, it throws `SchemaConflictException` before touching config or database storage.

### 4.5 Single `ConfigSnapshot` + DB Transaction Atomicity & Rollback

To guarantee **exactly one `ConfigSnapshot`**, **one `ConfigChangedEvent`**, and **all-or-nothing atomicity** across schema, config, roles, and seed entities, `RecipeApplicator::apply()` executes in two strictly separated phases:

#### Phase 1 — Read-Only Plan & Pre-Flight Validation (Zero Side Effects)
1. Resolve `requires.modules` and `requires.recipes` DAG via `RecipeDependencyResolver`.
2. Validate every manifest and `config/*.json` file (path containment, size caps, Draft 2020-12 schema, zero intra-recipe key overlap).
3. Assert all static and dynamic RBAC permissions via `PolicyEnforcerInterface::assertAllowed(...)`.
4. Merge DAG schema definitions, run pre-flight `FieldStorageDefinition` `type`/`cardinality` conflict checks, validate the full merged schema graph (parent entity types, field types, unique constraints, field-type JSON Schemas), and compile all schema entries into canonical config objects (`entity.type.*`, `bundle.*`, `field.storage.*`, `field.instance.*`).
5. Combine compiled schema config objects with recipe `config` / `config/*.json` objects into a single `$combinedConfigs` map, validate every entry via `ConfigManager::validate()`, and compute the combined `ConfigDiff` (`deleteMissing: false`).
6. If `include_roles: true`, compute exact additive `Role` diffs (before/after) without saving.
7. If `include_seed: true`, validate every seed entity against the **merged target bundle schemas** (including bundles newly introduced by this recipe!) and check explicit `id` / `match_by` matches, intra-batch duplicates, and workflow transitions without writing to the database.
8. If `$context->dryRun === true` OR all three sections (`schema_and_config`, `roles`, `seed_entities`) have zero effective changes:
   - Return `OperationResult` immediately with `changed: false` (or preview diff on dry-run), `snapshot_id: null`, zero DB writes, zero snapshots, and zero mutation events.

#### Phase 2 — Atomic Live Apply
9. Execute all writes inside a single `$connection->transactional(function () { ... })` block:
   - **Schema + Config (Single Snapshot)**: If the combined schema/config diff is non-empty, call:
     ```php
     $mutation = $this->configManager->import(
         configs: $combinedConfigs,
         actorId: $context->actor->id(),
         dryRun: false,
         deleteMissing: false,
         reason: sprintf('recipe.apply:%s@%s', $targetRecipe->name, $targetRecipe->version),
     );
     ```
     Because `schema` and `config/*.json` are merged into one `ConfigManager::import()` call, PhrameCMS records **exactly one `ConfigSnapshot`** (`$mutation->snapshotId`) and **one `ConfigChangedEvent`**.
   - **Additive Roles**: If `include_roles: true`, persist each created/updated `Role` via `RoleRepositoryInterface::save(...)`.
   - **Idempotent Seed Entities**: If `include_seed: true`, persist each created/updated seed entity using `entity.upsert` semantics (from `PhrameCMS/entity#35`, sharing the active DB transaction, with `EntityPostSaveEvent` deferred via `ConnectionInterface::afterCommit()`).
   - **Failure Rollback**: If any step throws inside `transactional()`, the database rolls back active config rows (`DatabaseConfigStorage`), the config snapshot row (`DatabaseSnapshotStore`), role rows (`DatabaseRoleRepository`), and seed entity rows (`DatabaseEntityRepository`) together, and `ConnectionInterface::afterCommit()` discards all queued post-commit callbacks.
   - **`ConfigChangedEvent` Transaction-Timing Caveat**: `ConfigManager::import()` (`config/src/ConfigManager.php`) currently dispatches `ConfigChangedEvent` synchronously immediately after writing config (before the outer DB transaction commits). Consequently, if a subsequent `roles` or `seed_entities` write fails inside `transactional()`, SQL state rolls back cleanly, but any `ConfigChangedEvent` listener will have observed the pre-rollback change. Phase 1 pre-flight validation prevents validation/conflict failures before `transactional()` begins; deferring `ConfigChangedEvent` via `ConnectionInterface::afterCommit()` in `phramecms/config` is a clean optional follow-up if strict post-commit config events are required.
   - **Non-DB Config Storage Caveat**: Standard PhrameCMS installations (`AppBootstrap`) wire `DatabaseConfigStorage` and `DatabaseSnapshotStore` onto the shared `ConnectionInterface`, giving full SQL transaction atomicity. If a custom application replaces active config storage with `FileConfigStorage`, Phase 1 still prevents validation/conflict failures before any write; if a late DB error occurs during roles/seeds after file-backed config writes, `RecipeApplicator` attempts a compensating `$configManager->rollback($mutation->snapshotId)` before rethrowing.

#### Rollback Semantics (`config.rollback`)
- Rolling back a recipe's schema and configuration changes uses the existing `config.rollback` operation with the `snapshot_id` returned by `recipe.apply`:
  ```bash
  ./bin/phrame op:run config.rollback --input='{"snapshot_id":"<snapshot_id>"}' --dry-run
  ./bin/phrame op:run config.rollback --input='{"snapshot_id":"<snapshot_id>"}'
  ```
- **Scope boundary**: `config.rollback` atomically restores the exact pre-recipe active config state (entity types, bundles, fields, and config objects). Consistent with Section 1.3 (Non-Goals), `config.rollback` does **not** delete content rows created by `--with-seed` or revoke additive permissions added by `--with-roles`.

### 4.6 Path-Traversal & Schema-Validation Hardening

Because recipes load JSON files from disk and can be triggered via CLI or MCP:

1. **No filesystem paths or URLs in operation inputs**: `recipe.apply` accepts only a logical `name` matching `^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$`. Any `/`, `\`, `..`, `\0`, scheme (`http://`, `file://`, `phar://`), or uppercase character is rejected at JSON Schema validation before discovery runs.
2. **Strict root containment & symlink rejection**:
   - Every Composer recipe directory and its `recipe.json` MUST resolve via `realpath()` strictly beneath the package's resolved `install-path` (`str_starts_with($resolved, $packageRoot . DIRECTORY_SEPARATOR)`).
   - Every project-local recipe directory and its `recipe.json` MUST resolve via `realpath()` strictly beneath `<projectRoot>/recipes/`.
   - Symlinks pointing outside the recipe root (for `recipe.json` or any `config/*.json` file) are rejected with `RecipeValidationException`.
3. **Resource & parser bounds**:
   - Hard file size cap of `1_048_576` bytes (`1 MiB`) per `recipe.json` or `config/*.json` file before `json_decode()`.
   - Strict decoding with `JSON_THROW_ON_ERROR` and maximum nesting depth `32`.
   - `config/*.json` filenames are strictly validated via `ConfigNameValidator::assertValid()`; non-`.json` files and nested directories inside `config/` are rejected/ignored without reading.
4. **No path leakage in responses**: `recipe.list`, `recipe.apply`, and MCP `phrame://recipes/catalog` return logical `source` identifiers (`composer:<vendor/package>` or `project:recipes/<name>`) rather than raw host filesystem paths.

---

## 5. CLI & MCP UX

### 5.1 CLI Commands (`phramecms/cli`)

When `phramecms/cli` is installed, `RecipesModule` registers two first-class `CommandInterface` commands (tagged `CliApplication::COMMAND_TAG`), both delegating strictly through `OperationBus` and supporting `--actor-id`, `--actor-type`, `--scopes` (matching `OpRunCommand`), and global `--json`:

```bash
# Discover all available starter and project-local recipes
./bin/phrame recipe:list
./bin/phrame recipe:list --tag=blog --json

# Preview a recipe without mutating state (schema + config only)
./bin/phrame recipe:apply blog --dry-run

# Preview including additive role grants and idempotent seed content
./bin/phrame recipe:apply blog --with-roles --with-seed --dry-run --json

# Apply live with an idempotency key for safe CI/automation retries
./bin/phrame recipe:apply blog --with-roles --with-seed --idempotency-key=init-blog-v1 --json
```

Option-to-operation mapping for `recipe:apply`:
- Positional argument `<name>` -> `input.name`
- `--dry-run` -> `ExecutionContext::$dryRun = true`
- `--with-roles` -> `input.include_roles = true` (default `false`)
- `--with-seed` -> `input.include_seed = true` (default `false`)
- `--idempotency-key=<key>` -> `ExecutionContext::$idempotencyKey`
- `--json` -> structured JSON output matching `OpRunCommand` envelope (`{ ok, operation, dryRun, target, data, diff, beforeHash, afterHash }`)

Because `recipe.list` and `recipe.apply` are standard `OperationInterface` operations, they are also immediately runnable via universal `op:run` and inspectable via `op:describe recipe.apply`:

```bash
./bin/phrame op:run recipe.apply \
  --input='{"name":"headless-catalog","include_seed":true}' \
  --dry-run --json
```

### 5.2 MCP Tools & Read-Only Resource (`phramecms/mcp`)

`McpServer` (`PhrameCms\Mcp\Server\McpServer`) automatically exposes both operations through `toToolName()` (subject to `OperationVisibilityEnforcerInterface::canDiscover()`):

| Canonical Operation | MCP Tool Name | Annotations | Auto-Injected MCP Arguments |
| :--- | :--- | :--- | :--- |
| `recipe.list` | `recipe_list` | `readOnlyHint: true`, `destructiveHint: false` | — |
| `recipe.apply` | `recipe_apply` | `readOnlyHint: false`, `destructiveHint: true` | `dry_run` (bool, default `false`), `idempotency_key` (string) |

Additionally, `RecipesCatalogResourceProvider` (`McpResourceProviderInterface::SERVICE_TAG`) exposes a read-only MCP resource:
- **URI**: `phrame://recipes/catalog` (`application/json`, guarded by `schema.read`)
- **Purpose**: Lets AI agents inspect all discovered recipes, versions, tags, dependencies, and summaries in a single `resources/read` call before previewing a recipe with `recipe_apply` (`dry_run: true`).

Example MCP `tools/call` preview request:

```json
{
  "jsonrpc": "2.0",
  "id": 42,
  "method": "tools/call",
  "params": {
    "name": "recipe_apply",
    "arguments": {
      "name": "docs",
      "include_roles": true,
      "include_seed": true,
      "dry_run": true
    }
  }
}
```

Example MCP `tools/call` response payload (JSON-encoded inside `content[0].text`, matching `McpServer::handleToolsCall()`, which emits snake_case `dry_run`, strips duplicate `data.diff` when `OperationResult::$diff === $result->data['diff']`, and surfaces `diff` and `target` at the top level on `dry_run: true`):

```json
{
  "operation": "recipe.apply",
  "dry_run": true,
  "data": {
    "recipe": "docs",
    "applied_chain": ["docs"],
    "changed": true,
    "snapshot_id": null,
    "summary": {
      "schema_and_config": {
        "created": [
          "bundle.docs.page",
          "bundle.docs.section",
          "entity.type.docs",
          "field.instance.docs.page.body",
          "field.instance.docs.page.nav_order",
          "field.instance.docs.page.parent_page",
          "field.instance.docs.page.reference_url",
          "field.instance.docs.page.section",
          "field.instance.docs.page.slug",
          "field.instance.docs.page.status_badge",
          "field.instance.docs.page.summary",
          "field.instance.docs.page.title",
          "field.instance.docs.section.nav_order",
          "field.instance.docs.section.slug",
          "field.instance.docs.section.summary",
          "field.instance.docs.section.title",
          "field.storage.docs.body",
          "field.storage.docs.nav_order",
          "field.storage.docs.parent_page",
          "field.storage.docs.reference_url",
          "field.storage.docs.section",
          "field.storage.docs.slug",
          "field.storage.docs.status_badge",
          "field.storage.docs.summary",
          "field.storage.docs.title"
        ],
        "updated": [],
        "unchanged": []
      },
      "roles": {
        "created": [],
        "updated": ["role_anonymous"],
        "unchanged": [],
        "skipped": []
      },
      "seed_entities": {
        "created": 2,
        "updated": 0,
        "unchanged": 0,
        "skipped": 0
      }
    }
  },
  "diff": {
    "schema_and_config": { "added": [], "modified": [], "removed": [] },
    "roles": [],
    "seed_entities": []
  },
  "target": "docs"
}
```

*(Note: `diff.schema_and_config.added`, `diff.roles`, and `diff.seed_entities` arrays are abbreviated above for readability; at runtime they contain full `ConfigChange` / before-after diff objects.)*

---

## 6. Implementation Wave Plan

### Prerequisites & Existing Platform Status

- **Landed (Ready to Build Against)**:
  - [`PhrameCMS/entity#34`](https://git.itsup.dk/PhrameCMS/entity/issues/34) — `schema.apply` atomic composite schema operation.
  - [`PhrameCMS/database#16`](https://git.itsup.dk/PhrameCMS/database/issues/16) — `ConnectionInterface::afterCommit()`.
  - [`PhrameCMS/user#27`](https://git.itsup.dk/PhrameCMS/user/issues/27) — `AuthenticatedActor::anonymous()` & `role_anonymous`.
  - [`PhrameCMS/entity#36`](https://git.itsup.dk/PhrameCMS/entity/issues/36) — Built-in `url`, `email`, and `color` field types (used in `blog`, `docs`, and `headless-catalog`).
  - [`PhrameCMS/entity#47`](https://git.itsup.dk/PhrameCMS/entity/issues/47) — `findEntityIdByUniqueValue()` and `assertUniqueConstraints()` on `EntityRepositoryInterface`.
- **Open Upstream Prerequisite (Required for `--with-seed`)**:
  - [`PhrameCMS/entity#35`](https://git.itsup.dk/PhrameCMS/entity/issues/35) — `entity.upsert` and `entity.batch_create` operations (`status/ready`).
- **Optional Schema Enhancement (Non-Blocking for v1)**:
  - Adding optional integer `weight` to `SchemaApplyOperation`'s `fields[].instances[]` inputSchema so future recipes can specify deterministic Admin UI form ordering.

### Ordered Follow-Up Forgejo Issues

| Order | Wave | Target Repo | Proposed Issue Title | Depends On |
| :-: | :--- | :--- | :--- | :--- |
| 1 | Wave 0 | `PhrameCMS/recipes` | `chore(recipes): bootstrap repository, composer.json, AGENTS.md, and Forgejo Actions CI` | `cms#14` (this RFC) |
| 2 | Wave 1 | `PhrameCMS/entity` | `feat(entity): expose in-memory schema batch validation and canonical config compilation helper on ConfigEntitySchemaRegistry` *(enables single-snapshot merge with recipe `config/*.json` without duplicating validation logic)* | `cms#14`, `entity#34` |
| 3 | Wave 1 | `PhrameCMS/recipes` | `feat(recipes): define RecipeDiscoveryInterface, RecipeApplicatorInterface, RecipeManifest DTOs, exception hierarchy, and recipe.v1 JSON Schema` (`kind/contract`) | `Order 1 (recipes#1)` |
| 4 | Wave 2 | `PhrameCMS/recipes` | `feat(recipes): implement ComposerRecipeDiscovery, LocalRecipeDiscovery, path-containment hardening, manifest validator, and Kahn DAG RecipeDependencyResolver` | `Order 3 (recipes#2)` |
| 5 | Wave 2 | `PhrameCMS/recipes` | `feat(recipes): implement transactional RecipeApplicator (single ConfigSnapshot, storage conflict pre-flight, additive roles, and idempotent seed_entities via entity.upsert)` | `Order 2 (entity helper)`, `Order 4 (recipes#3)`, `entity#35` |
| 6 | Wave 3 | `PhrameCMS/recipes` | `feat(recipes): implement RecipesModule, recipe.list / recipe.apply Operations (with dynamic RBAC), CLI recipe:list / recipe:apply commands, and phrame://recipes/catalog MCP resource` | `Order 5 (recipes#4)` |
| 7 | Wave 3 | `PhrameCMS/recipes` | `feat(recipes): add official starter recipes (blog, docs, headless-catalog) with full schema, composition, dry-run, idempotency, and seed integration tests` | `Order 6 (recipes#5)` |
| 8 | Wave 4 | `PhrameCMS/skeleton` | `feat(skeleton): wire PHRAME_RECIPES_DIR / PHRAME_DISCOVER_COMPOSER_RECIPES in AppConfig and add starter recipes/ directory documentation` | `Order 6 (recipes#5)` |
| 9 | Wave 4 | `PhrameCMS/cms` | `feat(cms): bundle phramecms/recipes in metapackage, mark RFC 002 Implemented, update README Included Modules, and add multi-recipe E2E tests` | `Order 7 (recipes#6)`, `Order 8 (skeleton)` |
