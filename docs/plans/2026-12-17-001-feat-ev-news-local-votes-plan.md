# EV News votes: local counting instead of GA4

**Status:** Approved 2026-12-17 with the decisions in §0; implemented on branch `feature/ev-news-local-votes` (plugin 1.4.0, theme 1.1.6), not yet deployed.
**Date:** 2026-12-17
**Scope:** `plugins/ev-news-automator/` (storage, REST, sync) and `theme/js/ev-news-voting.js` (+ optionally `ev-news-tracking.js`)

---

## 0. Decisions (review of 2026-12-17)

| Question | Decision |
|---|---|
| Clicks | Count them locally too (unique clickers) **and** keep writing them into sheet column G. G may be retired from the sheet later. |
| GA4 events | Keep firing all three (`ev_news_click/upvote/downvote`); nothing reads them back. |
| Cutover | **Immediately** on deploy, the current tab included. The first half-week is a live test window, then a stable version next week. The §5 tab gate was dropped as a result. |
| Rate limit | Yes, at the generous level proposed (30 votes / 10 min / IP; opens 60) so users behind shared mobile IPs aren't cut off. |

---

## 1. How it works today

```
click ▸ ev-news-voting.js ──dataLayer──▶ GTM ▸ GA4 (blocked by ad blockers)
                    │
                    └─ cookie ev_news_v  (<8hex id><u|d|U|D> per article on the page, 30 days)

daily cron ▸ ENA_Cron::refresh_analytics()
           ▸ ENA_Analytics::fetch_upvotes/downvotes/clicks()  (GA4 Data API, 7-day window, url ≤100 chars)
           ▸ ENA_Sheets::update_column(E|F|G)                  (written back into the weekly tab)
           ▸ sort_sheet (upvote DESC) ▸ trim_to_max ▸ ENA_Sync ▸ option ev_news_live_articles
feed page ▸ renders counts from ev_news_live_articles (frozen until the next collection run)
podcast   ▸ refresh_analytics(source tab) ▸ sort ▸ top-N → script
```

### Problems

| # | Problem | Root cause |
|---|---|---|
| P1 | Votes from people using ad blockers or who decline consent are never counted | Counting rides on GTM/GA4, which ad blockers block outright |
| P2 | Counts lag by hours to a day | GA4 processing latency, and counts reach the feed only at the next collection run (`collection_interval` = daily) |
| P3 | Other visitors never see a vote until the next run | Counts on the page come from a snapshot option, not live data |
| P4 | Voted state is lost after 30 days, and on Safari after 7 days (ITP limit on cookies set by script) | State lives only in a cookie written by JavaScript |
| P5 | Counts can be double-counted on reload (`applyStoredState()` adds +1 even after GA4 already includes the vote) | The client can't tell whether the server count already includes its vote |
| P6 | The 7-day GA4 window and 100-character URL truncation | GA4 API limits (worked around with a prefix map) |
| P7 | Complex client logic (fixed-width cookie, `fired` flags, legacy migration, pruning) | It exists only to work around P1–P5 |

Clicks (`ev_news_click` → column G) have the same P1/P2 problem. Sorting and the podcast ranking use **upvotes** (column E), not clicks.

---

## 2. Requirements

1. Count votes on our own server: ad blockers can't block them, and counts are real time.
2. One vote per person per article, with switching between up and down (same UX as today).
3. Votes are visible to everyone as soon as they're cast.
4. The Google Sheet stays the editorial record: columns E/F (and G) keep driving sort, trim and podcast ranking. Nothing downstream changes.
5. The smallest possible footprint in WordPress. Everything belongs to the plugin and is removed on uninstall.
6. Keep working if Cloudflare HTML edge caching is turned on later (`docs/CLOUDFLARE_HTML_CACHING_HANDOFF.md`).
7. No personal data stored long term.

---

## 3. Storage options

| | A. One custom table (recommended) | B. "votes" log tab in the Google Sheet | C. JSON in `wp_options` |
|---|---|---|---|
| WP footprint | 1 table, owned by the plugin, dropped on uninstall | none | 1–N options |
| One vote per person | `UNIQUE(article, voter)`, enforced by the DB | only when totals are computed (later) | in PHP, race-prone |
| Concurrent votes | atomic upsert | atomic append | read-modify-write → **lost votes** under concurrency |
| Latency per vote | ~5 ms | 300–1000 ms Google round trip per click (OAuth token + append) | ~5 ms, but rewrites the whole blob |
| Real-time counts for visitors | yes, one indexed query | no (would need Sheets reads per page view, quota) | yes |
| When Google is down | votes still counted | **votes lost** (or needs a local queue = storage anyway) | still counted |
| Growth | small, pruned by cron | grows forever in the sheet | blob grows with every vote, rewritten on each write |

**Recommendation: A.** The rule "don't add tables for every small tweak" is right, but this isn't a small tweak. It is the plugin's own data, the same thing Action Scheduler, Yoast, Redirection and Wordfence each do. What dirties a WordPress install is data that outlives the code that created it. A table the plugin creates, versions, prunes and drops on uninstall doesn't do that. Options B and C each trade that cleanliness for lost votes or a hard dependency on Google, which is the very problem we're trying to remove.

Guardrails that keep A clean:
- Exactly **one** table. No meta tables, no second "counters" table (totals are a `GROUP BY` over at most a few thousand rows).
- Rows are pruned after the article's tab is frozen, so the table stays at a few thousand rows at most.
- `uninstall.php` drops the table and deletes the new options.
- Install and upgrade use a version option checked on `plugins_loaded`, **not** only the activation hook: deploys replace the plugin by ZIP upload in WP Admin (`docs/DEPLOYMENT.md`), which never fires activation.

---

## 4. Target design

### 4.1 Table `{$wpdb->prefix}ena_votes`

```sql
CREATE TABLE wp_ena_votes (
  article_id  CHAR(32)     NOT NULL,   -- md5(link), same value as the feed's existing data-article-id
  voter_id    CHAR(32)     NOT NULL,   -- random id from the visitor's cookie, never an IP
  dir         TINYINT      NOT NULL,   -- 1 = up, -1 = down
  url         VARCHAR(2048) NOT NULL,  -- full link, used to map back to sheet rows (no 100-char cut)
  created_at  DATETIME     NOT NULL,
  updated_at  DATETIME     NOT NULL,
  PRIMARY KEY (article_id, voter_id),
  KEY created (created_at)
);
```

- Casting or switching a vote is a single `INSERT … ON DUPLICATE KEY UPDATE dir = VALUES(dir), updated_at = …`. That's atomic and can't create duplicates.
- Totals: `SELECT article_id, SUM(dir=1) up, SUM(dir=-1) down FROM … WHERE article_id IN (…) GROUP BY article_id`. That's ≤ 50 ids, served from the primary key.
- Clicks (if in scope, see §7 Q1) go in the **same table**, not a new one. Two ways:
  (a) store them as `dir = 0` rows keyed on (article, voter), which gives unique clickers and fits the "count people" goal; or
  (b) keep raw click totals in one non-autoloaded option, `ena_click_counts` (`{md5: int}`), updated with a lock. Recommended: (a), since it needs no new structure.

### 4.2 Voter identity and double-vote prevention

- **Server-set cookie** `ena_vid`: 32 random hex characters, `HttpOnly; Secure; SameSite=Lax; Path=/; Max-Age=1 year`, issued by the REST endpoint the first time it's needed.
  - Set by the server (not by `document.cookie`), so Safari's 7-day cap on script-set cookies doesn't apply → fixes P4.
  - Fixed size (~45 B), so the 4 KB overflow class of bug can't recur.
  - Functional, not tracking: it's needed to prevent double votes and holds no browsing data. Keep it outside the cookieconsent categories, as `ev_news_v` is today. *Check the site's cookie policy text and add one line about it.*
- The **voted state comes from the server** ("mine" in the GET response). The client no longer stores vote state, so the cookie encoding, `fired` flags, pruning and migration code all go away (P5, P7).
- The limit is the same as today: clearing cookies or using another browser lets someone vote again. That's the right tradeoff for a news-feed thumbs-up. A server-side limit (§4.4) stops scripted spamming.

### 4.3 REST API (namespace `ena/v1`, class `ENA_Votes`)

| Route | Method | Body / query | Returns |
|---|---|---|---|
| `/ena/v1/votes` | GET | `?ids=<md5>,<md5>…` (≤ 60) | `{counts:{id:{up,down}}, mine:{id:"up"\|"down"}}` |
| `/ena/v1/vote` | POST | `{id, dir:"up"\|"down", url}` | the same shape, for that one article |
| `/ena/v1/open` *(only if clicks are in scope)* | POST via `navigator.sendBeacon` | `{id, url}` | 204 |

- **Validation:** the `id` must be in the current `ev_news_live_articles` snapshot (or the recently frozen tabs' ids), and `url` must hash to `id`. This blocks voting on arbitrary strings and filling the table with junk.
- **No WP nonce:** anonymous visitors on a page that may be cached at the edge can't carry a fresh nonce. Use instead: a same-origin `Origin`/`Referer` check, the `ena_vid` cookie required for POST (issued by the GET call), and a rate limit.
- **Ad-block-safe naming:** paths and payload keys avoid `track`, `analytics`, `collect`, `event`, `beacon`, `click`, `pixel` (EasyList/uBlock patterns). `/wp-json/ena/v1/vote` and `/open` are neutral.
- **Cache headers:** `Cache-Control: no-store` on all routes. Note that the handoff doc already excludes `/wp-json/*` from Cloudflare caching.

### 4.4 Abuse limits

- Per-IP limit: a transient keyed on `sha256(ip + daily salt)`, e.g. **30 vote writes per 10 minutes**. The salted hash lives only in the transient (≤10 min) and is never in the table.
- **Behind Cloudflare, `REMOTE_ADDR` is a Cloudflare edge IP.** Read `CF-Connecting-IP`, and trust it only when `REMOTE_ADDR` falls in Cloudflare's published ranges. Otherwise everyone shares one bucket.
- Per-voter limit: the `UNIQUE` key already caps each voter at one row per article.

### 4.5 Frontend (`ev-news-voting.js` rewrite, ~60% smaller)

1. On load (only when vote buttons exist): `GET /ena/v1/votes?ids=…` → write the live counts into the badges and mark the "mine" buttons as voted/disabled. Server-rendered numbers stay as the no-JS / failure fallback.
2. On click: update the UI optimistically → `POST /vote` → reconcile the badges with the counts in the response; on error, revert and show a subtle shake (no alert).
3. Delete the legacy cookies once (`ev_news_v`, `ev_news_votes`).
4. **GA4 events:** keep `dataLayer.push` for `ev_news_upvote`/`downvote`/`click` as fire-and-forget analytics (see §7 Q2). Nothing reads them back any more.

### 4.6 Page render

- `card.php` keeps rendering counts from the snapshot. `ENA_Sync::run()` overlays the live table totals when it builds `ev_news_live_articles`, so even without JS the HTML is at most one collection run old.
- Optional: in `page-ev-news-feed.php`, overlay live totals at render time (one `IN (…)` query). That's only worth doing while the HTML isn't edge-cached; the GET call covers the cached case.
- **Feed order stays as it is:** the order is re-sorted at each collection run, not live. That keeps the list from jumping while someone reads it.

### 4.7 Sheet sync and podcast: a drop-in source swap

`ENA_Cron::refresh_analytics()` keeps its signature and all three call sites (pipeline, freeze-window feed tab, outgoing tab on rotation, podcast). Only the data source changes:

```php
// before
$upvotes = $analytics->fetch_upvotes( $urls );        // GA4, delayed, ad-blocked
// after
$upvotes = $votes->counts_for_urls( $urls, 'up' );    // local table, exact, [url => int]
```

- New `ENA_Votes::counts_for_urls( array $urls, string $kind ): array` matches the `ENA_Analytics` return contract (`[url => int]`, every URL seeded at 0). `update_column`, sort, trim and podcast stay untouched.
- Rename the step to `refresh_engagement()` (keep `refresh_analytics()` as a one-line alias for a release).
- The sheet is now **a copy of the table** at each run. Since local writes are real time, the cron can also run a cheap refresh more often than daily if wanted (not needed for v1).

### 4.8 Retention

- Weekly WP-Cron `ena_votes_prune`: delete rows whose `created_at` is older than **8 weeks**. By then the article's tab has been frozen in the sheet for at least 6 weeks, and the sheet keeps the final numbers.
- Expected size: about 50 articles/week × votes per article. Even at 10× today's usage that's low thousands of rows.

---

## 5. Cutover (superseded: see §0, cutover is immediate)

The risk: during the freeze window the pipeline refreshes the **feed tab** and the **outgoing tab** as well as the collection tab. If one of those holds GA4 numbers and we overwrite it with local counts (starting at 0), its rankings collapse.

- New option `ena_votes_since_tab` = the first `DD.MM.YYYY` tab counted locally.
- `refresh_engagement()` writes local counts only to tabs `>= ena_votes_since_tab`. Older tabs keep their GA4 values, frozen, and nothing overwrites them.
- **Deploy timing:** deploy any day, and set `ena_votes_since_tab` to the **next** collection tab. Until that tab starts, the old GA4 path keeps running for the current tab (both paths live behind the cutover check). One release, no flag day.
- After two full weeks on local counts: delete `ENA_Analytics` (or keep it only for the dashboard, see §7 Q2), along with the GA4 property-ID requirement for collection and the `analytics.readonly` scope.

---

## 6. Implementation steps

| # | Step | Files | Size |
|---|---|---|---|
| 1 | `ENA_Votes`: schema + `maybe_install()` (version option `ena_votes_db_version`, `dbDelta`, hooked on `plugins_loaded`) | new `includes/class-ena-votes.php`, `ev-news-automator.php` | S |
| 2 | Data methods: `cast()`, `totals_for_ids()`, `mine()`, `counts_for_urls()`, `prune()` | `class-ena-votes.php` | S |
| 3 | REST routes + validation + rate limit + Cloudflare-aware IP + `ena_vid` cookie | `class-ena-votes.php` (or `class-ena-rest.php`) | M |
| 4 | Rewrite the voting JS to use GET/POST, drop the cookie state, delete legacy cookies | `theme/js/ev-news-voting.js` | M |
| 5 | Source swap in `refresh_analytics` → `refresh_engagement`, cutover gate, overlay live totals in `ENA_Sync` | `class-ena-cron.php`, `class-ena-podcast.php`, `class-ena-sync.php`, `class-ena-plugin.php` | S |
| 6 | Prune cron + uninstall cleanup (drop table, delete options) | `class-ena-cron.php`, `uninstall.php` | S |
| 7 | *(if Q1 = yes)* Clicks via `sendBeacon` → `/open`, column G from the local count | `theme/js/ev-news-tracking.js`, `class-ena-votes.php` | S |
| 8 | Admin dashboard: votes today / this week, top articles, the last-50 vote log (replaces "is GA4 OK" debugging) | `admin/views/dashboard-page.php` | S |
| 9 | Tests: install/upgrade idempotent, cast/switch/duplicate, rate limit, cutover gate, `counts_for_urls` contract | `tests/test-NN-votes.php` | M |
| 10 | Docs: update memory note, `README.md`, how-it-works page; mark the GA4 sync as legacy | various | S |
| 11 | Version bump: plugin minor (1.4.0), theme patch | headers | – |

### Verification before deploy
- Local site with uBlock Origin + EasyPrivacy enabled: vote, reload, and confirm the count is still there and the button is still marked.
- Two browsers voting on the same article: both counts are visible right away, with no double count on reload.
- Switch up→down: up −1, down +1, one row in the table.
- Safari: voted state survives 8+ days (server-set cookie).
- Run the pipeline during a simulated freeze window: tabs before `ena_votes_since_tab` are unchanged in the sheet.
- 31 rapid POSTs from one IP → the 31st gets 429.

### Rollback
Revert the theme JS + plugin release. The table is harmless when nothing reads it. Older tabs never lost their GA4 numbers.

---

## 7. Open questions for the review

1. **Clicks too?** They have the same ad-block and lag problem, and it's ~1 small step on the same table. Recommended: **yes, as unique clickers.**
2. **Keep firing the GA4 events** for marketing reports (nothing reads them back)? Recommended: **yes**, it costs nothing and keeps the GA4 history continuous.
3. **Cutover:** the next collection tab after deploy (recommended), or reset the current tab now?
4. **Rate limit:** is 30 votes / 10 min per IP OK? Bulgarian mobile carriers put many users behind shared IPs (CGNAT), so this shouldn't be much lower.
5. **Retention:** 8 weeks OK?
