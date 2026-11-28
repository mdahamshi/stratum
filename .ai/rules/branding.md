---
paths:
- 'resources/views/**'
- 'resources/css/**'
- 'site/**'
---
# Storvanta site identity & UI branding (settled - do not re-litigate)
- **Interactive elements are Access Blue.** Links and interactive controls use \#2563EB in light contexts and \#60A5FA (blue-400) in dark contexts - every interactive class carries its dark-mode variant (the `dark:text-blue-400` idiom). Blue is the only interactive accent color.
- **Teal is decorative only.** It appears in brand decoration; never use it for links, buttons, or any interactive element.
- **Flat design language.** Icons and illustrations follow the flat ladder style; no skeuomorphism, no 3D, no stock imagery.
- **Typeface: Instrument Sans** (400/500/600/700) via Bunny CDN on the docs site; do not introduce another typeface.
- **Logo and favicon are reused, never redrawn** (`site/public/logo.svg`, `site/public/favicon.svg`, `site/public/apple-touch-icon.png`, `site/public/favicon.ico` - site copies byte-shared with the app favicon trio).
- **Recurring brand idioms get class-level pest guards** (precedents: tests/Feature/Onboarding/WelcomeTourLinksTest.php, tests/Feature/Classifications/ClassificationsEmptyStateTest.php). A task that changes a branded UI surface updates its guard test in the same task.
- **Top-bar icon triggers render the default flux-ghost treatment (user brand call 2026-11-28).** The bell (`app/Livewire/Alerts/BellIndicator.php:93`), theme toggle (`resources/views/components/top-bar.blade.php:23`), and user menu (`resources/views/components/desktop-user-menu.blade.php`) triggers use `variant="ghost"` with no hand-rolled color classes. Access Blue remains the color of links and primary actions — do not re-apply the `text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300` idiom to these triggers.
