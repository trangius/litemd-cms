# Papyrus

A warm vintage-book theme. Cream paper background, dark brown text, burnt
orange accents. Serif throughout. Day mode is the default; a night mode
(aged leather background, warm cream text, brighter burnt orange) kicks in
when the user clicks the day/night toggle in the header.

Good if you want to see how a theme layers CSS polish on top of the token
defaults — blockquote styling, decorative heading rules, drop shadows — and
how to add a dark mode without any new machinery.

## Files

```
custom/themes/papyrus/
├── README.md                       ← this file
├── theme.php                       ← day-mode colors/fonts as PHP array
└── assets/css/custom.css           ← decorative polish + night-mode override
```

**`theme.php`** returns the 11 day-mode tokens. The site injects them as
CSS variables in the page head, same as ocean.

**`assets/css/custom.css`** does two things:

1. Declares a `body.theme-dark { … }` block at the top with the night-mode
   palette. When the site's day/night toggle adds `theme-dark` to `<body>`,
   those values override the day tokens. Same 11 keys, different values,
   same font stacks. Only the colors change.
2. Below that, adds the decorative CSS flourishes — double-rule borders
   under `<h1>`/`<h2>`, italic serif blockquotes with a coloured left edge,
   warm drop shadows on cards and hero sections. These rules apply in both
   day and night modes because they only use the token CSS variables, not
   hardcoded colors.

## Using it

Set the active theme in `config.php`:

```php
'theme' => 'papyrus',
```

Reload. Click the sun/moon icon in the header to switch between day and
night modes — the choice persists across page loads.

## Making your own theme based on this one

Copy the whole folder:

```
cp -r custom/themes/papyrus custom/themes/myname
```

- For different colors, edit `theme.php` (day mode) and the
  `body.theme-dark { … }` block near the top of `assets/css/custom.css`
  (night mode).
- For different polish, edit the rules below the dark-mode block — or
  delete them if you just want plain token changes.
- Set `'theme' => 'myname'` in `config.php`.
