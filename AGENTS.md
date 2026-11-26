# AGENTS.md — `PhrameCMS/docs`

## Repository Scope
`PhrameCMS/docs` is the single Git source of truth for PhrameCMS guides (`guides/`), cookbook recipes (`cookbook/`), and technical reference pages (`reference/`).

- Pure Markdown + YAML frontmatter validated strictly against `schema/frontmatter.schema.json`.
- Zero Composer dependencies, zero Node/npm dependencies, zero framework runtime code.
- Synced one-way into `PhrameCMS/website` (`cms/src/Website/Sync/`).

## Non-Goals (Strict Boundaries)
- **No website rendering or build tooling**: Templates, CSS, Symfony controllers, and Docker stacks belong strictly in `PhrameCMS/website`, never here.
- **No unverified technical claims**: Every PHP FQCN, service tag constant, CLI command, operation name, HTTP path, and environment variable documented here MUST be verified against the actual `PhrameCMS/*` source repositories.
- **No schema drift**: Changes to `schema/frontmatter.schema.json` MUST stay 1:1 aligned with the `doc` entity model in `PhrameCMS/website`.
- **No secrets**: Never include real tokens, passwords, or private host credentials in examples (use obvious placeholders like `<agent-token>` or `https://cms.example.test`).

## Verification Before Pushing
```bash
php -l scripts/validate.php && php -l tests/validate_test.php && php tests/validate_test.php && php scripts/validate.php
```
