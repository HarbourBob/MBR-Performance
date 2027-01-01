# MBR Performance

Granular, transparent WordPress performance optimisation — full page caching with cache
preloading and optional per-member caching, a Memcached object cache, plus individual control
over core features, scripts, styles, fonts, images, preloading, the database, WooCommerce and
multisite.

Free, GPL-licensed, self-hosted. No telemetry, no CDN dependency for the plugin's own assets, and
no account to sign up for.

**Current version:** 4.1.3
**Requires:** WordPress 5.9+ · PHP 7.4+
**Tested to:** WordPress 7.2
**Licence:** GPLv2 or later

---

## What it does

Choose individual optimisations or start with a guided test. Existing settings and page rules carry over when you upgrade.

### Static cache checks (4.1.3)

Go to **Caching → Cache Dashboard → Check homepage**. With static rules installed, the server can return cached HTML before PHP runs. **Static file match** counts as a hit when the complete response matches a fresh saved copy before and after the request and the Last-Modified header agrees. The Inspector compares up to 2 MiB and discards the fingerprints. It does not change rewrite rules or expose public debug headers.

A newly created file, a changed or expired copy and a known hosting cache hit cannot establish a static match. An intermediary serving identical bytes and headers can be indistinguishable from direct delivery. Until a result can be measured, the dashboard shows **Unscored** and **Hit rate unavailable**. Existing unconfirmed results stay in history.

### Private cache checks (4.1.2)

Open **Caching → Cache Dashboard → Check homepage** after updating. With **Send Debug Headers** off, **Verified by PHP** means the PHP drop-in or WordPress cache reported its decision for this anonymous request. A first miss can create a copy. Check again to see whether the next request hits it. Earlier unconfirmed checks stay in the totals.

The Inspector uses a random request ID and a temporary file in the cache locks folder. It removes the file after the request. No public debug setting changes. If the server cannot share this folder, strips the request ID, or serves static HTML before PHP runs, the result can remain unconfirmed. Known hosting cache hits stay outside the MBR score. Browser comparisons still require public debug headers.

The dashboard script and stylesheet have new filenames so that caches ignoring version queries fetch the new controls.

### Cache Dashboard clarity (4.1.1)

Open **Caching → Cache Dashboard** to see the current file count, latest check and Cache Health Score. An unscored result means there are no confirmed outcomes for the latest checks. A genuine zero means none of the measured pages returned a hit. The dashboard shows when the score covers just one page.

Choose **Check homepage** for one anonymous request or **Scan published pages** to discover eligible public addresses and confirm a sequential scan. Both reuse the Inspector. A request can fill a missing copy. Opening the dashboard alone makes no public requests.

The **7, 28 and 90 day** controls update both the result cards and the chart. Repeat checks count individually in these totals. The score uses the latest result per path across retained history. Normal visits and preloading do not contribute. Guardian results count only when enabled. See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=103).

### Cache purge attribution (4.1.0)

Open **Caching → Page Cache → Purge history** to see the **Plugin or source** column. [Preview with sample entries](Images/purge-history-4.1.0.png) · [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=58).

- **Requested by** identifies a plugin calling the MBR page cache API directly.
- **In call chain** identifies the nearest other plugin involved in the WordPress action. For example, a stock importer can update a product and trigger WordPress content hooks. This is a lead for investigation.
- **Affected** identifies plugins activated, deactivated or updated. The log keeps up to ten distinct names per batch and counts the remainder. Affected plugins alone never count towards the recurring caller warning.
- **No plugin identified** means the event has no identifiable plugin caller or target. **Not recorded** marks older entries. Manual controls and recognised internal actions have separate labels.

The latest purge on Page Cache and the Performance Intelligence timeline include the same details. Five full purges within an hour trigger a warning. If a plugin appears on at least two of them, the warning highlights the most frequent match. The count uses the latest 50 events, including full purges that removed zero HTML files.

Attribution uses WordPress event details and up to 32 call frames during a purge. It records plugin identifiers locally and resolves display names from installed plugins, with a folder or file identifier as a fallback. Standard and must-use plugins are supported. Arguments and stack traces are discarded. Background jobs can lose the original caller. External cache clears that bypass MBR are outside this history.

### Page Cache readability (4.0.3)

In Page Cache, Recent skips and failures now shows pale mint URLs and off-white messages. Long URLs wrap, and the colours stay visible during live updates.

### Cached scripts after a folder rename (4.0.2)

Reactivating MBR Performance with page caching enabled now clears leftover shared pages that may reference a previous plugin folder. The existing preloader runs if enabled. After a folder rename, check that MBR Performance is active under Plugins. If an external cache still serves old script URLs, clear the affected hosting or CDN pages. See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=3).

### Page Cache and hosting proxies (4.0.1)

The warmer checks for a fresh, readable MBR file and retries a hosting cache hit once on eligible SiteGround requests. Cache Bypass Detective identifies proxy hits. The optional HTML signature can now appear on the first successful public write as well as later hits.

If **Cache Bypass Detective** shows **PROXY HIT**, the host may have served a saved response before WordPress could run. Even a saved MBR MISS or HIT cannot confirm the current state of the local file. The warmer retries only an HTTP 200 with an X-Proxy-Cache HIT and no fresh local copy, using the site's own public URL without redirects or visitor cookies.

1. In **Caching → Page Cache**, enable **Add HTML Signature** and save. For repeated proxy hits, also enable **Hosting Proxy Compatibility**. This optional setting asks the host to revalidate public HTML. It is off by default because it may reduce CDN and hosting cache hits.
2. Clear the hosting page cache once. On SiteGround use [Site Tools → Speed → Caching → Dynamic Cache](https://www.siteground.com/kb/siteground-dynamic-caching-configuration/). Leave Memcached alone.
3. Select **Preload Now** and check the cache file count and **Recent skips and failures**. In a signed-out window, open a public page and search the source for `Cached by MBR Performance`. A timestamp identifies the saved copy. It can also appear on the first response, so use the inspector to confirm a later hit.

If the host continues to serve its own copy, check its page caching rules. To stop requesting revalidation, turn off **Hosting Proxy Compatibility** and save. See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=105).

### Performance Command Centre (4.0.0)

Performance Command Centre combines a guided website scan, a prioritised action list, private comparisons and branded reports. See pages 107 to 110 of the bundled user guide. Open MBR Performance → Dashboard → Scan my website. The first scan samples up to three public pages. Choose pages to select up to 12. Existing settings and the compact toolbar carry over. Classic Dashboard remains available. Email delivery is off by default.

1. Performance Command Centre brings the MBR score, trends, Core Web Vitals, eight health indicators, recent changes and open actions to the Dashboard.
2. Scan my website checks a sample of eligible public pages together with configuration, database and available visitor evidence. Follow progress, see an estimated finish and cancel between steps.
3. Action Centre groups findings by remedy and ranks them by evidence, likely benefit, risk, reach and effort. Investigate settings that are already enabled, dismiss findings or verify a change with a rescan.
4. Safe Optimisation Assistant compares one supported setting on desktop and mobile. It checks error counts, asks for approval and creates a restore point before a site-wide save.
5. Performance Reports provides branded PDF and CSV downloads. Optional daily or weekly emails summarise the most recent completed scan for the site administrator.
6. Personalise the dashboard with draggable widgets and keyboard controls. Choose Simple, Standard or Advanced navigation, pin favourites, revisit recent tools and manage notifications.

**First scan** — Keep this tab open. The sample starts with the first eligible published addresses, including the homepage when available. Rescans repeat the same selection. Requests use final same-site public URLs without cookies or redirects and may populate the cache. Use Site-wide Audit for a wider inventory. Missing measurements carry no penalty. Cache results describe the sample only.

**Evidence** — Expand Scan evidence for the MBR score breakdown. The seven scoring categories are distinct from the eight dashboard indicators. Score history compares matching measured paths, scoring categories and visitor metrics. The 28-day visitor gauges require at least ten readings per metric. A change in a score alone cannot establish its cause.

**Review and apply** — The assistant uses the existing verification workflow for eligible image dimensions, asynchronous image decoding, CSS minification, JavaScript deferral and video facades. Review both layouts before confirming within ten minutes. Previews run normal site scripts. Use Smart Optimisation to review a group. Restoring a configuration replaces settings across tabs. Permanent media and database actions remain separate.

**Reports** — Save a report name and optional local JPEG or PNG logo (PHP GD, up to 5 MB and 6 megapixels). Use CSV for Unicode data beyond the standard PDF fonts. Scheduled summaries use WordPress mail and WP-Cron. No automatic scan or external reporting service is enabled. Clear reports under Performance Reports. One detailed scan and up to 90 summary points support the last 90 days of comparisons. Clearing RUM also invalidates visitor-derived reports.

**Workspace** — Advanced shows the full menu by default. Press Ctrl+K or Command+K on any MBR Performance screen to search all tools. Workspace preferences, recent tools, dismissed remedies and widget order stay in the current browser for this site and administrator.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=107), pages 107 to 110.

WordPress test site previews

[Dashboard](Images/wordpress-command-dashboard-4.0.0.png) · [Page selection](Images/wordpress-command-scan-4.0.0.png) · [Action Centre](Images/wordpress-command-actions-4.0.0.png) · [Assistant](Images/wordpress-command-assistant-4.0.0.png) · [Reports](Images/wordpress-command-reports-4.0.0.png) · [Widgets](Images/wordpress-command-workspace-4.0.0.png) · [Mobile](Images/wordpress-command-phone-4.0.0.png)

### Cache Intelligence (3.9.0)

Cache Intelligence adds six tools for checking which public pages benefit from caching and investigating why others miss. See pages 103 to 106 of the bundled guide. Open Caching → Cache Dashboard. Existing settings carry over. Priority warming, scheduled passes and collecting results from Guardian are optional. Send Debug Headers makes cache status public and is needed for confirmed hits and comparisons.

1. Cache Dashboard shows a health score, hit, miss and bypass counts, storage, expiry, object cache and preloader status, plus 7, 28 and 90-day trends.
2. Site-wide Cache Inspector discovers public pages and posts. Check selected URLs, inspect response status and local copy age, and investigate individual results.
3. Cache Bypass Detective checks page exclusions, cookie and query rules, WordPress opt-outs, response headers, write permissions and possible conflicts.
4. Intelligent Cache Warming can prioritise Guardian pages, repeated misses and popular pages from real user monitoring. Schedule a pass, adapt the pace to response times and follow progress with an estimated finish.
5. Cache Comparisons runs one, three or five pairs of requests and compares median time to first byte and HTML download completion for confirmed cached and control responses.
6. Cache Doctor ranks findings, links to actions and lets you retest. Guardian can flag repeated misses, unexpected bypasses and slower responses.

Start with a few representative URLs in **Site-wide Cache Inspector**. Keep the tab open during the checks. Anonymous requests can fill missing cache entries. A local file alone cannot confirm a hit. The dashboard summarises sampled checks and does not measure the hit rate of all visitor traffic.

Comparisons use a control query to bypass the MBR page cache without purging it. Check the evidence if another cache or proxy changes the response. The comparison covers the HTML request only. Cache Intelligence stores up to 500 recent page results, 30 comparisons and 90 days of counts locally.

Warming uses the existing preload queue. Priority changes the order of eligible URLs. Stopping the shared queue also stops pending changed pages.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=103), pages 103 to 106.

WordPress test site previews include simulated historical counts.

[Dashboard](Images/wordpress-cache-dashboard-3.9.0.png) · [Inspector](Images/wordpress-cache-scan-3.9.0.png) · [Detective](Images/wordpress-cache-detective-3.9.0.png) · [Warming](Images/wordpress-cache-warming-3.9.0.png) · [Comparisons](Images/wordpress-cache-compare-3.9.0.png) · [Doctor](Images/wordpress-cache-doctor-3.9.0.png) · [Mobile](Images/wordpress-cache-phone-3.9.0.png)

### Database maintenance with cached scripts (3.8.2)

Fixed a false backup warning on Delete Excess Revisions Now and other manual maintenance actions when an older cached admin script omitted the confirmation. Open Database Performance → Database settings. Your existing 24-hour backup confirmation remains valid until it expires. Switch off and save to clear it across tabs.

The Database settings page supplies the current switch state for older requests. If a request omits it, WordPress checks for an active confirmation for the current administrator and site. An explicit off or invalid value blocks maintenance. Permission, POST and nonce checks still apply.

### Database backup confirmation (3.8.1)

Fixed the backup verification switch resetting after a save. Manual maintenance buttons now send the confirmation and WordPress rejects expired or cleared saved confirmations. In Database settings, Save Changes remembers your backup confirmation for 24 hours for your account on this site. Switch off and save to clear it sooner. Existing cleanup schedules are unchanged. Further saves keep the original expiry. The confirmation stays separate from shared settings and rollback history. See [page 24 of the guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=24).

### Database Performance Manager (3.8.0)

Open Database Performance → Database Dashboard and select Scan database. Back up before maintenance. Existing scheduled cleanups and direct Database settings actions bypass quarantine.

- Database Dashboard shows a health score out of 100, table and index sizes, autoloaded values, eligible cleanup estimates and 7, 28 and 90 day charts.
- Plugin Database Profiler estimates storage by owner using table names, option and metadata samples, installed plugins and earlier scans.
- Autoload Intelligence ranks the largest options. Disable automatic loading for an eligible option and restore the original flag without changing its value.
- Orphaned Data Manager highlights possible leftovers, missing parents, expired transients, excess revisions, log growth and scheduled tasks with missing callbacks.
- Cleanup & Recovery previews individual records or categories, exports a private JSON copy and supports 7, 14 or 30 day quarantine, conflict checks and activity history.
- Database Doctor ranks recommended actions and compares consecutive scans. Optional daily snapshots and growth alerts integrate with Performance Guardian.

Scans save local reports. Daily snapshots and in-app alerts start off. Alerts compare storage with the last measured day. Owners are estimates based on prefixes, the largest 5,000 options and the latest 5,000 rows each of post and term metadata. Shared data can overlap. Table sizes depend on the database driver.

Quarantine covers eligible orphaned post, term and comment metadata and expired transient pairs. Transients are excluded with an external object cache. The review considers up to 250 candidates per type. Preview up to 25 items and 512 KB for ten minutes. MySQL and MariaDB require transactional InnoDB tables for moves and restores. A conflict stops the whole restore.

Keep a tested backup. JSON exports contain private Base64 values for offline reference. Restore from the local quarantine before expiry or plugin deletion. WP-Cron clears expired copies. Direct manual maintenance requires administrator confirmation of a backup. Existing cleanup schedules are unchanged.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=99), pages 99 to 102.

Local WordPress previews use sample records and simulated growth history.

[Dashboard](Images/wordpress-database-dashboard-3.8.0.png) · [Plugin usage](Images/wordpress-database-plugins-3.8.0.png) · [Autoload](Images/wordpress-database-autoload-3.8.0.png) · [Orphans](Images/wordpress-database-orphans-3.8.0.png) · [Preview](Images/wordpress-database-preview-3.8.0.png) · [Recovery](Images/wordpress-database-recovery-3.8.0.png) · [Doctor](Images/wordpress-database-doctor-3.8.0.png) · [Mobile](Images/wordpress-database-phone-3.8.0.png)

### Core Web Vitals Intelligence (3.7.0)

Open Core Web Vitals → Vitals Dashboard. Existing settings and the compact toolbar are preserved. Visitor monitoring stays optional.

- Vitals Dashboard shows LCP, INP and CLS gauges, rating percentages, device comparisons and interactive 7, 28 and 90 day charts using available RUM data.
- LCP Intelligence highlights the main element, breaks down server, discovery, download and render time, and checks lazy loading, priority and preload hints.
- INP Intelligence records interactions in a private preview. Review input delay, processing, presentation and any overlapping scripts the browser can identify.
- Layout Shift Inspector shows previous, shifted and current positions, possible causes and targeted checks.
- Intelligent Fix Centre ranks poor page readings and links the supporting evidence, confidence, benefits and risks to the relevant tools.
- Fix Verification saves baselines, compares proposed settings on desktop and mobile, creates a restore point before confirmed changes and tracks subsequent visitor readings.

The rating bars cover measured visits for each metric. The page list uses up to 12 paths per metric from retained daily poor lists. Its priority weight multiplies poor sample count by the ratio of poor-only p75 to the poor threshold, capped at three. A weight of 5 is medium and 20 is high. Timing confidence requires a majority phase, with at least 3 samples for moderate and 10 for higher confidence.

Private tests use a signed-in browser, the final same-origin public URL and the normal scripts on that page. They run without a third-party test service. Overlapping scripts and missing feature markers are clues. The longest event observed during a short test can differ from visitor INP. Browser support determines which timings and positions are visible.

Fix Verification tests one supported site-wide setting at a time. Check both layouts and critical interactions before confirming. Permissions, conflicting plugins, page overrides, new errors or expired previews can block application. Site-wide saves require a Settings History restore point. Use Optimisation Sandbox for page-only asset rules.

The last 12 verification records include paths and numeric observations. Visitor outcomes compare site-wide p75 for the 24 hours before and after a save, with at least 10 samples per side and metric. Other changes may affect results. Clearing RUM removes these verification records.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=95), pages 95 to 98.

Local WordPress previews use simulated visitor samples, a slow menu and a delayed layout shift.

[Dashboard](Images/wordpress-vitals-dashboard-3.7.0.png) · [LCP](Images/wordpress-vitals-lcp-3.7.0.png) · [INP](Images/wordpress-vitals-inp-3.7.0.png) · [Layout shifts](Images/wordpress-vitals-cls-3.7.0.png) · [Fix Centre](Images/wordpress-vitals-fixes-3.7.0.png) · [Private previews](Images/wordpress-vitals-preview-3.7.0.png) · [Comparison](Images/wordpress-vitals-compare-3.7.0.png) · [Verification](Images/wordpress-vitals-verify-3.7.0.png) · [Mobile](Images/wordpress-vitals-phone-3.7.0.png)

### Advanced CSS & JavaScript Intelligence (3.6.0)

Open CSS & JavaScript → Asset Dashboard and select Scan page. Existing settings and the compact toolbar are preserved. Scans do not change delivery rules.

- Scan a public page or a batch of up to 30. The Asset Dashboard tracks local CSS and JavaScript sizes, blocking resources, possible duplicates and potential savings.
- Expand plugin, theme and host groups in Plugin Asset Profiler. See handles, source files, dependencies and affected pages. Use Find a Fix to prepare a private change.
- Check missing form, slider, gallery, map, shop and Elementor widget markers in Unused Asset Detector. Review each hint before testing an unload.
- Generate Critical CSS in your browser for desktop and mobile, inspect the candidate and preserve full stylesheet fallbacks.
- Follow script dependencies in both directions. Check circular references and repeated library names, then review delay and defer suggestions.
- Compare the current page and draft side by side in Optimisation Sandbox. Review load measurements, errors and interactive features. Apply to the exact path, discard the draft or restore the previous page rules.

Scans use same-origin signed-in browser previews. Use the final public path, keep the tab visible and allow framing. Ordinary site scripts may run, including any third-party services you already use. The site stores inventories for up to 30 paths with 12 summaries each. The WordPress graph covers up to 300 handles per type and 15 dependencies per handle. Inline or dynamically injected assets may be missing.

Local size estimates exclude compression and browser cache effects. Missing desktop markup can be misleading. Check consent, mobile menus, forms and other interactions on staging. Core files, required dependencies, external files, inline data and sensitive checkout features have additional protections. Rules are never applied automatically.

For generated CSS you need permission to save unfiltered HTML. Eligible styles must match visible elements at 1366 × 768 and 390 × 844. Generated styles take priority over manual Critical CSS on that page. Unreadable or complex rules can be skipped. The limit is 48 KB. Regenerate after theme or style changes.

Review the comparison before applying. Drafts expire after 20 minutes and approval after 10 minutes. The last restore point is available while the applied rules remain unchanged. Check the public page after purging upstream caches.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=91), pages 91 to 94.

Local WordPress previews use sample scripts and styles.

[Dashboard](Images/wordpress-assets-dashboard-3.6.0.png) · [Profiler](Images/wordpress-assets-profiler-3.6.0.png) · [Unused files](Images/wordpress-assets-unused-3.6.0.png) · [Critical CSS](Images/wordpress-assets-critical-3.6.0.png) · [Dependencies](Images/wordpress-assets-deps-3.6.0.png) · [Sandbox](Images/wordpress-assets-sandbox-3.6.0.png) · [Mobile](Images/wordpress-assets-phone-3.6.0.png)

### Server Performance Profiler (3.5.0)

Open Server Performance → Server Dashboard, choose a published page and select Profile page. Profiling and task timing start off. Existing settings and the compact toolbar are preserved.

- Profile a public page on demand. Compare PHP time, peak memory, query counts, time to first byte and Server Health Scores across the last 20 local reports.
- Rank plugins by observed callback time, expand hook details and review the other profiled pages where a plugin appeared.
- Inspect slow and repeated SQL groups. Run a separate read-only audit of table sizes, autoloaded options and post and term metadata.
- Review external WordPress HTTP API calls by host, source, status, response time and repetition.
- Inspect scheduled tasks, flag overdue or frequent events and observe timings for 30 minutes. Confirm manual runs or rescheduling for supported Guardian and cache expiry events.
- Use Server Doctor to prioritise findings, review evidence and retest. Compare readings with Performance Lab, Guardian and Performance Intelligence.

The private test makes one same-origin, signed-in HTML request that bypasses MBR page caching and expires after two minutes. Choose the final public URL without redirects or parameters. Results include test overhead. The browser measures first byte. Guardian times a separate public response. Unavailable metrics incur no score penalty.

Plugin timing covers selected hooks after plugins load. Nested timed callbacks are subtracted. Query and API time can overlap a callback. Database timing depends on driver support. External calls made outside the WordPress HTTP API are excluded. Database Intelligence samples the latest 5,000 post and 5,000 term metadata rows. Review orphaned data in Database before confirming cleanup.

The site stores aggregate results, public page paths, plugin identifiers and external hosts. Saved reports omit SQL text, request headers, response bodies, URL parameters and task arguments. The task list shows up to 500 events and retains the most recent measurement per hook for up to 100 hooks. Clear server reports removes the reports, audit and task timings and ends observation.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf#page=87), pages 87 to 90.

Local WordPress previews use an example plugin and simulated API failures.

[Dashboard](Images/wordpress-profiler-server-3.5.0.png) · [History](Images/wordpress-profiler-history-3.5.0.png) · [Plugins](Images/wordpress-profiler-plugins-3.5.0.png) · [Database](Images/wordpress-profiler-db-3.5.0.png) · [API calls](Images/wordpress-profiler-api-3.5.0.png) · [Tasks](Images/wordpress-profiler-cron-3.5.0.png) · [Server Doctor](Images/wordpress-profiler-doctor-3.5.0.png) · [Mobile](Images/wordpress-profiler-mobile-3.5.0.png)

### Toolbar Navigation Improvement (3.4.1)

Open **MBR Performance** on the WordPress toolbar to go straight to Dashboard, Site-wide Audit, Smart Optimisation, Performance Score or Conflict Manager. Choose **Dashboard** to search or browse all tools in the sidebar.

Below the divider, use **Purge Page Cache** or the available object cache and OPcache controls. When viewing a public page you can also choose **Purge This Page**. On short screens, scroll inside the menu or press Tab to reach the last action.

[Admin toolbar](Images/wordpress-toolbar-admin-3.4.1.png) · [Public page toolbar](Images/wordpress-toolbar-public-3.4.1.png) · [User guide, page 86](MBR-Performance-User-Guide-v4.1.3.pdf#page=86)

### Media Intelligence (3.4.0)

Open Media → Media Dashboard and choose Scan Media Library. Existing settings carry over. Automatic optimisation starts off. Generated alternatives use additional disk space and retain the original uploads.

- Review the Image Health Score, storage, active file savings and recommended actions on the Media Dashboard.
- Scan local attachments and public pages for large images, missing uploads, thumbnails, dimensions, WebP and AVIF coverage. Choose Find a Fix to review an issue.
- Compare JPEG, WebP and AVIF previews with a slider and zoom in Visual Optimiser. Apply a smaller version or restore original delivery.
- Use saved Performance Lab widths, pixel density and LCP observations in Responsive Images. Check RUM priorities and an optional Guardian image weight budget.
- Compare exact and visually similar attachments in Duplicate Manager. Check usage, replace supported featured images and recover staged exact copies.
- Use Automatic Optimisation for manual batches, new uploads or daily runs. Choose a profile, minimum saving and batch size, pause or resume, and review recent changes.

Use local still JPEG or PNG sources up to 32 megapixels. Available formats depend on the WordPress image editor. Eligible WordPress image markup uses responsive alternatives with the original image as fallback. Check wider layouts before applying a width suggested by one browser reading. Savings compare primary file sizes. Actual transfer varies by browser, theme and responsive size.

Similar matches are for manual review. Only supported featured images can be reassigned directly. Check Elementor, WooCommerce galleries and other uses manually. Recovery keeps files for at least 7, 30, 60 or 90 days. Permanent deletion requires separate confirmation. Back up uploads and the database first.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 82 to 85.

[Dashboard](Images/wordpress-media-dash-3.4.0.png) · [Visual Optimiser](Images/wordpress-media-visual-3.4.0.png) · [Responsive Images](Images/wordpress-media-responsive-3.4.0.png) · [Image Scanner](Images/wordpress-media-scanner-3.4.0.png) · [Duplicate Manager](Images/wordpress-media-duplicates-3.4.0.png) · [Automatic Optimisation](Images/wordpress-media-auto-3.4.0.png) · [Mobile](Images/wordpress-media-mobile-3.4.0.png)

### Third-Party Performance Manager (3.3.0)

Open **Third-Party Manager → Provider Scanner** and choose a public page. Existing
settings carry over. New rules start off. First use a public scan for direct HTML
references, then save a Performance Lab test for observed timings and sizes.

- Group external requests by provider, inspect resources and review affected pages from public scans and saved Performance Lab tests.
- Compare current and privately modified pages in Impact Simulator, review remaining requests and download CSV or PDF.
- Delay eligible WordPress scripts until interaction, window load or a timer. Choose page exceptions or disable on selected pages.
- Use click-to-load Smart Embeds with custom labels, button colours, explanatory text and optional local thumbnails.
- Review targeted recommendations from provider observations, ignore suggestions and reopen them later.
- Monitor new domains, unexpected script loads, request changes and size growth with host budgets, Guardian checks and update context.
- Require a matching private test and confirmation for new rules. Save eight restore points for script and embed controls.

#### Scope and limits

- Private omissions and live rules require WordPress 6.2 or later for the HTML Tag
  Processor. The site and admin must share an origin and allow preview frames.
  Mobile changes the viewport. Scripts, stylesheets and nested frames can still
  request resources dynamically. Review remaining requests before drawing conclusions.
- A different hostname counts as external, including a site-owned CDN. Provider names
  use hostname matching. Duration adds overlapping requests. Size estimates exclude
  unreadable responses. Monitoring keeps HTML and desktop/mobile browser data separate.
- A matching test grants a ten-minute administrator-specific confirmation window.
  Rules match one exact external script URL without query or fragment, or an iframe
  hostname. Cart, checkout, account and recognised sensitive integrations are skipped.
  Scripts with dependants or inline initialisers are excluded. Verify functionality
  and consent on your site. A click on a placeholder does not grant consent.
- Integrators can veto changes with the `mbrpe_third_allow_page`,
  `mbrpe_third_allow_script` and `mbrpe_third_allow_embed` filters or cancel
  `mbrpe:before-embed` on the iframe. Restore points cover script and embed rules together.
- In-plugin alerts use Guardian's existing watchlist and schedule for public HTML.
  Browser timings and size changes need saved Lab results or fresh comparisons.
  Up to 40 page/source observations and 50 alerts are kept locally. Large traces
  can reduce this number. Review paths in exports before sharing.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 78 to 81.
[Overview](Images/wordpress-third-overview-3.3.0.png) · [Provider Scanner](Images/wordpress-third-scan-3.3.0.png) · [Impact Simulator](Images/wordpress-third-simulation-3.3.0.png)

### Performance Lab (3.2.0)

Open **Performance Lab → Run a Test** or follow a page from Site-wide Audit. Select a
published page or enter a public path on this site. No external testing account is needed.

- Run one, three or five browser measurements on a public page using a desktop or mobile viewport. Review medians, individual readings and long tasks.
- Filter the loading waterfall, inspect request timings and sizes, and open the same page in Asset Manager.
- Identify the largest contentful paint element, review image loading hints and highlight it in the live preview.
- Inspect layout shifts, affected elements, possible causes and earlier positions.
- Compare current settings with a private Smart Optimisation proposal. Apply requires confirmation and a restore point. Discard leaves settings unchanged.
- Save up to 20 local reports, pin five named baselines, compare saved results and download CSV or PDF.

To compare a change, privately test it in **Smart Optimisation**, then select
**Compare in Performance Lab** beside a tested page. Current and proposed versions
load in sequence. Only the live proposal offers Apply or Discard. A saved test is
read-only. Retest prepares a new run with current settings.

Keep the tab visible. Mobile changes the viewport to 390 × 844. Desktop uses 1366 × 768.
The signed-in preview bypasses MBR page caching and RUM. Browser caching, extensions,
network conditions and the signed-in view can affect results. The site and admin must
share an origin and allow framing. Page scripts and third-party resources can run as usual.
Use RUM to check what visitors experience.

Inspectors cover the final run through three seconds after load. The report shows a dash
when a measurement is unavailable, including a missing sample in a median. Resource
timing can omit sizes or requests. Per configuration, traces retain up to 300 requests,
50 long tasks and 50 unexpected shifts. Test History is shared with site administrators
and includes paths, resource URLs without query strings or fragments, element labels and
enabled switch names. Review exports before sharing. CSV preserves Unicode names.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 74 to 77.
[Run a Test](Images/wordpress-lab-3.2.0.png) · [Waterfall](Images/wordpress-waterfall-3.2.0.png) · [Compare Tests](Images/wordpress-compare-3.2.0.png)

### Admin display fix (3.1.1)

Preserve version numbers in WordPress admin when Remove Query Strings is enabled. Fresh CSS and JavaScript URLs prevent older cached assets from breaking navigation, the page picker and audit layout. Show the running plugin version beside the heading.

After upgrading, check for v4.1.3 beside MBR Performance and open Dashboard. Existing settings, rules and reports carry over. On narrow screens select **Browse tools** to show the navigation.

### Site-wide Performance Audit (3.1.0)

Choose **Overview → Site-wide Audit → Scan entire website** to start a baseline.
The scanner discovers the homepage, published public pages, posts, products, custom
post types and public archive paths. It skips attachments, protected content, external
URLs, query strings, paths of 190 bytes or longer and archive pagination. It does not
crawl arbitrary links or execute JavaScript. Use readable permalinks.

- Pause, resume or cancel discovery and page checks. Each batch discovers up to 80
  posts or terms or checks up to three pages. WP-Cron continues when the screen closes.
  The site needs PHP DOM, database table creation permission and HTTP access to its own
  pages. Each anonymous request allows four seconds and 2 MiB of HTML without redirects.
- Search and sort the league table. Inspect a score, recheck a page with **Find a Fix**
  or open its URL in **Asset Manager**. Page scores exclude site-wide visitor data.
  Failed checks have no score. Compare matching paths across the two most recent scans.
- Follow a plugin or theme name to the pages using its scripts and styles. Attribution
  comes from URL paths. Bundles, remote files and unmeasured assets can limit accuracy.
  Check image dimensions, large images, loading priority, repeated references and
  matching local WebP or AVIF alternatives. Confirm potential LCP elements in RUM.
- Review bulk recommendations on up to three sample pages. Smart Optimisation tests
  the selected site-wide settings privately before confirmation and saves a restore
  point in History. File conversion and unloading stay in their dedicated tools.
- Optional daily, weekly or monthly scans use WP-Cron. Administrator emails can
  summarise completed scans or flag drops of at least five points and newly unreadable
  pages. Scheduling and emails are disabled initially. Download all latest results as
  CSV or PDF regardless of table filters.

The site-local `mbrpe_audit` table uses the site's table prefix. It holds the active
queue and last two completed reports, including public paths, titles, aggregate
measurements, source labels and image examples. No page HTML is stored. Uninstall
clears the table, job state and schedules. See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 70 to 73.

### Smart Optimisation (3.0.0)

1. Open **Overview → Smart Optimisation**. Add up to three public pages using the dropdown or edit the paths. Choose **Analyse my website**.
2. Review Doctor findings, plugin and theme signals, server capabilities and available 28-day visitor data. Select Personalised, Essential, Balanced or Advanced. Each relevant switch explains its benefit, risk and affected paths. Conflict Manager flags potential overlaps and the wizard skips them.
3. Test selected changes privately. Two anonymous requests per path compare HTML response time, known bytes, estimated requests, JavaScript and CSS. Missing files are flagged. These checks do not execute scripts. The separate signed-in preview lasts ten minutes.
4. Discard the test or confirm the reviewed changes site-wide. A History restore point must succeed first. Per-page rules still take priority. Check the live result and follow real visitor impact in Intelligence.

Dashboard and Performance Score show a local diagnostic out of 100. Each measured category counts equally. The worst measured page in each category and eligible site-wide visitor metrics determine the result. Review each deduction and rescan after changes. This score is independent of PageSpeed.

The scan requires PHP DOM and self-requests to final local HTML addresses. Each request is limited to 2 MiB and four seconds. The last successful summary is site-local. Private wizard state expires after 30 minutes of inactivity. No new external service, API key or telemetry is required.

Use the sidebar to search tools and settings. Stars save favourite tools in browser storage for the current site and user. See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 66 to 69.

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

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 64 and 65.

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

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 61 to 63.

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

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 59 and 60.

### RUM Find a fix (2.6.1 and 2.6.2)

Open **RUM → Worst offenders → Find a fix**. Visitor timing evidence guides the
recommendation and the settings link. If a server response dominates, review Cache
even if the page also contains a blocking script. A failed page scan still shows
available visitor evidence, with no site-wide change offered. Purge cached pages
after updating so visitors receive the latest capture script.

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 31 and 32.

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

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 6 to 8.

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

See the [4.1.3 user guide](MBR-Performance-User-Guide-v4.1.3.pdf), pages 57 and 58.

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

Settings live under **MBR Performance** in the admin toolbar. A 110-page user guide (PDF) is bundled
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
from littlewebshack.com. The 4.1.3 manifest includes a SHA-256 digest for checking the release ZIP.

---

## Development

```
mbr-performance.php              bootstrap, constants, update checker
includes/
  mbrpe-bootstrap.php            module loading, defaults, migrations, activation
  class-audit.php                site audit queue, controls, comparisons and schedules
  class-audit-store.php          content discovery, page records and league table queries
  class-audit-evidence.php       script, stylesheet and image evidence
  class-audit-report.php         local CSV and PDF downloads
  class-smart.php                analysis, preview and commit workflow
  class-smart-analysis.php       page evidence, profiles and scoring
  class-smart-preview.php        short-lived request-only settings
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

The PHP suite includes tests/command.php for permissions, sample matching, retention and exports. Run **node tests/command-ui.cjs** with jsdom to check dashboard controls, selection, action states, stale previews and report settings. Navigation coverage lives in tests/smart-ui.cjs.

The PHP suite includes tests/cache-intelligence.php for cache checks, exclusions, history and warming. Run **node tests/cache-intelligence-ui.cjs** with jsdom to check trends, page selection, rules, scheduling, comparisons and recommendations.

The PHP suite includes tests/db-manager.php for protected data, stale previews, flag changes, transaction rollback, expiry and scheduling. Run **node tests/db-manager-ui.cjs** with jsdom to check filtering, permissions, preview invalidation, confirmation and the ten manual database action requests.

The PHP suite includes tests/vitals.php for field distributions, phase evidence, private previews and verified settings changes. Run **node tests/vitals-ui.cjs** with jsdom to check charts, LCP phases, event grouping and private attribution.

The PHP suite includes tests/asset-lab.php for inventory validation, two-width CSS checks, preview proofs, review requirements, exact-page saves and rollback conflicts.

Set `MBR_SERVER_RENDER` to a temporary HTML file before running the PHP suite. Run **node tests/server-ui.cjs** with jsdom for profile collection, timings, audit findings, task controls and Server Doctor.

The PHP suite checks toolbar order, permissions, cache availability, page context and subdirectory URLs. Set `MBR_WP_INCLUDES` to enable native WordPress toolbar rendering. Optionally set `MBR_TOOLBAR_RENDER` to a temporary file prefix to save admin, public and 404 HTML samples.

Set `MBR_MEDIA_RENDER` to a temporary HTML file before running the PHP suite. Run **node tests/media-ui.cjs** with jsdom for image findings, responsive suggestions, comparisons, duplicate review and automation settings.

Set `MBR_THIRD_RENDER` to a temporary HTML file for the PHP suite. Set `MBR_WP_INCLUDES`
to a WordPress 6.8.3 wp-includes directory for native script and tag processor checks.
Run **node tests/third-ui.cjs** with jsdom for provider views, script triggers and iframe controls.

Set `MBR_LAB_RENDER` to a temporary HTML path before running the PHP suite.
Run **node tests/lab-ui.cjs** with jsdom to check metrics, unavailable readings,
filters, inspector controls, history and CSV/PDF generation.

Set `MBR_AUDIT_RENDER` to a temporary HTML path before running the PHP suite.
Run **node tests/audit-ui.cjs** with jsdom and jQuery to check progress, forms and
report navigation. The suite also writes sample CSV and PDF reports beside the HTML.

Set MBR_ASSETS_RENDER to a temporary HTML filename before running the PHP tests.
Set `MBR_SMART_RENDER` to a temporary HTML path before running the PHP suite.
Run **node tests/smart-ui.cjs** with jsdom and jQuery to check navigation, search,
page selection and private comparison forms. Keep the setting anchors in
`includes/admin/tabs/settings-index.php` in sync with the settings templates.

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
