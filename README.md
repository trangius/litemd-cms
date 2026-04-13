# LiteMD

A flat-file Markdown CMS with dual hierarchical menus.

No database for content. Pages are Markdown files. Menus are plain text
files. Everything the site needs lives in a handful of folders on disk.

---

## Why LiteMD exists

I needed to set up a site for a friend — a top navigation bar, and on
certain sections a sidebar that acts as a sub-menu within that section.
Both menus hierarchical, both easy to manage.

Simple enough requirement. But every CMS I tried made it painful. Menu
systems were either flat, or tied to folder structure, or buried behind
layers of configuration. I just wanted to define menus in a text file and
have the CMS figure out the rest.

So I built one.

---

## Features

- **Flat-file** — no database for content, no migrations, nothing to
  back up besides a folder
- **Dual hierarchical menus** — a top nav and a contextual sidebar, each
  with unlimited nesting depth, defined in plain text files
- **Markdown pages** with front matter (title, description, sidebar
  selection, body class)
- **Admin panel** — page editor with live preview, visual menu editor,
  media manager, file browser, backup history
- **Shortcodes** — hero sections, card grids, resource links, and more
  inside your Markdown
- **Custom tags** — extensible content building blocks
- **Themes** — design tokens, layout overrides, CSS/JS injection, dark
  mode support
- **Plugins** — extensible behavior (authentication, newsletter, analytics)
- **Zero dependencies** — runs on any PHP host. No Composer, no Node, no
  build step

<!-- TODO: add screenshots
![Page editor](docs/screenshots/editor.png)
![Menu editor](docs/screenshots/menu-editor.png)
-->

---

## Who is this for

LiteMD is for developers who set up and maintain sites for clients,
organizations, or themselves — and want something they can fully
understand, fully control, and hand off to a non-technical person to edit.

It works well for:

- Course and education sites (modules, lessons, structured learning paths)
- Documentation and knowledge bases
- Small business and organization sites
- Associations and non-profits

The common thread: sites with **structured sections** where readers need to
navigate within a topic, not just scroll a flat list of pages.

---

## Quick setup


### File permissions

The admin editor writes files to `content/` and `custom/`. The web
server user (e.g. `www-data` on Linux, `daemon` on macOS) needs write
access to both:

```bash
# Replace www-data with your web server's user if different
sudo chown -R www-data:www-data content/ custom/
```
---

## Menus

LiteMD has two kinds of
navigation that work together:

- **Header menu** (`content/_main.menu`) — the top navigation bar, always
  visible
- **Sidebar menus** (`content/_*.menu`) — contextual sub-navigation that
  appears automatically when a page belongs to that menu

Both support unlimited nesting. Both are defined in the same plain text
format — leading hyphens set the depth:

```
-Home:index.md
-Courses:courses.md
--Beginner:courses/beginner.md
--Advanced:courses/advanced.md
---Deep Dive:courses/advanced/deep-dive.md
-About:about.md
```

If a page appears in a sidebar menu, the sidebar shows up automatically.
No configuration needed. Override with `sidebar: none` or
`sidebar: specific-menu` in front matter.

See [docs/menus.md](docs/menus.md) for the full menu reference.

---

## Themes

Switch the entire look of your site by changing one line in `config.php`.
Themes can override colors, fonts, CSS, JavaScript, and even layout
partials — or just tweak a single color.

See [docs/themes.md](docs/themes.md) for details.

---

## Custom Tags

Rich content building blocks you can use inside your Markdown pages.
LiteMD ships with these built-in tags:

| Tag              | What it does                                    |
| ---------------- | ----------------------------------------------- |
| `<hero>`         | Hero banner section                             |
| `<cards>` `<card>` | Card grid layout                             |
| `<section>`      | Content section wrapper                         |
| `<btn>`          | Styled link button                              |
| `<resource>`     | Row of styled buttons from markdown links       |
| `<leftimage>`    | Image on the left, text on the right            |
| `<rightimage>`   | Image on the right, text on the left            |

You can add your own without editing core files by dropping a
`custom/tags.php` file (gitignored, survives `git pull`).

See [docs/custom-tags.md](docs/custom-tags.md) for details.

---

## Plugins

Extend LiteMD with additional behavior — authentication, newsletters,
analytics, and more.

See [docs/plugins.md](docs/plugins.md) for details.

---

## Credits

LiteMD is built on the work of:

- [Parsedown](https://parsedown.org) and [Parsedown Extra](https://github.com/erusev/parsedown-extra) by Emanuil Rusev — Markdown parsing
- [CodeMirror 6](https://codemirror.net) by Marijn Haverbeke — admin editor with syntax highlighting

---

## License

MIT
