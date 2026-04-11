# Ocean

The simplest of the shipped example themes. Teal and cyan on a near-white
background, with a serif heading font.

Good if you want to change colors and fonts without touching any CSS. This
theme contains **one file**. No custom CSS, no layout overrides, no dark
mode — just tokens.

## Files

```
custom/themes/ocean/
├── README.md      ← this file
└── theme.php      ← returns 11 colors/fonts/radius as a PHP array
```

When ocean is the active theme, the site reads `theme.php` and injects the
values as CSS custom properties in an inline `<style>:root { … }</style>`
block in the page head. That block overrides the defaults in
`assets/css/styles.css` without anyone editing a CSS file.

## Using it

Set the active theme in `config.php`:

```php
'theme' => 'ocean',
```

Reload. Done.

## Tweaking one color without forking the theme

If you mostly like ocean but want to change a single token for this
specific site, add a `theme_overrides` block in `config.php` — it merges
on top of whatever the active theme provides:

```php
'theme' => 'ocean',
'theme_overrides' => [
    'primary_base' => '#ff00ff',   // magenta accent, keep everything else
],
```

## Making your own theme based on this one

Copy the whole folder:

```
cp -r custom/themes/ocean custom/themes/myname
```

Edit `custom/themes/myname/theme.php`, change the 11 token values, then
set `'theme' => 'myname'` in `config.php`.
