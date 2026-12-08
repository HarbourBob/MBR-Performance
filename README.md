# MBR Performance

Granular, transparent WordPress performance optimisation — full page caching with cache
preloading and optional per-member caching, a Memcached object cache, plus individual control
over core features, scripts, styles, fonts, images, preloading, the database, WooCommerce and
multisite.

Free, GPL-licensed, self-hosted. No telemetry, no CDN dependency for the plugin's own assets, and
no account to sign up for.

**Current version:** 2.3.2
**Requires:** WordPress 5.9+ · PHP 7.4+
**Tested to:** WordPress 7.0
**Licence:** GPLv2 or later

---

## What it does

Most performance plugins offer a single "optimise" button and hope for the best. MBR Performance
does the opposite: several dozen individual optimisations, each clearly labelled, each off by
default, grouped into tabs so you can enable exactly what your site needs and nothing it doesn't.

If something changes unexpectedly, you always know which switch caused it.

### Full page caching (new in 2.0.0)

The finished HTML of each page is written to disk and served to subsequent visitors instead of
being rebuilt. Three serving tiers, fastest first:

| Tier | What runs | Typical cost |
|---|---|---|
| Static (`.htaccess`) | Nothing — Apache or LiteSpeed reads the file off disk | Microseconds |
| Drop-in (`advanced-cache.php`) | PHP starts, WordPress does not | A few milliseconds |
| In-WordPress fallback | WordPress loads, theme and main query do not | Slower, but still a large win |

Each tier degrades to the next. No configuration produces an error page rather than a cache miss.

- **Targeted purging.** Editing a post clears that post, the front page, the blog index, every term
  across every taxonomy, the post type archive, the author archive, the date archives and the
  adjacent posts — plus the first twenty paginated pages of each. Not the whole cache.
- **Query-string normalisation.** Around twenty analytics and ad-click parameters (`utm_*`,
  `fbclid`, `gclid`, `mc_cid`, `msclkid`…) are stripped before lookup, so a campaign link hits the
  same entry as the clean URL. This is usually the difference between a 90% hit rate and a 20% one.
- **Pre-compressed gzip copies** written alongside each page, so the server never compresses
  identical bytes twice.
- **`X-MBR-Cache` debug headers** reporting `HIT`, `MISS` or `BYPASS` — and for a bypass,
  `X-MBR-Cache-Reason` naming the specific rule responsible.
- **Never caches** logged-in visitors (unless member caching is on — see below), any page that
  emits a `Set-Cookie` header, password-protected
  posts, previews, search results, the WooCommerce cart/checkout/account pages, or anything marked
  with `DONOTCACHEPAGE`.
- **Refuses to run** alongside another page cache, naming the plugin responsible.
- **Stampede protection** (new in 2.3.0). When several visitors ask for a page that has just been
  cleared, the first rebuilds it and the rest wait briefly and are served the new copy — in testing,
  30 simultaneous visitors caused one rebuild instead of eight.

### Cache preloading (new in 2.3.0)

Without preloading, a cleared page is rebuilt by whoever asks for it first — very often a search
engine, which then measures the slow version. Preloading rebuilds pages in the background instead.

- **Runs when it matters.** A full pass about 20 seconds after caching is switched on or the whole
  cache is cleared; the edited post and the pages that list it about 10 seconds after a save; pages
  past their Cache Lifetime; and on demand with **Preload Now**, which only fills gaps.
- **Uses your sitemap.** Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework and
  WordPress core sitemaps are detected; without one, published content is used. Already-cached pages
  are skipped.
- **Gentle on shared hosting.** One page at a time, a configurable pause, short background batches
  with a lock, and a two-minute health check that restarts anything stalled.
- **Copes with fussy hosts.** **Test Preloading** shows which kinds of request your server accepts.
  Where bot protection drops browser-like requests from the server itself (SiteGround's does),
  preloading falls back to WordPress's own user agent automatically.

### Caching for logged-in members (new in 2.3.2)

Off by default. With **Cache Pages for Members** on, each logged-in member gets their own cached copies
of the pages they visit, so their second visit to a page is served from the cache. Like WP Rocket's User
Cache, for membership, course and recipe sites.

- **Never shared.** Copies are per login session, filed under a keyed hash of the member's whole login
  cookie and written only after WordPress has verified it. A forged cookie, or one from another
  session, finds nothing. Anyone who can edit posts is never cached.
- **Nonce-safe.** A copy lasts at most 10 hours — less than a WordPress nonce's life — so every form and
  button on it keeps working.
- **Cleared when it matters.** All of a member's copies go when they submit anything, log in or out, or
  their profile, role, user meta or Paid Memberships Pro level changes. Editing a page clears every
  member's copy of it. `do_action( 'mbrpe_purge_member_cache', $user_id )` does it from your own code.
- **Debuggable.** `HIT-MEMBER` / `MISS-MEMBER`, plus `X-MBR-Cache-Note` naming what last cleared a
  member's copies.

### Object cache — Memcached (new in 2.2.0)

Page caching saves finished pages; the object cache saves the database results WordPress builds them
from, in Memcached, so they aren't fetched again on every request. It speeds up everything a page cache
can't serve — logged-in visitors, wp-admin, WooCommerce carts and checkout, search, AJAX and REST.

- **Set up from the Cache tab.** Enter the IP address and port, press **Test Connection**, tick
  **Enable Object Cache** and save. `wp-content/object-cache.php` is installed for you and removed again
  when you switch it off or deactivate.
- **Tested before it's trusted.** The server is checked before the cache switches on, and pointing a
  running cache at an address that doesn't answer keeps the working server.
- **Never takes the site down.** If the PHP extension is missing or Memcached stops answering, it carries
  on from memory, exactly as WordPress does with no object cache. On a single site, transients go back to
  the database meanwhile.
- **Nothing stale after an outage.** A change saved while Memcached was unreachable triggers one flush on
  reconnect. Each switch-on starts a fresh key space.
- **Plays well with others.** Flushes clear only this site's keys, so a shared Memcached is safe, and
  another plugin's `object-cache.php` is never overwritten.
- **Passes WordPress core's object-cache test suite**, on single sites and multisite.

### Everything else

- **Core** — emojis, embeds, dashicons, heartbeat, revisions, REST hardening, HTML minification
- **JavaScript** — defer/async, footer moves, jQuery control, minify, combine, delayed execution,
  Script Modules and Interactivity API support (WP 6.5+)
- **CSS** — Used CSS Mode A (per page, originals deferred) and Mode B (per template, analysed
  sheets removed), async loading, minify, combine, paste-in Critical CSS, `content-visibility: auto`
  for off-screen sections (new in 2.2.0) with per-section estimated heights (new in 2.3.1)
- **Fonts** — self-hosting with auto-download, metric-matched fallback faces that stop font-swap layout
  shift (new in 2.2.0), subsetting, preloading, `font-display` strategies
- **Images** — WebP and AVIF conversion with bulk converter, automatic dimensions, lazy loading
- **Preloading** — DNS prefetch, preconnect, speculative loading, hover prefetch
- **Database** — revisions, transients, spam, orphaned metadata, table optimisation
- **Diagnostics** — Performance Doctor, self-hosted Real User Monitoring (LCP/CLS/INP) with automatic
  sampling and an hourly in-database roll-up that never touches `wp_options` (new in 2.3.1), conflict
  detection, orphaned media, OPcache status and flushing (new in 2.1.0)

---

## Installation

Download the latest ZIP from [littlewebshack.com](https://littlewebshack.com/mbr-performance/),
then in WordPress: **Plugins → Add New → Upload Plugin**.

Or clone into `wp-content/plugins/`:

```bash
git clone https://github.com/HarbourBob/mbr-performance.git
```

Settings live under **MBR Performance** in the admin toolbar. A 54-page user guide (PDF) is bundled
in the ZIP.

### Enabling page caching

Tick **Enable Page Caching** on the Cache tab and save. That installs `advanced-cache.php` and adds
`WP_CACHE` to `wp-config.php` for you; both are removed again when you switch caching off or
deactivate the plugin.

`wp-config.php` is copied to `wp-config.php.mbrpe-backup` before it is first touched, and the edited
file is syntax-checked before being written — if it doesn't parse, the original is left alone. The
same applies to `.htaccess`.

If your host makes `wp-config.php` read-only, the Cache tab says so and shows the one line to add by
hand. Until then caching still works, just on the slower tier.

### Enabling the object cache

You need a Memcached server — most hosts that offer one switch it on from the control panel (on
SiteGround: Speed → Caching → Memcached) — and the PHP `memcached` extension. Then, on the Cache tab,
fill in the IP address and port, press **Test Connection**, tick **Enable Object Cache** and save.

Optional overrides in `wp-config.php`:

```php
define( 'MBRPE_MEMCACHED_HOST', '127.0.0.1' );   // or the path to a Unix socket
define( 'MBRPE_MEMCACHED_PORT', 11211 );
define( 'MBRPE_OBJECT_CACHE_DISABLED', true );   // emergency off switch: runs from memory only
```

---

## Updates

Self-hosted. The plugin checks a manifest at
`raw.githubusercontent.com/HarbourBob/mbr-updates/main/mbr-performance.json` and downloads releases
from littlewebshack.com. Every release ZIP is SHA-256 checksummed in the manifest and verified
before installation.

---

## Development

```
mbr-performance.php              bootstrap, constants, update checker
includes/
  mbrpe-bootstrap.php            module loading, defaults, migrations, activation
  class-admin.php                settings screen, tab dispatch, sanitisation
  class-page-cache.php           cache engine — cacheability, buffering, storage
  class-page-cache-dropin.php    drop-in installer, WP_CACHE, compiled config
  class-page-cache-purge.php     purge events and related-URL resolution
  class-page-cache-rules.php     .htaccess rules and Nginx snippet
  class-page-cache-preload.php   cache preloading — page list, background worker, request styles
  class-opcache.php              OPcache status, flush and invalidation helpers
  class-object-cache.php         object-cache drop-in installer, status, test and flush
  class-font-metrics.php         TrueType/OpenType/WOFF metrics parser and fallback overrides
  class-font-fallback.php        font measuring, fallback faces and font-family rewriting
  class-render-optimizations.php content-visibility for off-screen sections
  dropins/advanced-cache.php     the page-cache drop-in template (self-contained)
  dropins/object-cache.php       the Memcached object-cache drop-in template (self-contained)
  admin/tabs/                    one file per settings tab
```

### Conventions

- Singleton modules with `instance()`, instantiated from `MBRPE_Bootstrap::init_optimizations()`
- Settings stored in one option, `mbrpe_options[section][key]`
- Each section gets a tab file and a `sanitize_<section>_options()` method
- Version-keyed migrations in `maybe_upgrade()`, stamped once all have run
- Text domain `mbr-performance`, UK English in user-facing strings

### A note on the cache key

`mbrpe_cache_file_path()` in `dropins/advanced-cache.php` and
`MBRPE_Page_Cache::current_file_path()` are deliberate near-duplicates. They can't share code — the
drop-in runs before any autoloader, plugin API or options table exists.

Both carry a version marker (`MBRPE_CACHE_KEY_ALGO` / `MBRPE_Page_Cache::KEY_ALGO`). **Bump both
together whenever the key shape changes.** A mismatch produces a silent 100% miss rate rather than a
wrong page, which is safe but very easy not to notice. `tools/keytest.php` compares the two
implementations across a matrix of request shapes and exits non-zero on any disagreement.

---

## Contributing

Issues and pull requests welcome. For anything touching the cache engine, please run
`php tools/keytest.php` and include the result.

## Licence

GPLv2 or later. See [LICENSE](LICENSE).

Built by [Robert Palmer](https://littlewebshack.com/about/) — Little Web Shack.
