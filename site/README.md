# Docs site

`site/` is the VitePress source for the user-facing docs site (frozen specs live in `docs/`).

Internal links resolve on the **built** site. Viewing the markdown in GitHub renders root-absolute links like `/start/quick-start` against `github.com` itself and 404s — this is expected behavior, not a defect (recorded 2026-11-18).

Local preview:

```sh
cd site && npm ci && npm run docs:dev
```

The `docs_build` machinery gate runs:

```sh
cd site && npm ci --no-audit --no-fund && npm run docs:build
```
