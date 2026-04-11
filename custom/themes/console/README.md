# Console

The most advanced of the shipped example themes. Monospace terminal
aesthetic with a **restructured layout**: on desktop, the main menu becomes
a vertical sidebar on the left, and the active sub-menu becomes a
horizontal bar across the top of the content area. Comes with both day
mode (warm paper-terminal) and night mode (classic dark green-on-black).

Good if you want to see how far a theme can go — this one overrides layout
partial files, ships its own CSS, reshapes the page, handles arbitrary
menu hierarchy with cascading dropdowns, and still falls back cleanly to
the core layout on mobile.

## Files

```
custom/themes/console/
├── README.md                       ← this file
├── theme.php                       ← day-mode colors/fonts as PHP array
├── assets/css/custom.css           ← desktop layout + night-mode override
└── includes/
    ├── header.php                  ← renders the vertical left sidebar
    └── sidebar.php                 ← renders the horizontal top bar
```

**`theme.php`** returns the 11 day-mode tokens (same pattern as ocean and
papyrus). Monospace fonts, sharp 0 radius.

**`assets/css/custom.css`** contains:

1. A `body.theme-dark { … }` block for night mode (same pattern as papyrus).
2. A default rule `.console-sidebar, .console-topbar { display: none; }` so
   on mobile the console-specific markup stays hidden.
3. A big `@media (min-width: 1025px) { … }` block wrapping **every** layout
   rule: hiding the core `.site-header`, positioning the console sidebar
   and top bar, styling the cascading submenu dropdowns, adjusting the main
   content margins. On narrow viewports none of this applies and the core
   layout takes over.

**`includes/header.php`** is a layout override. It `require`s the core
`includes/header.php` first — so the regular top bar markup is in the DOM
for mobile — then appends the console-specific vertical-sidebar markup
(logo, tree-style main menu, user/auth dropdown, day-night toggle). The CSS
picks which one is visible based on viewport. Same class names as the core
header so existing JS in `navigation.js` wires up correctly.

**`includes/sidebar.php`** is the other layout override. Same idea: require
the core partial first (it self-returns if the current page has no
sub-menu), then render the sub-menu as a horizontal cascading dropdown bar.
Walks the full menu tree recursively, so hierarchies of any depth are
reachable via hover.

## Using it

Set the active theme in `config.php`:

```php
'theme' => 'console',
```

Reload. On wide screens you should see the vertical sidebar on the left
and, on course pages, a horizontal sub-menu bar across the top. Click the
sun/moon icon in the sidebar to toggle day/night.

## Mobile behavior

The restructured layout is desktop-only. Below 1025px viewport width, the
console theme looks and behaves exactly like ocean and papyrus — top
horizontal header, hamburger button, standard mobile menu panel. Only the
colors and monospace font carry over.

## Making your own theme based on this one

Copy the whole folder:

```
cp -r custom/themes/console custom/themes/myname
```

- **Just different colors?** Edit `theme.php` (day mode) and the
  `body.theme-dark { … }` block at the top of `assets/css/custom.css`.
  Leave everything else alone.
- **Different layout?** Edit `includes/header.php` and
  `includes/sidebar.php` to output whatever markup you want, and update
  the positioning rules inside the `@media (min-width: 1025px)` block in
  `custom.css` to match. **Keep the `require dirname(__DIR__, 4) . …`
  lines at the top of each override file** — those are what emit the core
  markup so the mobile fallback keeps working. Remove them and your theme
  breaks on phones.
- Set `'theme' => 'myname'` in `config.php`.

## Known quirk

The header override emits both the core `.site-header` markup and the
console vertical-sidebar markup on every page, so auth form input IDs
(`login-email`, `register-email`, etc.) appear twice in the DOM. Technically
invalid HTML, but browsers tolerate it and the existing JS in
`navigation.js` scopes clicks by `.user-menu-wrapper` rather than by ID, so
both instances work correctly in their respective viewports.

If this ever causes a real problem in production, fix with PHP output
buffering: capture the core header output, regex-rename the IDs, then echo
it. Out of scope for a test theme.
