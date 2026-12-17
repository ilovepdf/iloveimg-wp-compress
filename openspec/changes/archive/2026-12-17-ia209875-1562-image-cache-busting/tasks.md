# Tasks: Show the current image right after a compress or Restore

Jira: IA209875-1562

Spec ↔ design reconciled, no divergences (every `image-refresh` requirement maps to a File Change
or decision in `design.md`, including the `upload_files` gate and the accepted post-content trade-off).

Ordering constraint: the resolver fix (2.1) MUST land in the same commit as, or before, the
version filters (3.1). Otherwise compress skips every size during its own admin-ajax request.

## Phase 1: Foundation (Resources helpers)

- [x] 1.1 In `admin/Ilove_Img_Compress_Resources.php`, add `const IMAGE_VERSION_ARG = 'iloveimg_v'` (value MUST equal watermark's) and `public static function get_upload_path_from_url( string $url ): string`, following the 5-step behaviour in `design.md § Contracts` (strip scheme, `strtok` on `?#`, `rawurldecode`, compare to the scheme-stripped `trailingslashit` baseurl from `wp_get_upload_dir()`, reject empty / NUL / `..` segment, return `trailingslashit( basedir ) . relative`, otherwise `''`) [declares:IMAGE_VERSION_ARG] [declares:get_upload_path_from_url]
- [x] 1.2 In `admin/Ilove_Img_Compress_Resources.php`, add `get_file_version( string $path ): string` (`''` for an empty path; `clearstatcache( true, $path )`; `is_file`; `stat` → `"<mtime>-<size>"`; `''` when the file is missing or stat fails) and `add_version_to_url( string $url ): string` (`add_query_arg( IMAGE_VERSION_ARG, $version, $url )`, or the URL unchanged when there is no version) [declares:get_file_version] [declares:add_version_to_url] [consumes:get_upload_path_from_url] [consumes:IMAGE_VERSION_ARG]
- [x] 1.3 In `admin/Ilove_Img_Compress_Resources.php`, add `render_image_urls( int $image_id ): void`. For `full` plus every size in `wp_get_attachment_metadata()['sizes']`, map `strtok( src, '?#' )` → `add_version_to_url( src )`, and echo `<span class="iloveimg-compress-image-urls" hidden data-iloveimg-compress-image-urls="…">` with `esc_attr( wp_json_encode( (object) $map ) )`. Also add `render_compress_done_fragment( int $image_id ): void`, which renders `render_compress_details()` (unchanged, keeps the `iloveimg__badge__percent` marker), then `render_button_restore()` (with its own backup conditions), then `render_image_urls()` [declares:render_compress_done_fragment] [consumes:add_version_to_url]

## Phase 2: Core (query-safe resolver)

- [x] 2.1 In `admin/Ilove_Img_Compress_Process.php`, make `resolve_source_path()` (≈`:224-230`) return `Ilove_Img_Compress_Resources::get_upload_path_from_url( $image_url )` and update its docblock (it now ignores the scheme, query, fragment and percent-encoding, and rejects traversal). The compress loop and its `''`/`file_exists` guard stay unchanged [consumes:get_upload_path_from_url]

## Phase 3: Integration / Wiring

- [x] 3.1 In `admin/Ilove_Img_Compress_Plugin.php`, add the public `register_image_version_filters(): void` and the callbacks `filter_image_src_version( $image )` (rewrite `[0]`), `filter_srcset_version( $sources )` (rewrite each `['url']`) and `filter_attachment_js_version( $response )` (rewrite only `['sizes'][*]['url']`, never the top-level `url`). Each callback returns non-array or unexpected input unchanged. Call the method at the end of `admin_init()` only when `current_user_can( 'upload_files' )` [declares:register_image_version_filters] [consumes:add_version_to_url]
- [x] 3.2 In `admin/Ilove_Img_Compress_Plugin.php`, replace the `render_compress_details()` call with `render_compress_done_fragment()` in the done branches of `ilove_img_compress_library` (≈`:219`) and `ilove_img_compress_library_is_compressed` (≈`:273`). Leave every nonce/capability check and the in-flight / 202 branches untouched [consumes:render_compress_done_fragment]
- [x] 3.3 In `dev/js/common/rowStatus.js`, add `refreshRowImages( $td )`. It reads `.iloveimg-compress-image-urls` from the swapped cell, wraps `JSON.parse` in `try/catch` that calls `console.error` on failure, and for every `img` in `$td.closest( 'tr' )` rewrites `src` and each `srcset` candidate whose base (`split( /[?#]/ )[0]`) is a map key. It is a no-op when the span is missing. Call it from `applyFragment()` after the `.html()` swap, and update the header CONTRACT comment to document the span
- [x] 3.4 In `dev/js/common/backup/restoreFile.js`, switch the direct `.on( 'click' )` (≈`:8`) to delegated `jQuery( document ).on( 'click', <same selector>, handler )`. The request, nonce and `location.reload()` stay unchanged
- [x] 3.5 Run `npm run build` and confirm that `assets/js/main.min.js` is regenerated (never edit `assets/` by hand)

## Phase 4: Testing / Verification

- [x] 4.1 Create `tests/manual/verify-image-refresh.php` (WP-CLI `wp eval-file`, following the `tests/manual/verify-api-client-version.php` pattern; exit code 1 on failure; no API calls: remove the auto-compress hook before creating a temp attachment from a generated PNG, and delete it with `wp_delete_attachment( $id, true )` at the end). Assert `get_upload_path_from_url` across these cases: plain, `?iloveimg_v=`, `#frag`, http/https/protocol-relative, `%20`, `..`, `%2e%2e`, NUL, outside uploads, bare base → spec "URL outside uploads or with traversal" [consumes:get_upload_path_from_url]
- [x] 4.2 In `tests/manual/verify-image-refresh.php`, assert the following:
  - `resolve_source_path` (via Reflection) resolves a versioned URL to an existing file → spec "Compress a previously versioned attachment" / "Watermark plugin active".
  - The version format is `/^\d+-\d+$/` and changes after an in-process rewrite with different bytes, which covers `clearstatcache`.
  - A missing file leaves the URL unchanged, and an existing `iloveimg_v` is replaced, not duplicated → spec "Version value content", "Overwrite within the same second", "Missing file", "Existing query arguments are preserved".

  [consumes:get_file_version] [consumes:add_version_to_url]
- [x] 4.3 In `tests/manual/verify-image-refresh.php`, assert the following:
  - After calling `register_image_version_filters()` explicitly, the image src, every srcset candidate and `wp_prepare_attachment_for_js()['sizes'][*]['url']` carry `iloveimg_v`, and the top-level `url` does not.
  - Simulating a restore (rewriting the original bytes) changes the version again.
  - As a user without `upload_files`, `admin_init` gating registers no filters.
  - `render_compress_done_fragment` output keeps `iloveimg__badge__percent` and has a span whose JSON keys have no query and whose values do; it includes the restore button only when a backup exists (fake both conditions with `pre_option_*`).

  These cover spec "URL changes after compress/Restore", "srcset stays valid", "Users without media access", "No backup" [consumes:register_image_version_filters] [consumes:render_compress_done_fragment]
- [x] 4.4 Run `vendor/bin/phpstan` and `vendor/bin/phpcs` (project configs `phpstan.neon` / `phpcs.xml`) and fix any new findings in the touched files
- [x] 4.5 Manual browser checklist (record results in `verify-report.md`):
  - On `upload.php` and the plugin's own media page, single compress, poller completion, bulk action and Compress all each refresh the thumbnail with no reload, and the Network tab shows the `?iloveimg_v=NEW` fetch.
  - Malformed JSON logs `console.error` and leaves the row usable.
  - The Restore button on an AJAX-updated row fires once and the page reloads to the original image; Restore all does the same.
  - With watermark's `fix/ia209875-1562-image-cache-busting` active, every size is compressed and the thumbnail URLs carry a single `iloveimg_v`.
  - A theme page renders no `iloveimg_v`.

## Phase 5: Cleanup / Documentation

- [x] 5.1 Add a "Fixed" entry to the changelog section of `readme.txt` (the same three bullets as watermark, adapted to compress: images refresh after compress/Restore; Restore button works on in-page-updated rows; compress accepts versioned image URLs)
- [ ] 5.2 Note in the PR description that this change must be released before or together with watermark's `fix/ia209875-1562-image-cache-busting`, and that watermark should adopt the same `upload_files` gate
