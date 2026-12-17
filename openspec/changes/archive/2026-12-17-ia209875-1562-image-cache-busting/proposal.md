# Proposal: Show the current image right after a compress or Restore

Jira: IA209875-1562 (ticket filed for watermark; same root cause, no separate ticket for compress)

Sibling change: `iloveimg-wp-watermark` → `openspec/changes/ia209875-1562-image-cache-busting/`
(branch `fix/ia209875-1562-image-cache-busting`, commit `d84dc01`).

## Intent

After a compress or a restore, wp-admin keeps showing the previous version of the image for minutes
or across several reloads. The files on disk are correct. They are overwritten **at the same URL**,
and the server sends no cache headers, so the browser reuses its cached copy. See `exploration.md`.

There is a second, more urgent problem. The watermark fix versions attachment URLs from
`admin_init`, which also runs in admin-ajax. This plugin's `resolve_source_path()` does not ignore
query strings. With both plugins active, compress would skip every size silently and still report
success. This change must ship **before or together with** the watermark fix.

## Scope

### In Scope
- **Query-safe resolver:** `resolve_source_path()` ignores the scheme, query string, fragment and
  percent-encoding, and rejects traversal (`..`) and NUL bytes. Same helper as watermark:
  `get_upload_path_from_url()`.
- **Versioned image URLs in wp-admin/admin-ajax:** filters on `wp_get_attachment_image_src`,
  `wp_calculate_image_srcset` and `wp_prepare_attachment_for_js` (`sizes` only; the top-level `url`
  stays unversioned). They add `iloveimg_v=<mtime>-<size>` from each size's own file. Registered only for users with
  `upload_files`. The query arg
  name and the format are **identical** to watermark, so if both plugins are active the result is
  the same (`add_query_arg` replaces the key, so it is idempotent).
- **In-place thumbnail refresh after compress:** the done fragment carries a hidden URL map, and
  `applyFragment()` rewrites the row's `<img>` `src`/`srcset`. This covers single, poller, bulk and
  compress-all. The `iloveimg__badge__percent` marker is kept.
- **Restore / Restore all:** keep the existing `location.reload()`. With versioned URLs the reload
  shows the restored image.
- **Delegated binding for the Restore button**, and the Restore button included in the done
  fragment (to match the page-load row, as in watermark).
- **Manual probe** `tests/manual/verify-image-refresh.php` (WP-CLI): the version changes after
  compress and after restore, the resolver accepts versioned URLs, and the edge cases (traversal,
  outside uploads) are rejected.

### Out of Scope
- `Cache-Control` headers for `uploads/` (web server configuration).
- Front-end (theme) URLs: versioning applies to wp-admin/admin-ajax only, as in watermark.
- Extracting shared code between the two plugins (separate repos and namespaces; the helpers get
  copied into `Ilove_Img_Compress_Resources`).
- Side findings: the outdated project-map note on restore nonces, and the `strpos || strpos` in
  `check_iloveimg_plugins_is_activated()`. To be handled in separate changes.

## Approach

Direct port of the watermark fix, adapted to compress:

1. **PHP / Resources:** add `IMAGE_VERSION_ARG = 'iloveimg_v'`, `get_upload_path_from_url()`,
   `get_file_version()` (`clearstatcache` + `stat`, because the version is computed in the same
   request that writes the file), `add_version_to_url()` and `render_image_urls()`.
2. **PHP / Process:** `resolve_source_path()` delegates to `get_upload_path_from_url()`.
3. **PHP / Plugin:** `register_image_version_filters()` is called from `admin_init`. Both AJAX done
   branches (trigger and poll) render a `render_compress_done_fragment()`: details + restore button +
   URL map.
4. **JS:** `refreshRowImages()` in `dev/js/common/rowStatus.js`, called from `applyFragment()`.
   Delegated `restoreFile.js`. Run `npm run build`.

## Constraints

- **Must be mirrored in `iloveimg-wp-watermark`:** already done there (`d84dc01`). Keep the arg name
  and version format identical. Before merging the watermark fix, confirm that this change is merged
  or released together with it.
- Keep every nonce and capability check. The version must never expose filesystem paths.
- PHP 7.4–8.4. No new dependencies. Edit `dev/`, never `assets/`.
- Gates: phpstan + phpcs (there is no test suite).

## Affected Areas

| Area / Module | Impact | Description |
|---------------|--------|-------------|
| `admin` (Plugin / Process / Resources) | Modified | Query-safe resolver, URL versioning filters, done fragment with URL map and restore button |
| `dev/js` (rowStatus, backup) | Modified | Row thumbnail refresh; delegated Restore binding |
| `tests/manual` | New | Image URL refresh probe |

## Risks

| Risk | Likelihood | Mitigation |
|------|------------|------------|
| The watermark fix ships before this one, so compress silently skips sizes with both plugins active | High (if the order is not coordinated) | Release this change first or at the same time; the probe checks the resolver with `?iloveimg_v=` |
| Version formats differ between the two plugins, so the URL changes depending on which filter runs last | Low | Same key and same computation; both are idempotent |
| `srcset` stays unversioned | Med | Explicit filter on `wp_calculate_image_srcset`; checked in the probe |
| A compress path misses the thumbnail refresh | Med | Single helper inside `applyFragment()`, which all paths already use |
| Restore within the same second as compress gives the same mtime | Low | The version includes the size (`<mtime>-<size>`) |
| One extra `stat` per rendered image | Low | Admin only |

## Rollback Plan

The changes are additive. Revert the commit and run `npm run build`. Nothing is written to the DB
(no options or meta). Note: if the watermark fix is still active, the **resolver** part must stay
(or watermark must be reverted too), or compress goes back to skipping sizes.

## Dependencies

- Coordinate the release with `iloveimg-wp-watermark` `fix/ia209875-1562-image-cache-busting`.
- `npm run build` to test the JS.

## Success Criteria

- [ ] After a compress (single, bulk, compress-all), the row thumbnail shows the new image with no reload.
- [ ] After Restore or Restore all, the reload shows the original image on the first load.
- [ ] Compress still processes every size when the URLs carry `?iloveimg_v=` (with watermark active as well).
- [ ] The Restore button appears and works on rows updated by AJAX.
- [ ] URLs rendered by WordPress on the front end do not carry `iloveimg_v` (URLs already stored in post content may, by decision).
- [ ] Users without `upload_files` never get versioned URLs.
- [ ] `verify-image-refresh.php` passes; phpstan and phpcs are clean.
