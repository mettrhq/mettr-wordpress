=== mettr ===
Contributors: mettr
Tags: analytics, realtime, woocommerce, crawlers, privacy
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live analytics with no delay: who is on your site right now, what they do, where they came from and what broke.

== Description ==

mettr shows who is on your site right now, which pages they read, where they came from and what broke, the moment it happens. This plugin connects a WordPress site to it.

* Page views, sources, scroll depth, time on page, Web Vitals, JavaScript errors and who is online, from mettr's script, served from your own domain so ad blockers mostly let it through.
* Crawler visits: search engines and AI crawlers (GPTBot, ClaudeBot, PerplexityBot and more), which never run a script, seen on the server with the page and its status.
* 404s and fatal errors, the errors by their class only.
* Response times of a sample of requests, by what WordPress served.
* Sign-ins and sign-ups.
* Calls AI assistants make to the site's MCP server (the MCP Adapter, or any MCP server on the REST API): the tool, resource or prompt, the assistant, how the call ended and how long it took, never what it carried. Read with mettr's Pro plan.
* WooCommerce: added to cart, paid orders and refunds as revenue, and WooCommerce Subscriptions' subscriptions for MRR, ARR and churn.

No cookies are set and no address is kept: mettr counts a visitor by a hash that changes every day.

= Third-party service =

The plugin sends the events above to mettr (https://mettr.app), which needs an account. With the script on, visitors' browsers load it from your own site, which fetches it from https://mettr.app/script.js once an hour. See mettr's terms (https://mettr.app/terms) and privacy policy (https://mettr.app/privacy).

== Installation ==

1. Install and activate the plugin.
2. In mettr, add the site and copy its keys (site settings, Tracking).
3. In WordPress, Settings, mettr: paste both keys and save.

The secret key can be set in wp-config.php instead: `define( 'METTR_SECRET_KEY', 'sk_...' );`

Nothing is sent from a site whose environment type is local or development, unless wp-config.php says `define( 'METTR_ENABLED', true );`.

== Frequently Asked Questions ==

= Does it need a cookie banner? =

mettr sets no cookies and keeps no IP address. Ask your own counsel about your site.

= Can I send my own events? =

Yes: `mettr_event( 'newsletter', array( 'list' => 'weekly' ) );`

= Are administrators counted? =

Not by default: "Leave out administrators" is on.

= Does it slow the site down? =

The script is small and deferred. The server's events leave in one request at the end, after the page has gone to the visitor where PHP allows it.

== External services ==

This plugin connects the site to mettr (https://mettr.app), a hosted analytics service, and does nothing without its keys.

* The browser script is loaded from https://mettr.app/script.js, served through the site's own /_live path. It sends page views, the page's address and referrer, scroll depth, time on page, Web Vitals, the page's JavaScript errors and presence; it sets no cookies.
* The server sends to https://mettr.app/api/v1/events, with the site's secret key: those browser events, crawler visits, 404s, fatal errors by class, response times, sign-ins and sign-ups with the WordPress user id, and WooCommerce carts, orders, refunds and subscriptions with their amounts. The visitor's IP address and user agent go with each event so mettr can place the visitor; mettr does not store the address; behind Cloudflare, so does the place Cloudflare gives for the visitor (country, region, city, time zone). A 404 or a fatal error also carries the page the visitor came from (the Referer header), which mettr strips of tokens and signatures before keeping it.
* Calls to the site's MCP server go to the same address: the method's kind, the tool's, resource's or prompt's name, the assistant's name and version, the protocol version, the outcome, the HTTP status of a refusal, the JSON-RPC error code, the time taken, the WordPress user id and a SHA-256 hash of the MCP session. Never the call's arguments, its answer, an error's message, or the assistant's IP address or user agent.

Data is sent only once the keys are set, and never from a local or development site. Terms of service: https://mettr.app/legal/terms. Privacy policy: https://mettr.app/legal/privacy.

== Changelog ==

= 0.1.0 =
* First release.
