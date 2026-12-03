# CLAUDE.md

The WordPress plugin `mettr` (mettr is always lower case), with
WooCommerce and WooCommerce Subscriptions. Part of the mettr project
folder (`~/Projects/mettr`): the app is `../www` (read its CLAUDE.md and
`docs/spec.md`, section 6, for what an SDK does); `../laravel` is the
reference for what a server SDK sends, `../php` the plain PHP client.

- Public, GPL-2.0-or-later (as WordPress). Repo `mettrhq/mettr-wordpress`.
  Meant for the wordpress.org directory: `readme.txt` is its format, and
  the zip is `composer package` (`git archive`, `.gitattributes` leaves out
  everything but the plugin).
- Runs on customers' sites: PHP 7.4+, WordPress 6.0+, no Composer
  dependencies at run time (the plugin is `mettr.php`, `uninstall.php` and
  `includes/`, loaded with `require_once`). Sends through `wp_remote_post`
  (no redirects, TLS verified, 3 s) at `shutdown`, after
  `fastcgi_finish_request` where there is one. Never throws into the site.
- WordPress coding standards (`phpcs.xml.dist`: WordPress, PHPCompatibilityWP
  from 7.4); escape on output, sanitize the settings, text domain `mettr`.
- `Plugin` takes what it asks of PHP itself (exit, the body, the status,
  the last error, finishing the response) as a `$runtime` array, so tests
  replace them; nothing else is mocked but WordPress, through Brain Monkey.
- `sdk-contract.json` is a copy of the app's `resources/sdk-contract.json`;
  `tests/CoreTest.php` holds `Contract` to it. Copy it again when the app's
  changes.
- Gates: `composer lint`, `composer test` (100% of statements, checked by
  `bin/coverage-check.php`; pcov needs `pcov.directory=.`, set in the
  script). CI also lints every file on PHP 7.4 to 8.4.
- Released by the user: a tag, then the zip to wordpress.org's SVN. The
  version is in `mettr.php` (header and `METTR_VERSION`), `readme.txt`
  (Stable tag) and `tests/bootstrap.php`. Never publish.

## Working with the user

Same rules as the app: reply in Russian; code, docs and commits in English;
never `git push` or publish; commit on `main` after each logical block,
Conventional Commits, no Claude attribution; Edit tool for edits.
