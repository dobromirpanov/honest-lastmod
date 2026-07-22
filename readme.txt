=== Honest Lastmod ===
Contributors: dpanov
Tags: sitemap, lastmod, seo, crawl, freshness
Requires at least: 6.4
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps your last-modified date honest, so your sitemap lastmod and schema dateModified only change when the content actually changes.

== Description ==

Search engines use the last-modified date to decide which pages to re-crawl. When that date changes on every save - even when you only fixed a typo, edited a category, or another plugin re-saved the post - the signal becomes noise.

Honest Lastmod stops WordPress from bumping a post's modified date when the content did not meaningfully change. Because it works on the post's modified date (the value read by the WordPress core sitemap, Yoast, Rank Math, AIOSEO and SEOPress for both sitemap lastmod and schema dateModified), it fixes the signal everywhere at once, without touching any other plugin's sitemap.

Features:

* Holds the modified date when content is unchanged.
* Optional typo tolerance (ignore very small edits).
* Freeze the date on any post.
* One-click "mark as updated now".
* Activity log so you can see exactly what it did.
* No database tables, no front-end code, no dependencies.

== Installation ==

1. Upload the plugin ZIP under Plugins > Add New > Upload Plugin.
2. Activate it.
3. Go to Honest Lastmod > Settings to choose post types.

== Screenshots ==

1. The posts list column showing Held, Bumped and Frozen states.
2. The Activity page with recent decisions.
3. The Settings page.

== Frequently Asked Questions ==

= Does it change how my SEO plugin builds the sitemap? =

No. It only controls the post's modified date. Your existing sitemap plugin keeps building the sitemap; it just reads a more accurate date.

= Will it hide real content updates? =

No. When the content changes, the date is bumped as usual.

== Changelog ==

= 0.1.0 =
* Initial release.
