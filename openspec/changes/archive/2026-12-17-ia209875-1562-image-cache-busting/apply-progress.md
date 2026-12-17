# Apply Progress: ia209875-1562-image-cache-busting

## Batch 1 — 2026-12-17

### Completed
- [1.1] IMAGE_VERSION_ARG + get_upload_path_from_url()
- [1.2] get_file_version() + add_version_to_url()
- [1.3] render_image_urls() + render_compress_done_fragment()
- [2.1] resolve_source_path() delegates to get_upload_path_from_url()
- [3.1] register_image_version_filters() + 3 callbacks, gated on upload_files in admin_init()
- [3.2] Both AJAX done branches render render_compress_done_fragment()
- [3.3] refreshRowImages() in rowStatus.js, called from applyFragment()
- [3.4] Delegated Restore binding in restoreFile.js
- [3.5] npm run build

### Files changed
- admin/Ilove_Img_Compress_Resources.php (modified)
- admin/Ilove_Img_Compress_Process.php (modified)
- admin/Ilove_Img_Compress_Plugin.php (modified)
- dev/js/common/rowStatus.js (modified)
- dev/js/common/backup/restoreFile.js (modified)

### Deviations
- 3.3: refreshRowImages() reads the span from the already-swapped cell instead of re-parsing the HTML (watermark re-parses); same behaviour, applyFragment() signature unchanged.

### Issues
None

Gates reported by the PHP worker: phpcs clean on the three files; phpstan (whole project, --memory-limit=1G) no errors.

---

## Batch 2 — 2026-12-17

### Completed
- [4.1] tests/manual/verify-image-refresh.php: get_upload_path_from_url cases
- [4.2] resolver via Reflection, version format/change, missing file, idempotent arg
- [4.3] filters, simulated restore, upload_files gate (real admin_init() as logged-out user), done fragment + restore button conditions
- [4.4] phpstan --memory-limit=1G: no errors; phpcs on all touched PHP files + probe: clean
- [5.1] readme.txt 3.0.0 "Fixed" bullets

### Files changed
- tests/manual/verify-image-refresh.php (created)
- readme.txt (modified)

### Deviations
None

### Issues
- 4.4: a full-repo phpcs run reports ~1,655 violations, none in the touched files (re-checked by orchestrator: phpcs on the 3 admin files + probe exits 0). Origin not investigated.

Probe executed against the Local site: 32/32 checks OK, exit 0, no API calls. Command (Local's PHP 8.4 + bundled WP-CLI, run from app/public):
`LD_LIBRARY_PATH=$B/shared-libs:$B/lib $B/bin/php -c $R/conf/php/php.ini -d mysqli.default_socket=$R/mysql/mysqld.sock /opt/Local/resources/extraResources/bin/wp-cli/wp-cli.phar --path=<app/public> eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-image-refresh.php`
with `B=~/.config/Local/lightning-services/php-8.4.28+4/bin/linux`, `R=~/.config/Local/run/CfCKa1stD`.

Pending: 4.5 (manual browser checklist, user), 5.2 (PR description note).

---
