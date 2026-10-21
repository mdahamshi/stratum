# Storvanta — Site Identity

> **Tagline:** Know what to back up. Prove you can recover.
>
> the Stratum ↔ Storvanta mapping: Storvanta is the public product brand; Stratum stays the internal codename for repo/config/composer (config/stratum.php, docs frozen specs); never "helpfully" rename one to the other.
>
> 'Prove you can recover' means verification proves the recovery process works for the tested scenario — it is not a guarantee of recovery in all scenarios (aligns with the §8 avoid-list).
>
> **Positioning:** Storage intelligence and verified backup recovery for Docker and self-hosted infrastructure.
>
> **Domain:** `storvanta.app`

## 1. Brand foundation

Storvanta is a modern infrastructure product for people who run Docker servers, self-hosted applications, and production workloads. The identity should feel technical, dependable, and approachable—not like a traditional enterprise backup company.

The core promise is to back up less unnecessary data while increasing confidence that recovery works.

### Brand attributes

- Trustworthy
- Technical
- Clear and transparent
- Practical
- Modern and open-source friendly

## 2. Color palette

Use a restrained palette with a dark navy foundation, bright blue for primary actions, and teal for successful verification.

| Primary brand | Midnight Navy | `#14243A` | Headings, dark surfaces, brand backgrounds |
| Action / accessible accent | Access Blue | `#2563EB` | Links, primary buttons, focus states (any context needing ≥4.5:1 contrast) |
| Accent | Sky Blue | `#51A4FB` | Decorative only |
| Success / verified | Recovery Teal | `#36C7B7` | Verified backups, healthy status, success indicators |
| Light background | Cloud Gray | `#F4F7FB` | Page backgrounds and subtle sections |
| Main text | Slate | `#1E293B` | Body text and headings on light backgrounds |
| Secondary text | Muted Slate | `#64748B` | Supporting text and labels |
| Borders | Mist | `#DCE4EE` | Dividers, card outlines |
| White | White | `#FFFFFF` | Cards and contrast surfaces |

**Color rule:** use blue for interactive elements and teal for verified success. Do not use them interchangeably. **Teal never carries white text** and **Blue and teal are never interchangeable (interactive vs verified)**.

## 3. Logo concept

The logo concept combines **stacked storage layers** with a **recovery checkmark**. It should work in the website header, dashboard sidebar, browser favicon, README, and GitHub organization.

### Primary logo SVG

Save the following as `storvanta-logo.svg`.

```svg
<svg xmlns="http://www.w3.org/2000/svg"
     viewBox="0 0 310 64"
     width="310" height="64"
     fill="none">
  <title>Storvanta</title>
  <desc>Layered storage symbol with a recovery checkmark and Storvanta wordmark.</desc>

  <g stroke="#51A4FB"
     stroke-width="3"
     stroke-linecap="round"
     stroke-linejoin="round">
    <path d="M8 17 30 6 52 17 30 28Z"/>
    <path d="M8 27 30 38 52 27"/>
    <path d="M8 37 30 48 52 37"/>
  </g>

  <path d="M23 45 29 51 43 37"
        stroke="#36C7B7"
        stroke-width="4"
        stroke-linecap="round"
        stroke-linejoin="round"/>

  <text x="68" y="41"
        font-family="ui-sans-serif, system-ui, sans-serif"
        font-size="30"
        font-weight="700"
        letter-spacing="-1.1"
        fill="#14243A">Storvanta</text>
</svg>
```

**Wordmark must be converted to paths before production/favicon use: the `<text>` element falls back to a generic sans when the custom font is absent.**

### Icon-only SVG — for favicon/navigation use

```svg
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 310 64" width="16" height="16">
  <g stroke="#51A4FB" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
    <path d="M8 17 30 6 52 17 30 28Z"/>
    <path d="M8 27 30 38 52 27"/>
    <path d="M8 37 30 48 52 37"/>
  </g>
  <path d="M23 45 29 51 43 37"
        stroke="#36C7B7"
        stroke-width="4"
        stroke-linecap="round"
        stroke-linejoin="round"/>
</svg>
```

- Use an icon-only variant for favicons and compact dashboard navigation.
- The three stacked layers and checkmark are derived from the primary logo symbol.
- Keep clear space around the logo; do not stretch, skew, or add effects.
- The SVG is editable vector artwork. Check its appearance at small sizes before release.
## 4. Typography

Product/UI face: **Instrument Sans** (weight range as current), matching the fonts actually bundled in public/build assets.

Monospace: system mono stack.

Reader-facing brand/marketing surfaces may use other faces until a deliberate swap task exists; do not swap in-app fonts as a side effect.

Headings: Instrument Sans, weight 600–700.

Body text: Instrument Sans, weight 400–500.

Code and technical values: system mono stack until a deliberate mono-face task exists.

Use clear hierarchy and comfortable line spacing.

Provide sensible fallback fonts if the preferred fonts are unavailable.

## 5. UI style

- Clean layouts with generous spacing.
- Restrained borders and card corner radii around 8–12 px.
- Simple outline icons.
- Avoid decorative graphics in the operational dashboard.
- Make status, classification, backup size, and verification outcomes easy to scan.

## 6. Brand voice

Storvanta should sound precise, transparent, and engineering-focused.

### Preferred language

- “Classify before you back up.”
- “See what can be safely excluded.”
- “Verify recovery, not just backup completion.”
- “Understand every storage decision.”

### Avoid

Avoid absolute promises such as "zero data loss." Verification can increase confidence, but it cannot eliminate every possible failure scenario.

## 7. Brand consistency

Keep the identity consistent across:

- Website and product dashboard
- GitHub organization and repository
- README and documentation
- Docker-related project assets
- Screenshots and release announcements

The brand should communicate **intelligent storage decisions and trustworthy recovery**, rather than simply another backup scheduler.

## 8. Quick reference

| Setting | Value |
|---|---|
| Product name | Storvanta |
| Domain | `storvanta.app` |
| Tagline | Know what to back up. Prove you can recover. |
| Primary brand color | `#14243A` |
| Accent color | `#51A4FB` |
| Success / verified color | `#36C7B7` |
| Light background | `#F4F7FB` |
| Main text | `#1E293B` |
| Secondary text | `#64748B` |
| Borders | `#DCE4EE` |
| Heading/body font | Instrument Sans |
| Monospace font | system mono stack |
| SEO title | Storvanta — Storage-Aware Backup & Verified Recovery |
| Positioning | Storage intelligence and verified backup recovery for Docker and self-hosted infrastructure |

**Palette:** Midnight Navy #14243A, Sky Blue #51A4FB, Recovery Teal #36C7B7, Cloud Gray #F4F7FB, Slate #1E293B, Muted Slate #64748B, Mist #DCE4EE, White #FFFFFF, Accessible Blue #2563EB

**Rules:** Teal never carries white text; Blue and teal are never interchangeable (interactive vs verified)

**Typography:** Instrument Sans (product/UI), system mono stack (monospace)

**Logo:** Primary lockup (concept, wordmark → paths), icon-only SVG for favicon/navigation

**Mapping:** Storvanta = public product brand; Stratum = internal codename (repo/config/composer)

**Dashboard:** Priorities deleted; scannable status, restrained decoration, no decorative graphics

## 9. Product token mapping

Midnight Navy → surface/brand (hex: #14243A)
Accessible Blue → interactive (hex: #2563EB)
Recovery Teal → verified/success (hex: #36C7B7)
Sky Blue → decorative accent (hex: #51A4FB)
Mist / Cloud Gray → borders/backgrounds (hex: #DCE4EE, #F4F7FB)

Every token shipped in-app carries a dark-mode pair (per docs/ui-foundations.md, which stays the owner of HOW tokens are applied — enum badges, components; this doc owns the tokens). Note the app currently renders dark shell by default.

*This is the proposed site identity. Before launch, verify domain configuration, trademark availability, and any repository or social handles you plan to use.*
