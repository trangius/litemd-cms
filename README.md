# LiteMD

A flat-file Markdown CMS. No database for content — pages are Markdown files,
menus are plain text files, and everything the site needs lives in a handful
of folders on disk.

---

## Themes

A theme is a folder under `custom/themes/` that bundles a complete look.
Switch themes by changing one line in `config.php`:

```php
'theme' => 'ocean',
```

Reload the page and the whole site is wearing that theme. Unset the key (or
set it to `null`) to go back to the core defaults.

### What a theme folder can contain

Everything below is optional. A theme can be one file (`theme.php`) or a
full layout override with its own PHP and CSS.

```
custom/themes/yourname/
├── theme.php                          ← colors, fonts, border radius (PHP array)
├── assets/
│   ├── css/custom.css                 ← extra CSS rules the tokens can't express
│   └── js/custom.js                   ← extra JavaScript
└── includes/
    ├── header.php                     ← replace the site header
    ├── sidebar.php                    ← replace the sidebar
    ├── mobile-menu.php                ← replace the mobile menu
    ├── head-extra.php                 ← inject things into <head>
    └── body-end.php                   ← inject things right before </body>
```

### Design tokens (`theme.php`)

`theme.php` is a tiny file that returns an array. Every key is optional — if
you leave one out, the core default kicks in. There are eleven of them:

| Key              | What it controls                                  |
| ---------------- | ------------------------------------------------- |
| `primary_base`   | Accent color (links, buttons, active states)     |
| `primary_dark`   | Hover/pressed variant of primary                  |
| `primary_light`  | Softer variant of primary                         |
| `text`           | Main body text color                              |
| `text_light`     | Muted text (captions, hints)                      |
| `background`     | Page background                                   |
| `background_alt` | Panels, cards, alternating rows                   |
| `border`         | Hairlines, dividers, input borders                |
| `font_heading`   | Font stack for headings (h1–h6)                   |
| `font_body`      | Font stack for body text                          |
| `border_radius`  | Rounded corners on buttons, cards, inputs         |

Example:

```php
<?php
return [
    'primary_base'  => '#0e7490',
    'primary_dark'  => '#0c5e75',
    'text'          => '#0f172a',
    'background'    => '#f0f9ff',
    'font_heading'  => '"Merriweather", Georgia, serif',
    'border_radius' => '8px',
];
```

The CMS injects these as CSS variables (`--primary-base`, etc.) in the
page head. The core stylesheet already uses those variables everywhere,
so one edit recolors the whole site.

### Per-site tweaks without forking the theme

If you like a theme but want to change one value for your specific
deployment, add a `theme_overrides` block in `config.php`. It merges on top
of whatever the active theme provides — key by key:

```php
'theme' => 'ocean',
'theme_overrides' => [
    'primary_base' => '#ff00ff',       // everything else stays ocean
],
```

### Layout overrides

The core CMS has three layout files that render the big structural chunks
of every page:

- `includes/header.php` — top header (logo, main menu, user menu, toggles)
- `includes/sidebar.php` — left sub-menu panel (only on pages that have one)
- `includes/mobile-menu.php` — slide-in panel for the hamburger

To replace any of them, drop a same-named PHP file into your theme's
`includes/` folder. The CMS looks for each file in three places, first hit
wins:

1. `custom/includes/header.php` — site-level override
2. `custom/themes/<active>/includes/header.php` — theme override
3. `includes/header.php` — core fallback

Site-level beats theme-level so you can patch a single partial on top of
any theme without forking it.

### CSS and JavaScript

If a theme ships its own `assets/css/custom.css`, the CMS loads it
automatically when that theme is active. Same for `assets/js/custom.js`. They
load *before* the site-level files under `custom/assets/`, so site-level
rules cascade on top and win specificity ties.

Load order in the `<head>`:

1. Core stylesheet (`assets/css/styles.css`)
2. Inline `<style>` block with the merged theme tokens
3. Active theme's `custom.css` (if present)
4. Site-level `custom/assets/css/custom.css` (if present)

### Injection slots

Two files let you drop markup into `<head>` or just before `</body>`
without overriding a whole partial:

- `includes/head-extra.php` — runs just before `</head>`
- `includes/body-end.php`   — runs just before `</body>`

Both are optional and both are **additive**: if the active theme has one and
the site has one, *both fire* on the same page. Theme runs first, site runs
second.

That's deliberate: a theme can preload its own webfonts while the site's
Google Analytics stays in the site-level file. Swap themes and the
analytics keeps firing.

### Dark mode

The core day/night toggle in the header adds a `theme-dark` class to
`<body>` when dark mode is active. Any theme can support dark mode by
declaring a `body.theme-dark { … }` block in its `custom.css` that overrides
the CSS variables. Same font stacks, same layout, different colors:

```css
body.theme-dark {
    --primary-base:   #10b981;
    --text:           #d1d5db;
    --background:     #0a0e1a;
    --background-alt: #141a2a;
    /* …and the rest of the 11 tokens */
}
```

See `papyrus` or `console` for working examples.

### The three example themes

In increasing complexity:

- **`ocean`** — the simplest. One file (`theme.php`), just tokens.
  Teal / cyan, near-white background, serif heading.
- **`papyrus`** — tokens plus a little CSS polish plus day/night mode.
  Warm cream paper look with decorative heading borders, burnt orange
  accent, serif body text.
- **`console`** — the advanced example. Restructures the desktop layout
  (vertical sidebar on the left, horizontal sub-menu top bar), handles
  arbitrary menu depth with cascading hover dropdowns, and falls back to
  the core layout on mobile. Monospace terminal aesthetic, day and night
  modes.

Each folder has its own `README.md`.

### Switching and sharing

- **Try a different theme:** change `'theme' => 'ocean'` in `config.php` to
  any folder name under `custom/themes/`.
- **Create a new theme:** copy an existing folder
  (`cp -r custom/themes/ocean custom/themes/myname`), edit the files, then
  set `'theme' => 'myname'` in `config.php`.
- **Share a theme:** zip the folder and send it.

`custom/` is gitignored by the core repo, so `git pull` never touches
your themes. The only break risk is if a core partial filename changes —
the project treats filenames under `includes/` as a public API and
deprecates rather than renames.
