# Proposal: Send the plugin version to the iLoveIMG / iLovePDF APIs

> Mirror of the sibling `iloveimg-wp-watermark` change `api-client-version` (branch
> `feature/api-client-version`), itself adapted from the `ilovepdf-wp` change
> `ia209875-1549-api-client-version` (PR #105).

## Intent

The APIs cannot tell which version of this WordPress plugin is calling them. Requests made through
the `ilovepdf/iloveimg-php` SDK send `v=php.1.2.0` (the SDK version), and the direct calls to
`api.ilovepdf.com/v1/user` send no version at all. Every iLove WordPress plugin must report its own
version with the agreed format `<plugin-slug>.<plugin-version>`.

## Scope

### In scope
- Send `v=iloveimg-wp-compress.<version>` on every request to the iLoveIMG API (SDK) and to
  `api.ilovepdf.com/v1/user` (register, login, account data).
- Single source of truth for the version in code: the existing `Ilove_Img_Compress_Plugin::VERSION`.
- Make the SDK client version configurable via a Composer patch (the upstream SDK hardcodes it).
- Document the mechanism, the SDK update procedure and the release version checklist.

### Out of scope
- `iloveimg-wp-watermark` (sibling repo): already done in its own `api-client-version` change
  (slug `iloveimg-wp-watermark`). This change is the mirror; no further mirroring required.
- Any change to the API itself.

## Approach

- `ilove-img-compress.php` defines `ILOVE_IMG_COMPRESS_API_CLIENT_VERSION = 'iloveimg-wp-compress.' . Ilove_Img_Compress_Plugin::VERSION`
  and calls `Iloveimg::setClientVersion()` once on load.
- `Ilove_Img_Compress_Serializer` (login, register) sends `v` in the POST body; the two account-data GETs
  (`Ilove_Img_Compress_Plugin`, `admin/views/account.php`) send it as a query arg.
- The SDK is patched with `cweagans/composer-patches` (`patches/iloveimg-php-client-version.patch`)
  to add `Iloveimg::setClientVersion()` / `getClientVersion()`.

### Differences vs. ilovepdf-wp / iloveimg-wp-watermark
`ilovepdf-wp` had to introduce `ILOVE_PDF_VERSION` because its version was a bare literal. Here
`Ilove_Img_Compress_Plugin::VERSION` already exists and is the version constant, so no new version
constant is added (fewer places to keep in sync).

Compared with `iloveimg-wp-watermark`: same SDK revision (`86f93594`), so the watermark patch applies
unchanged (only the example in the docblock is adapted). This repo has no `CHANGELOG.md`, so the
change is documented only in `readme.md`; the `readme.txt` changelog entry is written at release time.

## Affected modules

| Module | Change |
|--------|--------|
| `ilove-img-compress.php` (bootstrap) | New constant, SDK client version set on load |
| `admin/Ilove_Img_Compress_Serializer.php` | `v` in login/register body |
| `admin/Ilove_Img_Compress_Plugin.php`, `admin/views/account.php` | `v` query arg on account-data GETs |
| `composer.json` / `composer.lock` | `cweagans/composer-patches` + patch config |
| `patches/` (new) | `iloveimg-php-client-version.patch` |
| `readme.md`, `.distignore` | Docs; `patches/` excluded from release zip |

## Risks

| Risk | Mitigation |
|------|------------|
| SDK is `dev-master`; a `composer update` may change the patched code | `composer-exit-on-patch-failure: true` fails the install loudly; README lists regeneration steps |
| Release build runs `composer install --no-scripts` | Patches are applied by a Composer *plugin* event listener, not a script, so `--no-scripts` does not skip them — verify in the apply phase |
| Version drift between header, `Ilove_Img_Compress_Plugin::VERSION`, `readme.txt`, `composer.json`, `package.json` | Release checklist in `readme.md` |
| New dependency (`cweagans/composer-patches`) | Composer plugin, install-time only; not loaded at runtime |

## Rollback plan

Revert the branch commits. The API accepts requests without `v`, so removing it has no functional
impact. Remove `cweagans/composer-patches` and run `composer install` to restore the unpatched SDK.
