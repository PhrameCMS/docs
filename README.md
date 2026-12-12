<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-wordmark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-wordmark-light.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-wordmark-light.svg" alt="PhrameCMS" height="44">
  </picture>
</p>

# PhrameCMS Documentation (`PhrameCMS/docs`)

The official, community-contributable, pure-Markdown documentation corpus for **PhrameCMS**.

Changes merged to `main` are synced one-way into the PhrameCMS website (`PhrameCMS/website`), where they are rendered as HTML pages, served as Markdown twins (`.md`), aggregated into `/llms.txt` and `/llms-full.txt`, and exposed read-only over MCP (`/docs/mcp`).

## Repository Layout

| Directory | Bundle | Purpose |
| :--- | :--- | :--- |
| `guides/` | `guide` | Conceptual and task-oriented guides (getting started, architecture, custom modules, security, SDK) |
| `cookbook/` | `recipe` | Step-by-step, copy-pasteable recipes for common PhrameCMS extension and integration tasks |
| `reference/` | `reference` | Authoritative technical references (service tags, operations/MCP, CLI commands, environment variables, SDK API) |
| `schema/` | — | Canonical `frontmatter.schema.json` contract mirrored 1:1 by `PhrameCMS/website` |
| `scripts/` | — | Zero-dependency PHP 8.5 validator (`scripts/validate.php`) |

## Frontmatter Quick Reference

Every `.md` file under `guides/`, `cookbook/`, and `reference/` MUST begin with YAML frontmatter matching `schema/frontmatter.schema.json`. Slugs must match `^[a-z0-9]+(?:-[a-z0-9]+)*$` and be unique within their bundle.

### Guide (`guides/*.md`)
```yaml
---
title: "Getting Started"
slug: getting-started
section: getting-started # getting-started | architecture | custom-modules | operations | sdk | security
weight: 10
summary: "Install, configure, and boot PhrameCMS locally."
audience: both # human | ai | both
since_version: "0.1"
related:
  - reference/cli-commands
---
```

### Cookbook Recipe (`cookbook/*.md`)
```yaml
---
title: "Custom Field Type and Form Widget"
slug: custom-field-type-and-widget
category: content-modeling
difficulty: intermediate # beginner | intermediate | advanced
weight: 10
summary: "Add a custom structured field type with a shared phramecms/form widget."
prerequisites: "PHP 8.5 and a working PhrameCMS skeleton project."
packages_used:
  - phramecms/entity
  - phramecms/form
  - phramecms/admin
related:
  - guide/custom-modules
---
```

### Reference (`reference/*.md`)
```yaml
---
title: "Service Tags Reference"
slug: service-tags
package: phramecms/core
category: service-tags # service-tags | contracts | operations | cli | config | sdk
weight: 10
summary: "Complete reference of all official PhrameCMS DI container service tags."
---
```

## Contributing & Local Validation

1. Fork or branch from `main`, edit or add Markdown files under `guides/`, `cookbook/`, or `reference/`.
2. Run the zero-dependency PHP 8.5 validator and self-tests locally:
   ```bash
   php scripts/validate.php
   php tests/validate_test.php
   ```
3. Open a Pull Request targeting `main`. CI automatically checks secret hygiene (Gitleaks), frontmatter schema validity, slug uniqueness, `related` target existence, and relative Markdown links.
