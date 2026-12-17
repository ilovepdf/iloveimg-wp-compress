# Design: Show the current image right after a compress or Restore

## Technical Approach

This is a direct port of the watermark fix (`iloveimg-wp-watermark` commit `d84dc01`). It is
adapted to the three places where compress differs: the resolver, the shape of the done fragment,
and the done-detection contract. There are four parts:

1. **Query-safe resolver (urgent, needed even without part 2).**
   `Ilove_Img_Compress_Process::resolve_source_path()` (`admin/Ilove_Img_Compress_Process.php:224-230`)
   currently does `str_replace(baseurl, basedir)`. It is replaced by a call to a new
   `Ilove_Img_Compress_Resources::get_upload_path_from_url()`. That helper ignores the scheme, query
   and fragment, decodes percent-encoding, and rejects `..` segments, NUL bytes and anything outside
   uploads. After this change, `compress()` (`Process.php:109-120`) keeps processing every size when
   `wp_get_attachment_image_src()` returns `...?iloveimg_v=...`, whether our own filter or
   watermark's filter added it.

2. **Versioned image URLs in wp-admin / admin-ajax.** `Ilove_Img_Compress_Plugin::admin_init()`
   (`admin/Ilove_Img_Compress_Plugin.php:79`) calls a new `register_image_version_filters()`. It adds
   three filters: `wp_get_attachment_image_src`, `wp_calculate_image_srcset`, and
   `wp_prepare_attachment_for_js` (`sizes[*].url` only). Each one appends `iloveimg_v=<mtime>-<size>`,
   computed from the file of that specific size. The key and format are identical to watermark, and
   `add_query_arg()` replaces an existing key, so the result does not depend on which plugin's filter
   runs last. The version is taken from the file on disk, so there is no state in the database. This
   covers the reload after **Restore / Restore all**, which is kept as it is.

3. **Done fragment = details + restore button + hidden URL map.** A new
   `Ilove_Img_Compress_Resources::render_compress_done_fragment(int $id)` replaces the two
   `render_compress_details()` calls in the AJAX done branches (`Plugin.php:219`, `Plugin.php:273`).
   The `iloveimg__badge__percent` marker is still emitted, because the details are rendered first and
   unchanged.

4. **JS row refresh.** `applyFragment()` (`dev/js/common/rowStatus.js:34-36`) calls a new
   `refreshRowImages($td)` after the swap. It reads the map from the injected hidden span and rewrites
   the `src`/`srcset` of every `<img>` in `$td.closest('tr')`. Every compress path (single trigger,
   single poller, compress-all, bulk) already goes through `applyFragment()`
   (`compress/index.js:117,197,206,264,272,407`, `bulk/index.js:120`), so one change covers all of
   them. The Restore button handler (`dev/js/common/backup/restoreFile.js:8`) moves to a delegated
   `jQuery(document).on(...)`, so the button works when it arrives in an AJAX fragment.

### Answers to the questions raised for this phase

- **(a) Overview counts in the fragment:** **No.** Today both done branches render only
  `render_compress_details()`. The overview panel is refreshed separately by JS
  (`refreshOverviewPanel()`, `compress/index.js:132,408`). The fragment keeps that behaviour and adds
  only the restore button and the URL map.
- **(b) Restore button only when a backup exists:** **Yes.** The fragment calls
  `render_button_restore()` unchanged. It renders nothing unless backup is enabled (compress or
  watermark option) **and** the id is in `iloveimg_images_to_restore` (`Resources.php:620-646`). In
  the compress request, `compress()` writes that option *before* the fragment is rendered
  (`Process.php:98-104`), so the button appears on the first response. Its nonce comes from
  `Plugin::get_img_nonce()`, which `admin_init` sets (`Plugin.php:81`). `admin_init` also fires in
  admin-ajax, so the value is populated there.
- **(c) Filters during the compress admin-ajax request:** **Yes, they are active there**
  (admin-ajax fires `admin_init`), and they must be. The URL map in the fragment and every
  `wp_get_attachment_image_src()` call inside `compress()` get versioned URLs. This is safe only
  because of part 1: `resolve_source_path()` strips the query before `file_exists()`. Part 1 and
  part 2 must land in the same commit, or part 1 must land first. Part 2 must never ship without
  part 1. The per-size `stat()` this adds inside the compress loop is negligible compared with the
  API round-trip.
- **(d) Where `clearstatcache` matters:** in `get_file_version()`, as
  `clearstatcache(true, $path)` immediately before `stat()`. The fragment's URL map is computed in
  the **same PHP request** that just overwrote the files (`Process.php:135,146,159`). Earlier in that
  request, PHP's stat cache was primed for the same path (`file_exists`/`filesize` at
  `Process.php:118,123`). Without clearing it, the map would carry the pre-compress `mtime-size`, and
  the "new" URL would be the old cached one. Restore is not affected, because the version is computed
  on the next page load (a new request). The clear goes in the helper so that every caller is
  correct, not only the compress path.

## Architecture Decisions

### Decision: Port watermark's helpers into `Ilove_Img_Compress_Resources` (copy, do not share)

**Choice**: Add `IMAGE_VERSION_ARG`, `get_upload_path_from_url()`, `get_file_version()`,
`add_version_to_url()`, `render_image_urls()` and `render_compress_done_fragment()` as public static
methods on `Ilove_Img_Compress_Resources`, with the same semantics as watermark.
**Alternatives considered**: (1) A shared library or composer package used by both plugins.
(2) A new dedicated class, such as `Ilove_Img_Compress_Image_Version`.
**Rationale**: The plugins are separate repos with separate namespaces and release cycles. A shared
package is a new dependency and goes against YAGNI. `Resources` is already the plugin's home for
stateless static helpers (`rcopy`, `regenerate_attachment_data`, `render_button_restore`). A new class
would add a second pattern for the same thing.
**Reversible**: Yes. The methods are additive and can be removed with a revert.

### Decision: Version = `<mtime>-<size>` of the size's own file, under query arg `iloveimg_v`

**Choice**: `get_file_version()` returns `"{$stat['mtime']}-{$stat['size']}"` after
`clearstatcache(true, $path)`. It returns `''` when the path is empty or not a file, and in that case
the URL is left unchanged.
**Alternatives considered**: (1) A post-meta counter bumped on compress and restore. (2) Server-side
`Cache-Control` for `uploads/`. (3) A per-attachment version instead of a per-size one.
**Rationale**: The value must match watermark byte for byte. Otherwise, with both plugins active, the
URL would change with filter order, and the in-place refresh map would not match the DOM. A file-based
version needs no write path, covers partial failures (only the sizes that actually changed get a new
URL), and covers changes made by other tools. Headers are site configuration and out of scope.
Including the size handles a compress and a restore that happen within the same second. The value
exposes only a timestamp and a byte count, never a path.
**Reversible**: Yes. Nothing is persisted.

### Decision: Register the versioning filters from `admin_init` (wp-admin + admin-ajax only)

**Choice**: `Ilove_Img_Compress_Plugin::register_image_version_filters()` is called at the end of
`admin_init()`, **only when `current_user_can( 'upload_files' )`** (decided 2026-12-17), so
logged-out (`nopriv`) AJAX and users who cannot manage media get unversioned URLs. It hooks
`wp_get_attachment_image_src` (rewrite `[0]`), `wp_calculate_image_srcset`
(rewrite each `['url']`) and `wp_prepare_attachment_for_js` (rewrite `['sizes'][*]['url']` only, never
the top-level `url`). Every callback returns its input unchanged when the input is not the expected
array shape.
**Alternatives considered**: (1) Register on `init`, so the front end is versioned as well.
(2) Version only through the JS map and skip the PHP filters. (3) Also version the top-level `url` in
`wp_prepare_attachment_for_js`.
**Rationale**: This matches the watermark scope. Front-end URLs are out of scope (proposal). Without
the PHP filters, a full reload after Restore would still show the cached image. The top-level `url` is
the "File URL" copy field and the default insert link, so versioning it would put the query into post
content.
Accepted trade-off (decided 2026-12-17, option "b"): `sizes[*].url` IS versioned, so an image
inserted into a post from the media modal at a specific size (block or classic editor) can store
`?iloveimg_v=<mtime>-<size>` in post content. This is harmless: the URL still resolves to the same
file, and it is only "frozen" at the version current at insert time. Kept identical to watermark so
the two plugins behave the same. The `upload_files` gate limits the filters to users who can manage
media, so other plugins' requests made by users without media access are not affected.
**Reversible**: Yes. Remove the call. The resolver fix must stay while watermark's fix is active (see
Rollback in the proposal).

### Decision: Strengthen `resolve_source_path()` by delegating to `get_upload_path_from_url()`

**Choice**: The private `resolve_source_path(string $image_url): string` becomes a one-line
delegate. Its signature and the `'' === $path_file` contract at `Process.php:118` stay the same.
**Alternatives considered**: (1) Strip `?iloveimg_v` only. (2) Resolve the path through
`get_attached_file()` + `image_get_intermediate_size()` instead of from the URL.
**Rationale**: (1) breaks again with any other plugin that adds a query arg. (2) is a bigger refactor
of the compress loop, with its own edge cases (scaled images, `-scaled`/original). Delegating keeps
the loop untouched. It also adds traversal and NUL rejection, so the path that reaches the SDK
upload and the overwrite is always inside `basedir`.
**Reversible**: Yes.

### Decision: Done fragment = details + restore button + URL map; no overview counts

**Choice**: `render_compress_done_fragment(int $id)` outputs, in this order:
`render_compress_details($id)`, `render_button_restore($id)`, `render_image_urls($id)`. Both AJAX done
branches call it. The cold-render paths (`get_status_of_column()` at `Resources.php:348-350`,
`show_media_info()` at `Plugin.php:494-496`) are **not** changed: on a page load the filters already
version the URLs, so a map would be dead bytes.
**Alternatives considered**: (1) Add overview counts, as watermark does. (2) Keep only details + map,
with no restore button.
**Rationale**: Compress already refreshes the overview through `refreshOverviewPanel()`, so embedding
counts would duplicate that. Including the restore button makes an AJAX-updated row match a
page-loaded row (`get_status_of_column` renders details + restore). Today those rows have no Restore
button until a reload.
**Reversible**: Yes.

### Decision: Hidden map element name `iloveimg-compress-image-urls`

**Choice**: `<span class="iloveimg-compress-image-urls" hidden data-iloveimg-compress-image-urls="{json}"></span>`,
built with `esc_attr( wp_json_encode( (object) $map ) )`. Keys are the unversioned URLs
(`strtok($url, '?#')`) for `full` plus every `$metadata['sizes']` key, and values are the versioned
URLs.
**Alternatives considered**: Reusing watermark's `iloveimg-wm-image-urls`.
**Rationale**: On `upload.php` both plugins add columns to the same row. Separate names keep each
plugin's JS reading only its own fragment. The name does not contain the existing detection
substrings: `iloveimg__badge__percent` (`rowStatus.js:21`) and `iloveimg_compressing` with an
underscore (`compress/index.js:22`, `bulk/queue.js:60`). It also does not match the
`button.iloveimg-compress` selector (`main.js:18,31`), which requires that exact class on a button.
**Reversible**: Yes.

### Decision: Refresh at row level inside `applyFragment()`; read the map from the injected DOM

**Choice**: `applyFragment($td, data)` does `$td.html(data)` and then `refreshRowImages($td)`. The
helper finds `.iloveimg-compress-image-urls` inside `$td` (the fragment was just injected, so there
is no second parse). It reads the attribute with `.attr()` (not `.data()`, so the JSON is not
auto-parsed silently) and runs `JSON.parse` inside `try/catch`, logging any error with
`console.error` and returning. For each `img` in `$td.closest('tr')`, it replaces `src` when
`src.split(/[?#]/)[0]` is a map key. It also rewrites each `srcset` candidate (split on `,`, trim,
URL + descriptor) whose base is a map key. It does nothing when there is no span.
**Alternatives considered**: (1) Change every caller. (2) Full `location.reload()` after compress.
(3) Search the whole document for matching images.
**Rationale**: `applyFragment()` is already the single seam for all compress paths (that is why it
exists, as its header comment says). A reload would lose the bulk progress. The thumbnail sits in a
different column of the same row (`Media_List_Table.php:57-62`, core `upload.php`), so `closest('tr')`
is the narrowest correct scope.
**Known limitation**: on `post.php` (attachment edit, `show_media_info`), the fragment sits in a
nested `<table>`, so `closest('tr')` contains no image. The preview there is versioned on the next
load, and is not refreshed in place. Watermark has the same scope.
**Reversible**: Yes.

### Decision: Delegated binding for the single-file Restore button

**Choice**: `jQuery(document).on('click', '.iloveimg-compress.iloveimg_restore_button_wrapper .iloveimg_restore_button', handler)`.
The handler body is unchanged (it already uses `event.currentTarget`, which jQuery sets to the
matched element in delegated mode). `initRestoreFile()` is still called once from `main.js:59`. The
existing `location.reload()` after a successful restore is kept.
**Alternatives considered**: Re-running `initRestoreFile()` after each `applyFragment()`.
**Rationale**: Re-running stacks duplicate handlers on rows that already exist. Delegation is already
the convention (`main.js:18,31,32`) and is what watermark switched to.
**Reversible**: Yes.

## Data Flow

### Compress (single / compress-all / bulk), in-place refresh

```
Browser (upload.php row)            admin-ajax.php                         Filesystem
        │  POST ilove_img_compress_library (nonce, id)
        │──────────────────────────────▶│ admin_init → register_image_version_filters()
        │                               │ nonce + upload_files + edit_post checks (unchanged)
        │                               │ Process::compress(id)
        │                               │   wp_get_attachment_image_src(size) ─▶ ".../a-300x200.jpg?iloveimg_v=OLD"
        │                               │   resolve_source_path → get_upload_path_from_url
        │                               │      (strip scheme/query/#, decode, guard) ─▶ basedir/…/a-300x200.jpg
        │                               │   SDK download() overwrites ───────────────▶ file (new mtime/size)
        │                               │ render_compress_done_fragment(id)
        │                               │   render_compress_details  (badge marker)
        │                               │   render_button_restore    (if backup on & id restorable)
        │                               │   render_image_urls
        │                               │     wp_get_attachment_image_src → add_version_to_url
        │                               │       get_file_version: clearstatcache + stat ─▶ "NEW-mtime-size"
        │◀──────────────────────────────│ HTML fragment
        │ applyFragment($td, html)
        │   $td.html(html)
        │   refreshRowImages($td) → read span JSON → rewrite <img> src/srcset in closest('tr')
        │ browser fetches ...?iloveimg_v=NEW (new URL → cache miss → current image)
```

When the trigger returns the "compressing" div, the poller later calls
`ilove_img_compress_library_is_compressed`. Its status-2 branch returns the same fragment, and the JS
goes through the same `applyFragment()`.

### Restore / Restore all

```
Click (delegated) ─▶ POST ilove_img_compress_restore ─▶ rcopy + regenerate_attachment_data (files overwritten)
       ◀─ JSON success ─ location.reload()
Reload (new request): admin_init → filters → every thumbnail URL carries the NEW mtime-size → cache miss
```

### Both plugins active

Watermark's and compress's filters both call `add_query_arg('iloveimg_v', <same mtime-size>, $url)`.
The second call replaces the first with the same value, so the result is idempotent and
order-independent.

## Contracts

| Name | Kind | Declared in | Consumed by |
|------|------|-------------|-------------|
| `Ilove_Img_Compress_Resources::IMAGE_VERSION_ARG` (`'iloveimg_v'`) | const (must equal watermark's) | `admin/Ilove_Img_Compress_Resources.php` | `Resources::add_version_to_url`, `tests/manual/verify-image-refresh.php` |
| `Ilove_Img_Compress_Resources::get_upload_path_from_url( string $url ): string` | func | `admin/Ilove_Img_Compress_Resources.php` | `admin/Ilove_Img_Compress_Process.php` (`resolve_source_path`), `get_file_version` callers, probe |
| `Ilove_Img_Compress_Resources::get_file_version( string $path ): string` | func | `admin/Ilove_Img_Compress_Resources.php` | `add_version_to_url`, probe |
| `Ilove_Img_Compress_Resources::add_version_to_url( string $url ): string` | func | `admin/Ilove_Img_Compress_Resources.php` | `admin/Ilove_Img_Compress_Plugin.php` filter callbacks, `render_image_urls` |
| `Ilove_Img_Compress_Resources::render_image_urls( int $image_id ): void` | func | `admin/Ilove_Img_Compress_Resources.php` | `render_compress_done_fragment` |
| `Ilove_Img_Compress_Resources::render_compress_done_fragment( int $image_id ): void` | func | `admin/Ilove_Img_Compress_Resources.php` | `admin/Ilove_Img_Compress_Plugin.php` (`ilove_img_compress_library`, `ilove_img_compress_library_is_compressed`) |
| `Ilove_Img_Compress_Plugin::register_image_version_filters(): void` | func (public) | `admin/Ilove_Img_Compress_Plugin.php` | `admin_init()`, probe |
| `Ilove_Img_Compress_Plugin::filter_image_src_version( $image )`, `::filter_srcset_version( $sources )`, `::filter_attachment_js_version( $response )` | func (public, filter callbacks, untyped params with an internal type guard) | `admin/Ilove_Img_Compress_Plugin.php` | WP hooks |
| `<span class="iloveimg-compress-image-urls" hidden data-iloveimg-compress-image-urls="{base→versioned}">` | HTML/JSON contract | `admin/Ilove_Img_Compress_Resources.php` (`render_image_urls`) | `dev/js/common/rowStatus.js` (`refreshRowImages`) |
| `iloveimg__badge__percent` marker | HTML contract (unchanged) | `render_compress_details` | `rowStatus.js` `isDoneFragment` |
| `refreshRowImages( $td )` | JS func (module-internal, exported for reuse) | `dev/js/common/rowStatus.js` | `applyFragment` |

Behaviour of `get_upload_path_from_url()` (port it exactly):

1. Remove the leading `https?:` (case-insensitive) from the URL. Cut it at the first `?` or `#`
   (`strtok`), then apply `rawurldecode`.
2. Run the same scheme strip on `trailingslashit( wp_get_upload_dir()['baseurl'] )`.
3. If the URL does not start with that base, return `''`.
4. Take the rest of the URL as the relative path. Return `''` if it is empty, contains `"\0"`, or
   contains a `..` segment (check segments after converting `\` to `/`).
5. Otherwise return `trailingslashit( basedir ) . relative`.

## File Changes

| File | Action | Description |
|------|--------|-------------|
| `admin/Ilove_Img_Compress_Resources.php` | Modify | Add `IMAGE_VERSION_ARG`, `get_upload_path_from_url()`, `get_file_version()`, `add_version_to_url()`, `render_image_urls()`, `render_compress_done_fragment()`. `render_compress_details()` and `render_button_restore()` are unchanged. |
| `admin/Ilove_Img_Compress_Process.php` | Modify | `resolve_source_path()` (`:224-230`) delegates to `Ilove_Img_Compress_Resources::get_upload_path_from_url()`. Update its docblock. |
| `admin/Ilove_Img_Compress_Plugin.php` | Modify | Add `register_image_version_filters()` plus three filter callbacks, and call the method from `admin_init()`. Replace `render_compress_details()` with `render_compress_done_fragment()` at `:219` and `:273`. All nonce and capability checks are untouched. |
| `dev/js/common/rowStatus.js` | Modify | Add `refreshRowImages($td)` and call it from `applyFragment()`. Update the header CONTRACT comment to document the URL-map span. |
| `dev/js/common/backup/restoreFile.js` | Modify | Change the direct `.on('click')` to delegated `jQuery(document).on('click', selector, handler)`. |
| `tests/manual/verify-image-refresh.php` | Create | WP-CLI probe (`wp eval-file`), following the pattern of `tests/manual/verify-api-client-version.php`. |

`assets/` is not edited. It is regenerated with `npm run build` (gitignored).

## New Modules

None

## Test Strategy

| Component | Test type | Key scenarios | Notes |
|-----------|-----------|---------------|-------|
| `Resources::get_upload_path_from_url` | manual probe (`tests/manual/verify-image-refresh.php`) | plain URL → path; `?iloveimg_v=…` and `#frag` stripped; `https`/`http`/protocol-relative accepted; `%20` decoded; `..` segment → `''`; `%2e%2e` → `''`; NUL → `''`; URL outside uploads → `''`; the bare base URL → `''` | Pure function, no API calls |
| `Process::resolve_source_path` | manual probe | A versioned URL resolves to an existing file (the regression that breaks with watermark active) | Call through `ReflectionMethod::setAccessible(true)` (works on 7.4–8.4) |
| `Resources::get_file_version` / `add_version_to_url` | manual probe | Format matches `/^\d+-\d+$/`; the version changes after rewriting the file with different bytes **in the same process** (covers `clearstatcache`); missing file → URL unchanged; an existing `iloveimg_v` is replaced, not duplicated | Create a temp attachment from a generated PNG; detach `wp_generate_attachment_metadata` auto-compress (`remove_all_filters`) so that no API task is consumed; delete it with `wp_delete_attachment(id, true)` at the end |
| Version filters | manual probe | After `register_image_version_filters()` (called explicitly, because WP-CLI does not fire `admin_init`): `wp_get_attachment_image_src` `[0]`, every `wp_get_attachment_image_srcset` candidate and `wp_prepare_attachment_for_js()['sizes'][*]['url']` carry `iloveimg_v`; the top-level `url` does **not**; non-array input passes through unchanged | Simulate restore by overwriting with the original bytes and check that the version changes again. Exit code 1 on failure |
| `render_compress_done_fragment` | manual probe | Output contains `iloveimg__badge__percent`; it contains the span, and its JSON decodes to keys without a query and values with one; restore button present only when backup is on and the id is in `iloveimg_images_to_restore` (fake both with `pre_option_*`) | Use output buffering |
| JS `refreshRowImages` / `applyFragment` | manual browser | upload.php list: single compress, poller completion, bulk action, and compress-all (own page): the thumbnail changes with no reload; Network tab shows the `?iloveimg_v=NEW` fetch; a malformed JSON attribute logs `console.error` and leaves the row usable | After `npm run build` |
| Restore | manual browser | Restore button on an AJAX-updated row works (delegated binding) and works only once per click (no duplicate handlers); after the reload, the original image shows on the first load; Restore all likewise | |
| Cross-plugin | manual browser | With watermark `fix/ia209875-1562-image-cache-busting` active: compress processes every size (the details table lists all sizes, not 0); thumbnail URLs carry a single `iloveimg_v` | Release-gating check |
| Front end | manual | A theme page shows no `iloveimg_v` in URLs WordPress renders at request time (URLs already stored in post content are excluded) | |
| Capability gate | probe | As a user without `upload_files` (e.g. subscriber) the filters are not registered and URLs carry no `iloveimg_v` | |
| Static gates | phpstan + phpcs | No new errors | Existing project gates |

## Sequence: compress with both plugins active

```
JS            admin-ajax        WM filter       CMP filter      Process.resolve      SDK/FS
 │ trigger ──▶ │ admin_init ──▶ register        register
 │             │ compress(id)
 │             │  image_src ──▶ add iloveimg_v ─▶ add iloveimg_v (same value, replaced)
 │             │  ◀── ".../x.jpg?iloveimg_v=T1-S1"
 │             │  resolve ──────────────────────────────────▶ strip ?… → basedir/x.jpg ✓
 │             │  download ─────────────────────────────────────────────────────▶ overwrite (T2,S2)
 │             │  done fragment → map: x.jpg → x.jpg?iloveimg_v=T2-S2 (clearstatcache)
 │ ◀── html ── │
 │ applyFragment → refreshRowImages → <img src=".../x.jpg?iloveimg_v=T2-S2">
```
