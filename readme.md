# iLoveIMG

Optimize your website images and improve page load speed. Compress images while maintaining sharp quality for a faster, more efficient website.

## Description

**iLoveIMG Image Compressor & Optimizer** is a powerful and easy-to-use plugin designed to help you speed up your website by compressing and optimizing images in your WordPress media library. Trusted by millions, this plugin ensures that your images—JPG, PNG, and GIF—are compressed without losing sharpness, improving your website's performance and SEO.

### Key Features:

- **Lossy Compression**: Achieve maximum compression while maintaining image quality.
- **Auto-Compression**: Automatically compress every image uploaded to your media folder.
- **Bulk Optimization**: Compress all images in your library with a single click.
- **Support for Popular Formats**: Compress JPG, PNG, and GIF formats for better site performance.
- **Resize Images**: Scale down large images with maximum width and height settings during compression.

### Additional Benefits:

- **Improve SEO**: Faster image load speeds improve your site's ranking on search engines.
- **Watermark Option**: Compatible with our watermarking plugin to protect your images from theft.
- **eCommerce Ready**: Fully compatible with WooCommerce, NextGen Gallery, and other eCommerce plugins.
- **Privacy-Focused**: No data is stored or collected, and the plugin complies with GDPR regulations.
- **Freemium Service**: Free to use with up to 2500 monthly credits. Upgrade to [Premium](https://iloveapi.com/pricing) for more credits or buy a [prepaid package](https://iloveapi.com/pricing).

Optimize your website’s visual assets with iLoveIMG to improve page load speed and user experience across all devices.

## Installation

### From the WordPress Admin Panel:
1. Navigate to **Plugins > Add New**.
2. Search for "iLoveIMG" and click **Install Now**.
3. After installation, activate the plugin from your **Plugins page.**

### Manual Installation:
1. Upload the `iloveimg` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to the plugin settings page and create a free account or log in with an existing iLoveAPI account.
4. Configure the settings as per your requirements.

## Frequently Asked Questions

### Can I use the plugin for free?
Yes, free users have up to 2500 credits per month. Once you reach this limit, you will need to wait until the next month or purchase credits.

### Can I make a one-time payment?
Yes, you can buy a prepaid package that never expires.

### What happens to my original images?
iLoveIMG automatically replaces the original images with optimized versions after compression.

### Do I need coding skills to use iLoveIMG?
No coding skills are required. The plugin is designed to be user-friendly for everyone.

### Which image formats are supported?
You can compress images in JPG, PNG, and GIF formats.

### Is there an API available?
Yes, the plugin is powered by the iloveAPI, which you can integrate into your own apps. Learn more about our [API for developers](https://iloveapi.com).

### How do you ensure the privacy of my images?
We comply with the European Data Privacy Regulation (GDPR). All uploaded files are encrypted and automatically deleted after processing. For more details, refer to our [Privacy Policy](https://www.iloveimg.com/help/privacy) and [Terms and Conditions](https://www.iloveimg.com/help/terms).

## Development setup

**`vendor/` and the compiled assets (`assets/css/app.min.css`, `assets/js/main.min.js`) are NOT committed to the repository.** CI builds them from the committed lockfiles and ships exactly that artifact — what is tested is what ships.

```sh
composer install    # installs PHP dependencies from the committed lockfile
npm ci               # installs JS dependencies from the committed lockfile
npm run build        # compiles assets with gulp (output goes to assets/css and assets/js)
```

If you activate the plugin before running `composer install` and `npm run build`, WordPress shows error notices asking you to run them. This is expected: `vendor/` and the compiled assets are generated, not committed.

> `composer.lock` and `package-lock.json` are committed intentionally: CI (`npm ci`, `composer audit --locked`) depends on them.

### Plugin version sent to the iLoveIMG API

Every request to the iLoveIMG API carries a `v` parameter that identifies the client as `<plugin-slug>.<plugin-version>`, e.g. `iloveimg-wp-compress.3.0.0`. It reflects the version of **this plugin** (not of the `iloveimg-php` SDK) and names the project explicitly, so the API can tell which plugin and version is calling. The sibling plugins use the same format with their own slug (`ilovepdf-wp.X.Y.Z`, `iloveimg-wp-watermark.X.Y.Z`).

- The value is built in `ilove-img-compress.php` from `Ilove_Img_Compress_Plugin::VERSION` (`ILOVE_IMG_COMPRESS_API_CLIENT_VERSION = 'iloveimg-wp-compress.' . Ilove_Img_Compress_Plugin::VERSION`).
- Direct calls to `api.ilovepdf.com/v1/user` (login and register in `admin/Ilove_Img_Compress_Serializer.php`, account data in `admin/Ilove_Img_Compress_Plugin.php` and `admin/views/account.php`) add `v` themselves.
- Calls made through the `ilovepdf/iloveimg-php` SDK (compress tasks) use `Iloveimg::setClientVersion()`. **This method is not in the upstream SDK**: the SDK hardcodes `v` as `php.X.Y.Z`. It is added by `patches/iloveimg-php-client-version.patch`, which [`cweagans/composer-patches`](https://github.com/cweagans/composer-patches) applies on every `composer install` (local and CI), so the shipped `vendor/` already contains the patched SDK. `composer-exit-on-patch-failure` is on, so a build fails if the patch stops applying. The bootstrap sets a default, and each Process class re-sets it right before creating a task, because the SDK class (and its static) is shared with sibling iLove plugins when several are active.

When updating `ilovepdf/iloveimg-php` (it is required as `dev-master`, so **any** `composer update` that touches it can move it to a new commit and must be checked):

1. Run `composer update ilovepdf/iloveimg-php` and check the output says `Applying patches for ilovepdf/iloveimg-php`.
2. If the patch fails, regenerate it against the new SDK version: replace every live `self::VERSION` used as `v` with `self::getClientVersion()` (in `Iloveimg.php` and `ImageTask.php`) and keep the `setClientVersion()` / `getClientVersion()` methods in `Iloveimg.php`.
3. If the upstream SDK ever ships its own way to set the client version, drop the patch and `cweagans/composer-patches`, and call the upstream method instead.

### Release checklist: version number

On every release, bump the version in all of these places so they match:

- `ilove-img-compress.php`: the `Version:` header, and `Ilove_Img_Compress_Plugin::VERSION` in `admin/Ilove_Img_Compress_Plugin.php`.
- `readme.txt`: `Version:` and `Stable tag:`, plus a new entry in the changelog.
- `composer.json`: `version`.
- `package.json`: `version`.
