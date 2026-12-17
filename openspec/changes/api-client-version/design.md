# Design: Send the plugin version to the iLoveIMG / iLovePDF APIs

Mirror of `iloveimg-wp-watermark` (`openspec/changes/api-client-version/design.md`), adapted from
`ilovepdf-wp`; decisions AD-1..AD-4 were already reviewed there and are reused as-is.

## Technical approach

```
ilove-img-compress.php (after vendor/autoload.php)
  ILOVE_IMG_COMPRESS_API_CLIENT_VERSION = 'iloveimg-wp-compress.' . Ilove_Img_Compress_Plugin::VERSION
  Iloveimg::setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION )

admin/Ilove_Img_Compress_Serializer.php  login / register   → body  'v' => ILOVE_IMG_COMPRESS_API_CLIENT_VERSION
admin/Ilove_Img_Compress_Plugin.php      account data GET   → add_query_arg( 'v', ..., url )
admin/views/account.php            account data GET   → add_query_arg( 'v', ..., url )
vendor iloveimg-php (patched)      Iloveimg / ImageTask → 'v' => self::getClientVersion()
```

## Architecture decisions

### AD-1: Format `<plugin-slug>.<version>` — `iloveimg-wp-compress.3.0.0`
Same format as `ilovepdf-wp.3.1.0` (agreed in review there).

### AD-2: Patch the SDK with `cweagans/composer-patches` (^1.7)
Same rationale as ilovepdf-wp: `vendor/` is git-ignored and built by CI; subclassing is not viable
because `self::VERSION` is read in many methods. `composer-exit-on-patch-failure: true`.

### AD-3: Patched SDK keeps its default when unset
`getClientVersion()` returns `self::VERSION` when `setClientVersion()` was never called / set to null.

### AD-4 (new): Reuse `Ilove_Img_Compress_Plugin::VERSION`
This plugin already has a version constant; adding `ILOVE_IMG_COMPRESS_VERSION` would create one more
value to keep in sync. The client-version constant is defined after the autoloader, before any hook
runs, so every consumer sees it.

### AD-5 (from manual testing): Set the client version right before each SDK task
`iloveimg-wp-compress` and `iloveimg-wp-watermark` both ship the patched SDK, but PHP loads the
`\Iloveimg\Iloveimg` class once, so `$clientVersion` is a single process-wide static. Each plugin's
bootstrap call overwrites the other's: with both active, the last plugin loaded wins (verified: compress
SDK calls reported `iloveimg-wp-watermark.3.0.0`). Fix: call
`Iloveimg::setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION )` immediately before every
`new *ImageTask(...)` in `admin/Ilove_Img_Compress_Process.php` (Resize + Compress tasks)`. A PHP request runs one task flow at a time, so this is enough.
The bootstrap call stays as the default for any other SDK use. Alternative rejected: a per-instance
version in the patch — more robust but diverges further from upstream and must change in both repos.

## Patch contents (`patches/iloveimg-php-client-version.patch`)
Copied from `iloveimg-wp-watermark` (same SDK ref `86f93594`; dry-run applies cleanly); only the
docblock example changes to `iloveimg-wp-compress.3.0.0`.
- `src/Iloveimg.php`: `private static $clientVersion = null`, `setClientVersion(?string): void`,
  `getClientVersion(): string`; `getUpdatedInfo()` uses `self::getClientVersion()`.
- `src/ImageTask.php`: every live `self::VERSION` used as `v` → `self::getClientVersion()`
  (start, next, upload, uploadUrl, download, execute, deleteFile, listTasks). The commented-out
  line is left untouched.

## Files changed

| File | Action |
|------|--------|
| `admin/Ilove_Img_Compress_Process.php` | Modified |
| `ilove-img-compress.php` | Modified |
| `admin/Ilove_Img_Compress_Serializer.php` | Modified |
| `admin/Ilove_Img_Compress_Plugin.php` | Modified |
| `admin/views/account.php` | Modified |
| `composer.json`, `composer.lock` | Modified |
| `patches/iloveimg-php-client-version.patch` | Created |
| `readme.md`, `.distignore` | Modified |
