# Retesseo Shield

> **This repository is archived.** 2026.12.12 is the last public version. It stays available under GPL-2.0-or-later, but it won't get any more updates or security fixes here. If you use it, plan to move to a maintained plugin.

**Retesseo Shield — a [Retesseo](https://retesseo.com) project, open source, developed by [JustSimplyDnaie](https://dnaie.com).**

Retesseo Shield *shields* your WordPress site from spam — and helps *shield* you from the cookie-law and GDPR kind of trouble, with consent that's asked properly and logged, so you can show it was. (Not legal advice.)

Antispam, cookie consent, policies, hardening and speed for WordPress, in one small plugin with no external service.

- **Antispam**: a signed time stamp and a hidden field on every form, plus scored rules. It checks comments, sign-ups, Contact Form 7, WPForms and Elementor forms. Caught messages wait 30 days in a spam folder, so nothing is lost.
- **Cookie consent with a consent log**: trackers and embeds stay blocked until the visitor agrees. Every choice is logged with a shortened IP address. Supports Google Consent Mode v2 and Global Privacy Control.
- **Policy pages**: use the site's own privacy and cookie pages or another site's. Includes redirects, an optional "Back to ..." button and a cookie table shortcode.
- **Hardening**: user names stay private, and XML-RPC can be off, limited or on.
- **Speed**: WebP copies of uploads, cache-busting of theme files by file time, a "Clear caches" button, no emoji script, and HubSpot/Clarity loaded after the first interaction.

Version 2026.12.12 · Licence GPL-2.0-or-later · A [Retesseo](https://retesseo.com) project · Developed by [JustSimplyDnaie](https://dnaie.com)

## Requirements

- WordPress 6.4 or later
- PHP 8.1 or later
- For WebP copies: Imagick with WebP support, or GD with `imagewebp()`
- WP-Cron (or a real cron calling `wp-cron.php`) for background jobs: WebP batches and the daily clean-up

## Install

1. Download the release zip, or clone this repository into `wp-content/plugins/retesseo-shield`.
2. Activate **Retesseo Shield** in Plugins. You can also run `wp plugin install retesseo-shield.zip --activate`.
3. Open **Retesseo Shield** in the admin menu. Antispam, hardening, theme cache-busting and "no emoji script" are on by default. Cookie consent, delayed trackers and WebP copies are off until you switch them on.

## What each part does

### Antispam (Shield → Antispam)

- **Gate**: a short inline script adds two fields to every `POST` form on the page:
  - a signed time stamp (an HMAC made with the site's own WordPress salts, valid from 3 seconds to 3 days old). A fresh stamp is fetched from `/wp-json/sss-antispam/v1/stamp` on first focus, so cached pages keep working.
  - a hidden field that people never see.

  Both field names are random per site, created on first use and stored in the `sss_spam_fields` option.
- **Rules**: built-in phrases (gambling, crypto, SEO offers, link shorteners and similar), link counts, non-Latin script and odd names. Each site can add its own phrases as `score | regex` lines. A message is held at a score of 4.
- **Where it checks**: comments (including WooCommerce reviews), WordPress and WooCommerce sign-ups, Contact Form 7, WPForms and Elementor Pro forms. It never checks sign-in or checkout. Staff (anyone who can `edit_posts`) are never held.
- **Spam folder**: held messages stay 30 days. "Not spam" releases them, and held comments are approved.
- **Your own forms**: `apply_filters( 'sss_shield_check', null, $fields, $where )` returns `['spam' => bool, 'score' => int, 'why' => [...]]`. `$fields` takes `name`, `email` and `message`.

### Cookies and consent log (Shield → Cookies, Shield → Consent log)

- The page's HTML is scanned on its way out:
  - Scripts from known services become `type="text/plain"` until their category is allowed. Known services include Google Tag Manager / Analytics / Ads, Microsoft Clarity, Jetpack Stats, Hotjar, the Meta, TikTok, LinkedIn, Pinterest and Snapchat pixels, and HubSpot. You can add your own patterns.
  - The Microsoft Clarity plugin also sends page events from PHP when a request ends; Shield removes that hook unless the visitor accepted analytics.
  - Embedded Google Maps, YouTube, Vimeo, Instagram, TikTok and Facebook embeds get a "Show map / Show video" placeholder inside the same frame, so the layout doesn't move.
- **Banner**: equal "Accept all" and "Reject all" buttons, plus "Choose" for each category (functional, analytics, marketing). It follows the site's light or dark mode. It can be a corner box, a bottom bar or a centred box. There is also an embeds-only mode with no banner.
- **Signals**: Google Consent Mode v2 defaults and updates, Global Privacy Control, and WooCommerce order attribution only with marketing consent.
- **Consent log**: each choice is stored in `{prefix}sss_consent_log` with a random ID, the choice, the time, a shortened IP (the last IPv4 part is zeroed, IPv6 keeps its first three groups), the country (from Cloudflare's `CF-IPCountry` when present) and the policy revision. The log screen has filters, totals and a CSV export. Records are kept for 730 days by default.
- **Asking again**: editing the privacy or cookie policy page raises the policy revision, and everyone is asked again. You can also do this with a button or with `wp shield reask`.
- **Moving from SureCookie**: its consent log is imported once (IPs shortened), and visitors' earlier SureCookie choices are carried over.
- **Shortcodes**: `[sss_cookie_settings]` (a "Cookie settings" button) and `[sss_cookie_table]` (the cookies in use, by category).
- **Browser API**:
  - `window.SSSConsent.open()`, `.get()`, `.allowed('analytics')`, `.set({...})`.
  - The event `sss:consent` fires when consent is given or changed.
  - Any element with `data-cookie-settings`, or a link to `#cookie-settings`, opens the settings.

### Policies (Shield → Policies)

- **Own pages**: WordPress's privacy page plus a cookie policy page. A draft cookie policy can be started with one click.
- **Another site's policies**: `/privacy/`, `/privacy-policy/`, `/cookies/` and `/cookie-policy/` redirect there, and WordPress's privacy link points there too.
- **Back button**: an optional "Back to ..." button for visitors who came from a given site, either by referrer or by `?from=<param>`. All of these settings start empty.

### Hardening (Shield → Hardening)

- **Private user names**: visitors can't list users through the REST API (in any letter case), use `?author=N` look-ups, or see the users sitemap or the oEmbed author name. Signed-in writers and admins keep full access.
- **XML-RPC**: off, limited (no `system.multicall` or pingbacks; Jetpack keeps working) or on. The automatic setting is limited when Jetpack is active and off otherwise.

### Speed (Shield → Speed)

- **Theme files by file time**: the theme's CSS and JS get `?ver=<file modified time>`, so an edited file reaches browsers and CDNs straight away.
- **Clear caches**: a button and a top-bar item that clear the object cache and expired transients. They also clear Elementor CSS and page caches from W3 Total Cache, WP Super Cache, WP Rocket, SiteGround, Autoptimize, Cache Enabler, WP Fastest Cache, LiteSpeed and the Cloudflare plugin, and move every theme file version on. Other code can hook `sss_clear_caches`.
- **No emoji script**: WordPress's emoji detection script and styles are removed.
- **Delayed trackers**: HubSpot and Microsoft Clarity start on the first scroll, tap, mouse move or key press, or after 7 seconds. With the consent banner on, they still wait for consent.
- **WebP copies**: a `photo.png.webp` file is made beside each uploaded PNG or JPEG, only when it is at least 10% smaller. Images on pages are pointed at the copy, and originals are never changed. New uploads are converted a minute later, and existing ones in background batches.
  - Off for one page view: `?sss-webp=off`.
  - Off everywhere: `define( 'SSS_WEBP_OFF', true );`.

## WP-CLI

```
wp shield status                                         # settings and figures as JSON
wp shield set <spam|consent|policies|hardening|speed> < settings.json   # merge JSON into one part
wp shield reask [--why=<text>]                           # new policy revision: everyone is asked again
wp shield clear-caches                                   # same as the Clear caches button
wp shield images build [--force] [--quality=<50-95>]     # make missing WebP copies
wp shield images status                                  # count copies and bytes saved
wp shield images clean                                   # delete every WebP copy
wp shield import-surecookie                              # copy SureCookie's consent log (skips rows already copied)
```

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `sss_shield_check` | filter | Check your own form: `( null, array $fields, string $where )` |
| `sss_spam_released` | action | A held message was marked "Not spam" |
| `sss_spam_switched` | action | Antispam switched `on` / `off` |
| `sss_antispam_active` | filter | Return `false` to let another plugin handle antispam |
| `sss_consent_services` | filter | Add or change known services (label, category, script and frame patterns, cookies) |
| `sss_consent_applies` | filter | Return `false` to leave a page alone (no banner, nothing held) |
| `sss_clear_caches` | action | Clear your own caches with "Clear caches" |

**Sharing rules between your own sites (optional):** a plugin that manages several sites can call `SSS_Antispam::receive( $rules )` over its own authenticated channel. The call stores shared rules, plus an optional key for fingerprints. It returns the site's queued spam fingerprints (keyed hashes only) and its 30-day totals. Shield never sends anything anywhere by itself.

## Privacy

- **No outside services**: Shield sends no data to any outside service. The consent log, held spam and statistics stay in the site's own database.
- **Visitor's address**: the consent log uses `REMOTE_ADDR`. It uses Cloudflare's `CF-Connecting-IP` header only when `REMOTE_ADDR` is a private or reserved address (a local proxy). The address is shortened before it is stored.
- **Uninstalling**: deleting the plugin removes its settings, consent log table, antispam data and scheduled jobs. WebP copies stay in uploads; run `wp shield images clean` first to remove them.

## Screenshots

| | |
| --- | --- |
| ![Retesseo Shield: cookie banner, with a held map](screenshots/1-banner.png) | ![Retesseo Shield: cookie preferences](screenshots/2-preferences.png) |
| ![Retesseo Shield: overview](screenshots/3-overview.png) | ![Retesseo Shield: antispam, spam folder and settings](screenshots/4-antispam.png) |
| ![Retesseo Shield: cookies and consent settings](screenshots/5-cookies.png) | ![Retesseo Shield: consent log](screenshots/6-consent-log.png) |
| ![Retesseo Shield: policies](screenshots/7-policies.png) | ![Retesseo Shield: hardening](screenshots/8-hardening.png) |
| ![Retesseo Shield: speed](screenshots/9-speed.png) | |

## Credits

Retesseo Shield — a Retesseo project (https://retesseo.com), open source, developed by JustSimplyDnaie (https://dnaie.com).

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE).

## No warranty

This software is provided "as is", with **absolutely no warranty** of any kind, express or implied, including any warranty of merchantability or fitness for a particular purpose. You use it entirely at your own risk. The authors and copyright holders are not liable for any claim, damages, data loss or other liability arising from it or its use. See [LICENSE](LICENSE) for the full terms.
