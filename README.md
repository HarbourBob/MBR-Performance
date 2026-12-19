# MBR Performance

Granular, transparent WordPress performance optimisation — full page caching with cache
preloading and optional per-member caching, a Memcached object cache, plus individual control
over core features, scripts, styles, fonts, images, preloading, the database, WooCommerce and
multisite.

Free, GPL-licensed, self-hosted. No telemetry, no CDN dependency for the plugin's own assets, and
no account to sign up for.

**Current version:** 2.9.1
**Requires:** WordPress 5.9+ · PHP 7.4+
**Tested to:** WordPress 7.2
**Licence:** GPLv2 or later

---

## What it does

Most performance plugins offer a single "optimise" button and hope for the best. MBR Performance
does the opposite: several dozen individual optimisations, each clearly labelled, each off by
default, grouped into tabs so you can enable exactly what your site needs and nothing it doesn't.

### Advanced controls (2.9.0 and 2.9.1)

Open **Performance → Asset Manager** or choose **Manage assets** on a watched page
in Guardian. Choose a published WordPress Page or the homepage from the dropdown.
The full-width URL field fills automatically. For posts or custom paths, type the
address directly. Select **Scan page** to inspect only that page. The anonymous loopback request
collects classic WordPress scripts and styles before combining and page rules. The
inventory is private to the administrator for 20 minutes. Search by handle or source
and check local sizes, attached code and dependencies. Modules, hard-coded tags and
browser downloads can be absent.

Choose **Unload** for a file, or override JavaScript and CSS settings on this path.
Use **Preview changes** to test in a private, signed-in tab for up to five minutes.
**Save page rules** clears the MBR cache for this URL. Test menus, forms and checkout
while logged out. Use **Undo last save** or **Remove page rules** to revert.
Page rules are stored separately from global settings and their History snapshots.

- Up to 100 exact page paths can have rules. Child paths and query-driven pages
  are separate. Tracking parameters ignored by the page cache retain the rules.
- Core and required assets are protected. A changed source path keeps a file loaded
  until you review it again. Only known local sizes count toward the displayed total.
- Unloading suspends combining for the affected file type. Unloading a stylesheet
  also suspends Used CSS on that page. Delay uses your existing script list.

See the [2.9.1 user guide](MBR-Performance-User-Guide-v2.9.1.pdf), pages 64 and 65.

### Performance Guardian (2.8.0)

Open **Performance → Guardian → Watchlist & settings**. Save up to eight public pages
from this site and select **Check saved pages now**. Use the final URL without a query
string or fragment. The dashboard shows budget passes, healthy pages, active
regressions, critical alerts and the time of the last scheduled check.

- The default budgets are LCP 2,500 ms, INP 200 ms, CLS 0.10, page size 2 MB,
  50 requests and 800 ms for a complete anonymous HTML request.
- Visitor figures use at least ten RUM samples per page and metric in the last 24 hours.
  Scans estimate requests and uncompressed page weight from markup and local assets.
  External files and browser-generated requests can affect actual totals. A partial
  size below budget stays unconfirmed.
- Use **Open in Doctor** or **Find a fix** to investigate. Check the nearest readings
  before and after a plugin or theme update. Shared comparisons and overlapping
  visitor windows cannot isolate a cause.
- Checks are manual by default. Enable daily or twice-daily WP-Cron checks if wanted.
  Optional alerts and weekly HTML reports include watched paths and results and go
  to the site administrator through WordPress mail. No external monitoring service
  is required. Delivery depends on the site's mail configuration.
- Guardian displays up to 64 checks from the last 15 days. Removing a page removes
  its history. **Clear Guardian results** keeps configuration and schedules.
  Clearing RUM removes visitor values from Guardian and preserves document scans.

See the [2.9.1 user guide](MBR-Performance-User-Guide-v2.9.1.pdf), pages 61 to 63.

### Performance Intelligence (2.7.0 and 2.7.1)

Open **Performance → Intelligence** to see what happened after you changed a setting.
The **Optimisation Impact Tracker** records new settings changes, including fixes and
rollbacks. With RUM enabled, it compares the site-wide 75th percentile for LCP, INP
and CLS for up to 24 hours on either side. Each metric needs at least 10 readings
on each side. A further change ends the previous observation window early.
For the clearest comparison, change one thing at a time. Other events and changes
in visitor traffic can also affect the result.

Use the **timeline** to check for updates and cache purges over 7, 28 or 90 days.
In 2.7.1 the blue line tracks the selected metric. Short green dashes mark the good
ceiling, long coral dashes mark the poor threshold and gold markers link to events.
Follow **alerts** to investigate a regression or cache issue. **Recommendations**
use page timings and cache evidence to guide you to settings or **Find a fix**.
You decide which changes to apply.

See the [2.9.1 user guide](MBR-Performance-User-Guide-v2.9.1.pdf), pages 59 and 60.

### RUM Find a fix (2.6.1 and 2.6.2)

Open **RUM → Worst offenders → Find a fix**. Visitor timing evidence guides the
recommendation and the settings link. If a server response dominates, review Cache
even if the page also contains a blocking script. A failed page scan still shows
available visitor evidence, with no site-wide change offered. Purge cached pages
after updating so visitors receive the latest capture script.

See the [2.9.1 user guide](MBR-Performance-User-Guide-v2.9.1.pdf), pages 31 and 32.

### Performance Doctor 2.0 (new in 2.6.0)

1. Open **Doctor**. Run analysis on a public page or choose **Scan key templates**.
2. Name the completed scan and select **Save baseline** before leaving Doctor. The
   temporary result lasts up to 30 minutes. Site administrators share up to ten saved
   baselines. Delete a baseline explicitly when you no longer need it.
3. Follow one **Guided recommendation**. Review its warning and test the affected
   features on staging. Doctor leaves settings unchanged.
4. Choose the saved baseline and select **Re-scan and compare**. Review changes in
   blocking stylesheets, scripts, measurable local bytes and image markup. Expand a
   page for its figures. Template reports include the comparison.

The comparison revisits the original addresses. Failed pages are excluded from both
totals. Only complete scans can be saved. Use the final URL without redirects or
tracking parameters. Numeric WordPress post, page and attachment links work too.
Saved baselines contain a name, time, page labels, URLs and measurements. They omit
page HTML, settings and individual visitor records. Use RUM to check visitor outcomes.

See the [2.9.1 user guide](MBR-Performance-User-Guide-v2.9.1.pdf), pages 6 to 8.

### Performance dashboard (new in 2.5.0)

Open **MBR Performance → Dashboard** for cache status, storage, preloading and the 28-day
RUM scorecard. Visitor measurements appear when RUM is enabled and data has been processed.

- **Inspect a URL** checks anonymous copies on disk, including mobile and query variants,
  age, expiry, size and gzip. Use the full public address under the site's home URL.
  Inspection makes no HTTP request. A fresh copy alone cannot confirm a visitor cache hit.
- **Purge history** lists the latest 50 page cache events triggered on this site since 2.5.0.
  Related URLs from one post change share a row. The removal count covers shared HTML files.
  Paths are stored without query strings or fragments. Individual member resets and expiry
  sweeps are excluded. On multisite, storage totals and full purges can span the network.
- **Settings history** remains the place to review and roll back configuration changes.

See the [2.9.1 user guide](MBR-Performance-User-Guide-v2.9.1.pdf), pages 57 and 58.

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

Settings live under **MBR Performance** in the admin toolbar. A 56-page user guide (PDF) is bundled
in the ZIP.

### Settings history and rollback

Open **MBR Performance → History** to review the last 20 replaced site configurations.
Expand **Changed fields** to compare with the current settings. Choose **Restore** and confirm
to replace settings across all tabs. The previous configuration becomes the newest entry.
If another administrator has saved since you opened History, refresh before trying again.

Snapshots begin with the first change after upgrading. The local, non-autoloaded
`mbrpe_settings_history` option is removed on uninstall. Restoring settings does not
recover deleted content, media, database rows or cleared measurements. Sites using network
defaults must use their own settings before History becomes available.

### Guided fixes and trends in 2.4.3

**Recheck** repeats the public page scan and refreshes the trend without applying changes.
Doctor checks for a unique match to the reported element using its final tag, ID and classes
or an exact image source. Dynamic or ambiguous elements may need manual review. Depending on
the findings, additional options include Video Facade for supported embeds and fallback metrics
for locally hosted fonts. Each confirmation is bound to one setting. A different recommendation
requires a new review.

The Trend column uses **all retained raw samples** for the URL and metric. It compares the last
24 hours with earlier retained visits (three days total by default). A confirmed RUM fix
starts a new comparison for that row. MBR records the local display time and counts, then
compares later retained samples with that snapshot. Older fixes cannot be dated retroactively.

- **Monitoring** means fewer than 10 recent samples.
- **Still failing** means more than 25% of recent samples were poor.
- **Improving** means the poor rate fell by at least 10 percentage points to 25% or less,
  with 10 or more samples in each group.
- **Recent p75 outside poor range** includes results that still need improvement.

The site keeps up to 100 comparison records in a non-autoloaded option. Scheduled cleanup
expires them after 28 days. Turning the setting off ends its comparison. Clear RUM data
also removes comparison records. No change to raw sample retention is required.

Choose **RUM → Worst offenders → Find a fix** beside a URL. Doctor checks the public
page for an opportunity related to that metric. The signed link opens a full review if the inline controls are unavailable. A failed inline request also offers **Open full review**. It can suggest adding missing local image
dimensions for CLS, deferring blocking WordPress head scripts for LCP or enabling
asynchronous image decoding for INP when several images lack a hint. The scan needs
PHP DOM and a public HTML response under 4 MiB without redirects.

The review lists evidence **from real visits** before findings **from the page scan**.
The capture script records the longest measured phase for LCP and INP when available.
For CLS, five seconds after navigation separates earlier and later shifts. Counts
cover retained poor samples inside the 28-day report window. INP uses the reported
control when known. With fewer than three timed samples the review flags limited
evidence. If no pattern has more than half the timed samples, recheck after more
visits. Without timings, the scan can still suggest an eligible change.

**Apply site-wide** asks for confirmation, rechecks the page and enables one setting.
The change affects all eligible pages. Test important interactions, especially after
deferring JavaScript. Use **History** to undo. Static markup cannot establish the cause
of an interaction delay or guarantee a score improvement. Past visits remain in RUM.

### RUM reporting in 2.4.0

The report covers today and the previous 27 site calendar days, subject to retention.
Daily distributions use 10 ms LCP, 1 ms INP and 0.001 CLS bins up to the poor threshold,
then 1% bins. The estimate uses the highest observation in the bin containing the
nearest-rank 75th percentile. The URL table covers only poor samples from retained daily lists.
A dagger marks results that include older daily summaries. Each such summary contributes
its sample count at its recorded p75. Complete retained days are rebuilt on upgrade.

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
  class-settings-history.php     per-site history, comparisons and restore handler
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

### Regression tests

Set MBR_ASSETS_RENDER to a temporary HTML filename before running the PHP tests.
Run **node tests/assets-ui.cjs** with jsdom and jQuery to exercise filtering, forms
and selection. Set MBR_WP_INCLUDES to a local WordPress wp-includes directory to run
the dependency tests with WordPress classes. The default suite uses test doubles.

For Guardian UI coverage, set MBR_GUARDIAN_RENDER to a temporary HTML path before
running the PHP suite. Then run **node tests/guardian-ui.cjs** with jsdom and jQuery.
The tests simulate loopbacks, scheduling and email locally.

From the workspace containing the plugin and tests folders, run **php tests/run.php**
with the SQLite3 and DOM extensions enabled. Run **node tests/rum-ui.cjs** with jsdom 26 and jQuery 3.7 available to check the inline controls. The CLI tests use WordPress test doubles and an
in-memory database. They exercise the settings sanitiser, history and restore handler,
member cache keys, aggregation and report queries. The SQLite adapter translates the
MySQL upsert. Before publishing, verify the schema upgrade, multisite permissions,
cache drop-ins and generated files on a staging WordPress installation with MySQL or MariaDB.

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
