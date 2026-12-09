=== Verlo - AI SEO Article Publisher ===
Contributors: verlo
Tags: seo, content, publishing, articles, faq schema
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.1.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

SEO articles planned by AI and approved by you, published as native blocks with SEO fields and FAQ schema.

== Description ==

Verlo plans, writes and edits your SEO articles at app.verlohub.com. This plugin does one job: it receives the finished, approved articles and creates or updates the post on your WordPress site.

* **Native blocks.** Articles open in the block editor as real blocks, with no "convert to blocks" step.
* **SEO fields filled in.** The SEO title, description and focus keyword are written for Yoast SEO, Rank Math, SEOPress or The SEO Framework, whichever is active.
* **FAQ structured data.** Each article's FAQ is added as schema.org FAQPage data.
* **Updates in place.** When you change an article in Verlo and publish the update, the same post is updated. It is never duplicated.
* **Drafts or live.** You choose in Verlo whether new articles arrive as drafts or go live straight away.
* **Works on any site.** Verlo can send articles to your site, or your site can collect them itself, which works behind firewalls, on staging sites and on private networks.

Every request is signed with your connection key and checked before anything is touched. Nothing else on your site is read or changed.

You need a Verlo account. Verlo is a paid service with a free allowance to try it; the plugin itself is free.

== External services ==

This plugin works only with the Verlo service (https://verlohub.com), run by EXEVE. Nothing is sent until you enter a connection ID and key under Settings, Verlo.

Once connected, the plugin contacts api.verlohub.com when you press a button on that page, when Verlo says an article is waiting, and every few minutes to collect waiting articles. It sends:

* your connection ID and a signature made with your connection key
* your site address and the plugin version
* the names, addresses (slugs) and post counts of your post categories, and which one is the default
* for each delivered article, the post number and address, or the error if it failed

When Verlo tests a connection, the plugin answers with its version, your WordPress version and which SEO plugin is active.

Terms: https://verlohub.com/terms
Privacy policy: https://verlohub.com/privacy

If an article has a featured image, your site downloads it from images.pexels.com (Pexels), which receives your server's request for that file. Terms: https://www.pexels.com/terms-of-service/ Privacy: https://www.pexels.com/privacy-policy/

== Installation ==

1. Install and activate the plugin.
2. In Verlo, open your project, then the Connection tab, and create a connection for a WordPress site.
3. In WordPress, open Settings, Verlo, and paste the connection ID and key.
4. Press Send test. When it says Connected, publish an article from Verlo.

== Frequently Asked Questions ==

= Does this plugin write or edit articles? =

No. Writing and editing happen in Verlo. The plugin only receives and publishes.

= What data leaves my site? =

See "External services" above for the full list. Your posts, pages, users and comments are not sent.

= What happens if I uninstall it? =

Verlo's settings are removed. Posts that were published stay exactly as they are.

== Changelog ==

= 2.1.7 =
* The plugin is now listed as "Verlo - AI SEO Article Publisher". No other changes.

= 2.1.6 =
* The author is now shown as Verlo. No other changes.

= 2.1.5 =
* Fixed the layout of the notes on the settings page. Clearer disclosure of what the plugin sends to Verlo.

= 2.1.4 =
* New: when you change an article's category in Verlo and press Send update, the post on your site is moved to that category. This only happens when you ask for it that way; otherwise a post you have already moved is left where it is, and a category your site does not have is never created for it.

= 2.1.3 =
* Fixed: an article now goes into the category chosen in its plan (for example "Money psychology") instead of the WordPress default. The plugin tells Verlo which categories your site has, so the plan can use them. Verlo only files articles under categories that already exist, and creates one only if you allowed that in your Verlo dashboard. If a category you did not allow is wanted, the article stays in your default category and the suggestion is listed under Settings, Verlo for you to approve. A post you have already moved to another category is left where it is.

= 2.1.2 =
* Fixed: articles delivered with 2.1.0 or earlier that show the FAQ data as plain text are repaired automatically once, on this update. The FAQ data moves to the page head and the stray text is removed. Only posts Verlo created are touched.

= 2.1.1 =
* Fixed: the FAQ structured data could appear as plain text in the article. It is now added to the page head instead of the post body. Articles delivered with 2.1.0 or earlier show the fix after their next update from Verlo.

= 2.1.0 =
* A site that collects its articles now collects at once when Verlo says one is waiting, instead of up to five minutes later. Sites on an older version keep working and collect on the usual schedule.

= 2.0.0 =
* Rebuilt as a publisher. Planning, writing and editing moved to Verlo.
* Signed delivery in both directions, with replay protection.
* Collect-or-receive delivery, native blocks, SEO fields, FAQ data and updates in place.
