# Exploration: stale images in wp-admin after compress or restore

Sibling: `iloveimg-wp-watermark` change `ia209875-1562-image-cache-busting` (commit `d84dc01`
on branch `fix/ia209875-1562-image-cache-busting`).

## Root cause (same as watermark)

The plugin overwrites the image files **in place, at the same URL**, and the server sends no
`Cache-Control`/`Expires` for `uploads/`. Browsers reuse their cached copy through heuristic
caching, so wp-admin keeps showing the previous image after:

- **Compress** (single, bulk, compress-all, re-compress): the SDK `download()` writes into the same
  folder and filename (`admin/Ilove_Img_Compress_Process.php:135`, `:159-163`;
  `vendor/ilovepdf/iloveimg-php/src/ImageTask.php:285-300`). A full-size resize also saves over the
  original.
- **Restore / Restore all**: `rcopy()` writes the backup over the original, then
  `regenerate_attachment_data()` rewrites every size in place
  (`admin/Ilove_Img_Compress_Plugin.php:568-569`, `:610-612`;
  `admin/Ilove_Img_Compress_Resources.php:654-664`). The JS then calls `location.reload()`
  (`dev/js/common/backup/restoreFile.js:54`, `restoreAllFiles.js:42`), and a reload does not
  re-fetch an image whose URL has not changed.
- **Auto-compress on upload**: low impact, because the URLs are new at upload time.

There is no image versioning anywhere in the plugin. The only `filemtime()` use versions the
plugin's own JS/CSS (`admin/Ilove_Img_Compress_Plugin.php:156`, `:183`).

## Cross-plugin blocker (important)

`compress()` reads each size URL through `wp_get_attachment_image_src()`
(`Ilove_Img_Compress_Process.php:109`), and `resolve_source_path()` (`:224-229`) is a plain
`str_replace(baseurl, basedir)` with no query stripping. If a filter adds `?iloveimg_v=...` to that
URL, the path ends with `?iloveimg_v=...`, `file_exists()` fails, and every size is skipped
**silently**, while compress still reports success.

The watermark fix registers exactly that filter from `admin_init`, which also fires in
admin-ajax (the compress request and the auto-compress loopback). **So once the watermark fix ships,
compress breaks whenever both plugins are active**, even if this plugin adds no versioning of its own.
The resolver fix in this change is needed regardless.

## Differences from watermark that affect the port

1. Resolver: no query/fragment stripping, no `rawurldecode`, no `..` guard (see above).
2. Done fragment: `render_compress_details()` has no `<img>` and no URL map. The thumbnail sits in
   another column of the same row, so the in-place rewrite has to work at row level (`closest('tr')`).
3. Done-detection contract: `isDoneFragment()` depends on the `iloveimg__badge__percent` marker
   (`dev/js/common/rowStatus.js:8-21`); it must be kept.
4. Fragment call sites: single (`dev/js/compress/index.js:117`, `:197`, `:206`), compress-all
   onFileDone (`:400-410`), bulk onFileDone (`dev/js/bulk/index.js:111-126`). All of them go through
   `applyFragment()` (`rowStatus.js:34-36`).
5. The Restore button uses direct binding (`restoreFile.js:8`). Watermark switched to delegated
   binding. Done fragments here do not include the Restore button today, so an AJAX-updated row has
   no Restore button until the page reloads.
6. `assets/` is gitignored. JS changes need `npm run build`.
7. No automated tests. Gates: phpstan + phpcs. Manual WP-CLI probe pattern:
   `tests/manual/verify-api-client-version.php`.

## Side findings (not in scope)

- `project-map.yaml` says restore-all and clear-backup have no nonce or capability check. They do
  (`Plugin.php:557-561`, `:636-640`). The single restore uses an action-less nonce (`:594`).
- `check_iloveimg_plugins_is_activated()` uses `strpos(...) || strpos(...)`, which misses a match at
  offset 0 (`Plugin.php:533`).
