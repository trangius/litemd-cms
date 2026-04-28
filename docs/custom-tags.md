# Custom Tags

Custom tags let you use rich components inside your Markdown pages. Write
`<hero>`, `<btn>`, `<leftimage>` etc. in your `.md` files and LiteMD
converts them to HTML before Parsedown runs.

## Built-in tags

These ship with LiteMD and are defined in `core/custom-tags.php`:

| Tag                            | What it does                                      |
| ------------------------------ | ------------------------------------------------- |
| `<hero>...</hero>`             | Wraps content in a hero banner section             |
| `<cards>...</cards>`           | Grid container for `<card>` elements               |
| `<card>...</card>`             | Single card inside a `<cards>` grid                |
| `<section>...</section>`       | Content section wrapper                            |
| `<btn href="...">`             | Styled link button (also accepts markdown links)   |
| `<resource>...</resource>`     | Row of styled buttons from markdown links          |
| `<leftimage src="...">`       | Image on the left, text on the right               |
| `<rightimage src="...">`      | Image on the right, text on the left               |

## Adding your own tags

Copy the example file:

```bash
cp custom/tags.example.php custom/tags.php
```

Open `custom/tags.php`, uncomment or add tag definitions, done. The file
is gitignored so your tags survive `git pull`.

There are two types of tags you can define. Both are shown with examples
in the file.

### Wrapper tags (simple)

Three keys — just name the tag and give it opening/closing HTML:

```php
[
    'name'  => 'highlight',
    'open'  => '<div class="highlight-box" markdown="1">',
    'close' => '</div>',
],
```

Then in your Markdown:

```
<highlight>
This text will be inside a highlight-box div.
</highlight>
```

Add `markdown="1"` to the wrapper if the content inside contains
Markdown (headings, links, bold, etc.).

### Handler tags (with attributes and logic)

Three keys — a name, a regex pattern, and a PHP callback that returns
HTML:

```php
[
    'name'    => 'video',
    'pattern' => '/<\s*video\s+src="([^"]+)"(?:\s+width="([^"]+)")?\s*>(.*?)<\s*\/\s*video\s*>/is',
    'handler' => function (array $matches): string {
        $src   = htmlspecialchars($matches[1], ENT_QUOTES, 'UTF-8');
        $width = !empty($matches[2]) ? (int) $matches[2] : 560;
        $caption = trim($matches[3]);

        $html = sprintf(
            '<div class="video-embed"><iframe src="%s" width="%d" height="%d" frameborder="0" allowfullscreen></iframe>',
            $src, $width, (int) ($width * 9 / 16)
        );
        if ($caption !== '') {
            $html .= '<p class="video-caption" markdown="1">' . $caption . '</p>';
        }
        $html .= '</div>';

        return $html;
    },
],
```

The `pattern` regex captures attributes and content. The `handler`
receives those captures as `$matches` and returns HTML. Use handler tags
when you need attributes, conditional logic, or content transformation.

## Good to know

- Tags are **case-insensitive** — `<Hero>` and `<hero>` both work.
- **Nesting works** — `<btn>` inside `<leftimage>` resolves fine
  (multiple passes handle it automatically).
- User tags are merged after built-in tags, so you can override a
  built-in by defining a tag with the same name.
- The `custom/tags.example.php` file has ready-to-uncomment examples of
  both types — start there.
