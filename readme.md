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
