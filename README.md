# mettr for WordPress

Sends a WordPress site's page views, crawlers, 404s, fatal errors, sign-ins
and WooCommerce revenue to [mettr](https://mettr.app), as they happen.
WordPress 6.0+, PHP 7.4+. No dependencies.

## Install

Upload `mettr.zip` under Plugins, Add New, Upload Plugin (or unzip it into
`wp-content/plugins/mettr`) and activate it. Then Settings, mettr: paste the
site's keys (mettr, site settings, "Tracking").

The secret key can live in `wp-config.php` instead, out of the database:

```php
define( 'METTR_SECRET_KEY', 'sk_...' );
define( 'METTR_PUBLIC_KEY', 'pk_...' );
```

It sends nothing on a site whose environment type is `local` or
`development`; `define( 'METTR_ENABLED', true );` turns it on there,
`false` turns it off anywhere.

## What it sends

- **Page views, navigation, scroll depth, time on page, Web Vitals,
  JavaScript errors and who is online**, from mettr's script, added to every page's `<head>`. The
  script and its events go through `/_live` on your own domain, so ad
  blockers mostly let them through and each event carries the visitor's
  address and their WordPress user id.
- **Crawler visits** (`crawl`): search engines, AI crawlers, SEO tools and
  link previews never run a script; the plugin sees them on the server,
  with the page and its status.
- **404s** and **fatal errors**, the latter by their class only, never the
  message; each with the page the visitor came from (the `Referer` header),
  so mettr tells a broken link on your own site from a scanner's guess.
- **Response times** of 5% of requests, by what WordPress served
  (`single:post`, `archive:product`, `front-page`, `rest`, ...).
- **Sign-ins and sign-ups** (`login`, `signup`), as the user's.
- **Calls to your MCP server** (`mcp.connect`, `mcp.tool`, `mcp.resource`,
  `mcp.prompt`): with the MCP Adapter, or any MCP server on the REST API,
  each call an AI assistant makes, with the tool's, resource's or prompt's
  name, the assistant, how it ended (a 401 from the REST API's auth
  included) and how long it took. Never the arguments, the answer, an
  error's message, or the assistant's address or user agent; the session
  only as a hash. Such a request sends no crawl or timing. Read with Pro.
- **WooCommerce**: `add_to_cart`, every paid order as revenue before tax
  (once, however many hooks fire), refunds as negative revenue, and
  WooCommerce Subscriptions' subscriptions for MRR, ARR and churn. Orders
  and subscriptions are the customer's (their user id), never the request's
  visitor: a payment gateway's webhook often marks an order paid.

Each can be turned off under Settings, mettr. Administrators are left out
by default. Paths listed under "Paths that send nothing" (`/up` already)
send nothing.

Events leave in one batch at the end of the request, after the page has
gone to the visitor where PHP can say so (PHP-FPM, LiteSpeed).

## Your own events

```php
mettr_event( 'newsletter', array( 'list' => 'weekly' ) );
```

Props are flat: up to 30, each a string, number, boolean or null.

## Behind a proxy

The visitor's address is read from `CF-Connecting-IP` only when the request
came from Cloudflare's own ranges. Behind a proxy of your own, tick "Read
the visitor's address from X-Forwarded-For"; never otherwise, as anyone can
send that header.

Behind Cloudflare, visitors are placed where it says they are: the country,
and the city once the zone adds visitor location headers. With a Worker in
front of the site that hands the place on (`withPlace` of
`@mettr/cloudflare`), set `METTR_WORKER` to `true` in `wp-config.php`.

## Development

```bash
composer install
composer lint      # WordPress coding standards, PHP 7.4 compatibility
composer test      # PHPUnit with Brain Monkey, 100% coverage
composer package   # mettr.zip of the last commit, as WordPress installs it
```

## License

GPL-2.0-or-later, as WordPress.
