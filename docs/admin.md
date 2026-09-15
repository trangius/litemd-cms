# Admin structure

## PHP request flow

`api.php` is the HTTP entry point. It authenticates requests, parses JSON or
multipart input, verifies CSRF and route roles, and dispatches the action.
Operation failures become JSON errors here.

`actions.php` collects the explicit routes returned by `actions/*.php`. Each
feature file owns its GET and POST handlers. A route specifies a handler and
allowed roles; media routes also supply the subdirectory argument. Upload routes
use multipart input. The read-only preview and page delete-check routes retain
their existing CSRF exemption. Logout requires POST and CSRF but permits an
expired admin login.

The feature files cover pages, menus, media, history, publishing, settings,
accounts, and plugin management. Unrecognized core actions go through
`Plugin::dispatchApiAction()` after the same authentication and CSRF checks.
Plugin handlers retain their own registered role restrictions.

`bootstrap.php` loads core dependencies and `lib/`, selects staging content,
then registers installed plugins. It does not dispatch requests. Configuration
and storage APIs come from core; plugins use `ConfigLoader`, `Storage`,
`History`, `ActivityLog`, and `Http` directly (see [plugins.md](plugins.md)).
The global admin helpers remain compatibility wrappers.

## Reusable operations

| Library | Responsibility |
| --- | --- |
| `auth.php` | Admin accounts, session authentication, roles, CSRF |
| `http.php` | Request parsing, JSON responses, base-path helpers |
| `content.php` | Page paths, atomic writes, page and folder operations |
| `media.php` | Media listing and changes, including plugin reference hooks |
| `menus.php` | Menu validation, serialization, membership, reference updates |
| `config.php` | Configuration writes and active-theme initialization |
| `logging.php` | Activity log storage and retrieval |
| `navigation.php` | Plugin navigation registration and collection |

Content, media, menu, and configuration operations return results or throw
`LiteMD\OperationException` (also available under the legacy admin name
`EditorOperationException`); they do not send HTTP responses. Callers outside
`api.php` must handle those results and exceptions themselves. In particular,
folder moves and renames return `unchanged` for no-ops, and page saves return a
`conflict` result that the save handler maps to HTTP 409.

`core/History.php` owns the version store and publish-manifest reads.
`admin/history.php` delegates to it. `admin/publish.php` retains publication
and rollback operations. The core history store works without loading admin code.

## Page editor

`pages-editor.js` composes the components, integrates the file browser, and
connects page controls. The factories in `pages/` have explicit dependencies:

| Component | Owns |
| --- | --- |
| `documents.js` | Tabs, baseline content and hashes, drafts, saves, tab persistence |
| `editor-view.js` | CodeMirror view and document/selection operations |
| `merge.js` | Merge calculation and resolution dialog |
| `preview.js` | Preview requests, iframe, visibility, splitter layout |
| `history.js` | Version and trash dialogs |
| `toolbar.js` | Formatting commands and media insertion |

The active path and dirty flag come from the document owner. Components do not
share a writable global state object. Merge results and restored versions go
back through the document owner so it can update baselines and drafts.

`index.php` lists the component scripts before the deferred entry script. The
shared layout versions each asset by modification time. No additional bundler
is needed. Existing `EditorUtils`, `FileBrowser`, and media-picker integrations
remain shared across admin pages.

## Verification

The editor tests instantiate the production components through their public
interfaces, with CodeMirror mocked. They exercise save races, draft recovery,
conflicts, tab renaming, and startup wiring. API routing tests execute the real
entry point in fresh PHP processes against disposable site copies, including
role/CSRF checks, multipart dispatch, conflicts, and plugin fallback.
