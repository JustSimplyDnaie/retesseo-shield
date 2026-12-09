=== Retesseo Shield - Antispam, privacy and cookies ===
Contributors: justsimplydnaie
Tags: antispam, cookie consent, gdpr, consent log, webp
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2026.12.11
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

*Shields* your WordPress site from spam, and helps *shield* you from cookie-law trouble with logged consent.

== Description ==

Retesseo Shield — a Retesseo project (https://retesseo.com), open source, maintained by JustSimplyDnaie (https://dnaie.com).

Retesseo Shield *shields* your WordPress site from spam — and helps *shield* you from the cookie-law and GDPR kind of trouble, with consent that's asked properly and logged, so you can show it was. Not legal advice.

Shield covers five things a small site usually needs five plugins for. It sends nothing to any outside service.

= Antispam =
* Adds a signed time stamp and a hidden field to every form. Field names are random per site.
* Scores messages with built-in rules plus your own phrases.
* Checks comments, WooCommerce reviews, WordPress and WooCommerce sign-ups, Contact Form 7, WPForms and Elementor Pro forms.
* Never checks sign-in or checkout, and never holds staff.
* Caught messages wait 30 days in a spam folder. "Not spam" releases them.
* Your own forms can use the `sss_shield_check` filter.

= Cookie consent and consent log =
* Holds back known trackers until the visitor agrees: Google Tag Manager / Analytics / Ads, Microsoft Clarity, Jetpack Stats, Hotjar, the Meta, TikTok, LinkedIn, Pinterest and Snapchat pixels, HubSpot, and your own patterns.
* The Microsoft Clarity plugin's server-side event collection only runs for visitors who accepted analytics.
* Embedded maps and videos show a "Show map / Show video" placeholder in the same frame until allowed.
* Equal "Accept all" and "Reject all" buttons, plus choices per category. Follows the site's light or dark mode. Three positions, or an embeds-only mode with no banner.
* Google Consent Mode v2, Global Privacy Control, and WooCommerce order attribution only with marketing consent.
* The consent log keeps a random ID, the choice, the time, a shortened IP address, the country and the policy revision for each choice. It has filters, totals and a CSV export.
* Editing the privacy or cookie policy page asks everyone again.
* Imports SureCookie's consent log and carries visitors' earlier SureCookie choices over.

= Policies =
* Uses the site's own privacy and cookie pages, or another site's policies. With another site's policies, /privacy/ and /cookie-policy/ redirect there.
* Optional "Back to ..." button for visitors who came from a given site.
* Shortcodes: `[sss_cookie_settings]` and `[sss_cookie_table]`.

= Hardening =
* Keeps user names private from visitors: REST user list, ?author=N, users sitemap and oEmbed author.
* XML-RPC off, limited (no multicall or pingbacks; Jetpack keeps working) or on.

= Speed =
* Theme CSS and JS addresses carry the file's modification time (cache-busting by file time).
* "Clear caches" button and top-bar item: object cache, Elementor CSS, common page-cache plugins and the Cloudflare plugin.
* WordPress's emoji script switched off.
* HubSpot and Microsoft Clarity start after the first interaction, and still wait for consent.
* WebP copies of uploaded PNG and JPEG images are served on pages. Originals are never changed.

= WP-CLI =
`wp shield status | set <part> < json | reask | clear-caches | images build|status|clean | import-surecookie`

== Installation ==

1. Upload the `retesseo-shield` folder to `/wp-content/plugins/`, or install the zip from Plugins → Add New → Upload.
2. Activate the plugin.
3. Open Retesseo Shield in the admin menu. Antispam and hardening work straight away. Switch on cookie consent, delayed trackers and WebP copies where you need them.

== Frequently Asked Questions ==

= Does it send data anywhere? =
No. Everything stays in your site's database.

= Does the consent banner work with page caching? =
Yes. The visitor's choice is applied in the browser, and the antispam stamp is refreshed from a REST route that is never cached.

= Which image libraries does WebP need? =
Imagick with WebP support, or GD with imagewebp().

== Changelog ==

= 2026.12.11 =
* First public release.

== No warranty ==

This plugin is provided "as is", with absolutely no warranty of any kind. Use it at your own risk; see the GPL-2.0 licence for the full terms.
