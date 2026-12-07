> **Launch-scoped website copy — not brand identity, not frozen spec; goes stale freely.**

## SEO title

`Storvanta — Storage-Aware Backup & Verified Recovery for Docker and Proxmox`

## Meta description

`Intelligent, storage-aware backups for Docker and Proxmox VM/LXC disks. See what can be safely excluded, reduce backup overhead, and verify that your recovery process works.`

## HTML metadata

```html
<title>Storvanta — Storage-Aware Backup & Verified Recovery for Docker and Proxmox</title>
<meta
  name="description"
  content="Intelligent, storage-aware backups for Docker and Proxmox VM/LXC disks. See what can be safely excluded, reduce backup overhead, and verify that your recovery process works."
/>
<meta name="theme-color" content="#14243A" />
```

## Hero

**Headline:**  
Back up what matters. Recover with confidence.

**Supporting description:**  
Understand your storage, identify data that can be rebuilt, and create leaner backups with recovery verification built in.

**Primary CTA:** `Get started`

**Secondary CTA:** `Self-host it` pointing at docs/agents/deploy-runbook.md

Configure the buttons to point to real onboarding and repository URLs before launch.

## Core value propositions

### Storage intelligence
Understand what needs protection. Classify storage data and make backup decisions easier to inspect.

### Lean backups
See what can be safely excluded to reduce backup size and overhead.

### Verified recovery
Test whether your recovery process works—not just whether a backup job completed.

## Docs-site social card (OG)

The docs site ships a site-wide default card, deliberately simpler than the SEO copy above:

- `og:title` is the page's own title (frontmatter, else the H1-resolved title) and `og:description` the page's own description, falling back to the site title / site description (`site/.vitepress/config.mts`) when a page defines none — per-page emission via the `transformPageData` hook.
- Tagline source: 'Verified recovery, not a smaller backup.' (`site/index.md` hero frontmatter), also rendered on the card image.
- Card image: `site/public/og/og-default.png` (1200×630, near-black `#09090b` background — a deliberate deviation from the identity palette, recorded here). `og-light.png` (near-white `#fafafa`) is an unwired spare reserved for future social use.
- The docs site intentionally skips the theme-color meta from the HTML metadata block above (recorded skip).
- `og:url`, `og:title` and `og:description` are emitted per page via the `transformPageData` hook (`site/.vitepress/config.mts`); `og:image` and `og:site_name` stay site-wide manual head entries.
