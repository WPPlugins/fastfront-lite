=== FastFront Lite – Page Cache & Speed Check ===
Contributors: aitoolnavio
Tags: cache, page cache, elementor, performance, lazy load
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast page caching with pre-compressed pages, smarter lazy-loading and a speed check that runs on your own server. Works with any page builder.

== Description ==

FastFront Lite makes WordPress pages arrive faster with almost no setup. Activate it and your pages are cached right away.

Everything runs on your own hosting. FastFront Lite does not send your pages, your visitors' data or anything else to an outside service.

= Page cache =

* Each page is built once and stored as a static file, with a gzip copy (and Brotli where your PHP supports it), so it is never compressed again per visit.
* Stored pages are sent before WordPress loads, using the standard `advanced-cache.php` drop-in. If your server doesn't allow that, FastFront Lite sends them as soon as it loads instead.
* The cache clears itself when you publish, edit or delete content, approve a comment, change menus, widgets or the theme, or update plugins.
* Logged-in users, visitors with items in a WooCommerce cart, and the cart, checkout and account pages are never cached. You can exclude any other path.
* A "Clear cache" link in the admin bar.

= Images and scripts =

* Lazy-loading for images and iframes that page builders print without it, so images and videos below the first screen load only when needed.
* The large image near the top of each page loads first (no lazy-loading, `fetchpriority="high"`), which helps Largest Contentful Paint.
* Removes the emoji script WordPress adds to every page (optional), and the post embed script (optional).

= Speed check =

Check any page of your site from **Settings → FastFront Lite → Speed check**. Your own server loads the page with and without the cache and shows:

* the time your server needs to build the page, and the time with the cache,
* the compressed page size,
* how many stylesheets and scripts load, whether jQuery loads, and which page builder built the page,
* images in older formats (JPEG, PNG), images without a width and height, and fonts loaded from Google's servers.

= Works with =

Elementor, the block editor (Gutenberg), WPBakery, Divi, Bricks, Beaver Builder, Oxygen, Breakdance, classic themes and WooCommerce.

= FastFront Pro =

Caching makes pages arrive faster. [FastFront Pro](https://fastfrontwp.com/) also makes them lighter, still entirely on your own server:

* removes unused CSS from every page,
* delays non-essential scripts until a visitor interacts,
* Elementor lean mode: replaces jQuery and Elementor's frontend scripts with a tiny built-in runtime,
* converts images to WebP and AVIF, sized per device,
* hosts Google Fonts on your own site,
* prepares every page in advance, and lets Apache or LiteSpeed send pages without running PHP,
* shows real-visitor Core Web Vitals inside WordPress.

FastFront Lite is fully functional on its own and never expires. When you install FastFront Pro, Lite switches itself off and removes its files.

== Installation ==

1. In WordPress, go to **Plugins → Add New**, search for "FastFront Lite" and click **Install Now**, then **Activate**.
2. That's it: page caching is on. Open **Settings → FastFront Lite** to see the cache status, change settings or run a speed check.

Use only one page-cache plugin at a time. If another caching plugin is active, FastFront Lite leaves caching to it and only applies its image tweaks.

== Frequently Asked Questions ==

= Does FastFront Lite use an outside service or CDN? =

No. Pages are cached, compressed and checked on your own server. The plugin makes no requests to any outside server. The speed check only loads pages from your own site.

The "See your score with Pro" button is an ordinary link: if you click it, a new tab opens the free speed check on fastfrontwp.com, run by the makers of FastFront, with your site's address filled in. That check loads your public homepage, as any visitor would. Nothing is sent if you don't click it, and the button isn't shown on local or private sites. Privacy policy: https://fastfrontwp.com/privacy/

= Does it change wp-config.php? =

To send pages before WordPress loads, WordPress needs `define( 'WP_CACHE', true );` in wp-config.php. If that line is missing and the file is writable, FastFront Lite adds it, marked "Added by FastFront Lite", and removes it again when you deactivate the plugin. If the file isn't writable, pages are sent by the plugin instead, which still works.

= Where are cached pages stored? =

In `wp-content/cache/fastfront-lite/`. The folder is deleted when you deactivate the plugin.

= Is it safe with WooCommerce? =

Yes. Cart, checkout and account pages are never cached, and visitors with items in their cart always get fresh pages. Stock changes clear the cache.

= My page has a form. Will it keep working? =

Yes. Pages are rebuilt every 10 hours by default, before the security tokens used by most forms expire. You can change this under Settings.

= How do I stop one image from being lazy-loaded? =

Add the class `no-lazy` to it.

= How do I check that a page is cached? =

Open the page in a private browser window and look at the response headers: `X-FastFront-Lite: HIT` means it came from the cache. The page's HTML also ends with a "Page cached by FastFront Lite" comment.

= Can I use it with WP Rocket, LiteSpeed Cache or another caching plugin? =

Run only one page cache. FastFront Lite detects common caching plugins and turns its own page cache off while they are active.

= What happens when I upgrade to FastFront Pro? =

Install and activate FastFront Pro. FastFront Lite detects it, switches itself off and removes its cache files and drop-in. You can then delete Lite.

== Screenshots ==

1. Dashboard: cache status, stored pages and one-click cache clearing.
2. Speed check: server time with and without the cache, and what slows the page down.
3. Settings: page cache, lazy-loading and script options.
4. Comparison of FastFront Lite and FastFront Pro.

== Changelog ==

= 1.0.0 =
* First release: page cache with pre-compressed pages and early delivery, automatic cache clearing, lazy-loading, main image first, emoji and embed script removal, and a speed check that runs on your own server.
* "See your score with Pro" opens the free check on fastfrontwp.com for your site. Nothing is sent unless you click it.
* After the first speed check where the cache makes a page at least twice as fast, FastFront Lite asks once for a review. Either answer hides it for good.

== Upgrade Notice ==

= 1.0.0 =
First release.
