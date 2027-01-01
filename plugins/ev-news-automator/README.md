# EV News Automator

WordPress plugin for **Car Life by Dani**. Collects English-language EV news from configured RSS feeds and web sources, translates and summarises each article into Bulgarian using AI, stores the results in a Google Sheet, and drafts a Bulgarian podcast script on recording day.

---

## What it does

1. **Collects** articles from RSS feeds and HTML pages on a configurable schedule (cron or manual trigger).
2. **Summarises** each new article — scrapes the article body (first 1500 chars; falls back to the RSS excerpt) and sends it with the title and publication date to an OpenRouter AI model, which returns a Bulgarian headline and a 2–3 sentence answer-first (AEO) summary. The writing rules live in editable prompt files — see [AEO content rules](#aeo-content-rules).
3. **Stores** results in a Google Sheet (one tab per recording session). Deduplicates against existing URLs. Trims the sheet to a configurable maximum.
4. **Tracks engagement** — votes and article clicks are counted on the site itself (`ENA_Votes`: one plugin-owned table `{prefix}ena_votes` + REST routes under `/wp-json/ena/v1/`), so ad blockers can't hide them and counts are live. Every collection run copies the totals into the sheet (upvote E, downvote F, clicks G). After syncing, sorts the sheet by upvote DESC → pub_date DESC → added_date DESC and trims oldest zero-upvote rows to the configured maximum.
5. **Syncs to live** — pushes the current sheet tab's articles into a WordPress option (`ev_news_live_articles`). Display order: articles added *today* (calendar-day match on `added_date`, same cutoff the "new" badge uses — not a rolling 24-hour window) first (sheet order preserved), followed by older articles (sheet order preserved). The theme reads this option to render the **EV News Feed** page (`/ev-news-feed/`) — a standalone public page with an Instagram-style mobile feed and a desktop grid layout. Each card shows upvote/downvote buttons; votes are counted locally (live counts loaded on page view) and also pushed to GA4 as events for reporting.
6. **Generates a podcast script** on recording day — re-copies the local vote/click counts and re-sorts the sheet (same upvote DESC → pub_date DESC → added_date DESC order as the daily collection run, so the script always matches what's in the sheet), then for each of the top N articles writes the sheet's title, link, verbatim description, and an AI-generated «Резюме» brief to a configured Google Doc. The brief is written from the scraped article body in AEO shape: one exact question a listener would ask, then a flowing answer paragraph (falls back to title + description if the page can't be fetched).
7. **Adds a single article manually** — from the Dashboard, an admin can paste a URL not covered by any configured source. It's scraped and summarised through the exact same AI call as the automatic pipeline, then appended, sorted, trimmed, and synced to the live feed like a normal collection run (skipping the engagement refresh and push-notification steps, which don't apply to a single ad-hoc add).

---

## Requirements

- WordPress 6.4+, PHP 8.1+
- WP-CLI (for running smoke tests)
- **OpenRouter** account and API key
- **Google Cloud project** with these APIs enabled:
  - Google Sheets API
  - Google Drive API
  - Google Docs API
  - Google Analytics Data API
- A **Google Service Account** with a downloaded JSON key file
- A **GA4 property** with `ev_news_click`, `ev_news_upvote`, and `ev_news_downvote` events, and `article_url` registered as an event-scoped custom dimension

---

## Local development setup

This repo is a monorepo. The plugin lives at `plugins/ev-news-automator/` and is symlinked into a Local (by Flywheel) WordPress installation:

```bash
# From the Local site's wp-content directory
ln -s /path/to/repo/plugins/ev-news-automator ev-news-automator
```

The theme follows the same pattern:

```bash
# From the Local site's wp-content/themes directory
ln -s /path/to/repo/theme carlifebydani
```

---

## Installation (production)

1. Copy (or symlink) `plugins/ev-news-automator/` into `wp-content/plugins/`.
2. Activate the plugin in **WordPress → Plugins**.
3. Go to **EV News → Settings** and fill in all fields (see below).
4. Run the smoke test suite to verify every integration before going live.

---

## Settings

| Field | Description |
|---|---|
| OpenRouter API Key | Secret key from openrouter.ai. Leave blank to keep the existing value. |
| OpenRouter Model | Only OpenAI Luna and nano models; anything else is replaced with the default `openai/gpt-6-luna`. |
| Google Spreadsheet ID | ID from the Sheet URL: `.../spreadsheets/d/{ID}/edit`. |
| Drive Folder ID | Google Drive folder where podcast docs are created. |
| Podcast Script Document ID | ID of the Google Doc the plugin appends podcast scripts to. Create the doc, share it with the service account as Editor, paste the ID here. |
| Service Account JSON Path | Absolute server path to the service account key file. Must be outside webroot. |
| GA4 Property ID | Numeric GA4 property ID (e.g. `427729375`). Only used by test-04 since 1.4.0 — votes and clicks are counted locally. |
| Upcoming Session Page ID | WordPress page ID for the live news placeholder page. Leave `0` to disable. |
| Max Articles | Maximum rows kept in the active sheet tab. After every sort (upvote DESC → pub_date DESC → added_date DESC), the bottom rows are trimmed; zero-upvote articles with the oldest pub_date are removed first. |
| Collection Interval | How often the cron job runs (15 min / 30 min / 1 hr / 6 hr / 12 hr / daily). |
| Podcast Recording | Day and time the podcast script generation cron fires. |
| News Sources | One source per line: `https://example.com/feed rss` or `https://example.com html`. Method defaults to `rss`. |
| Email error alerts | On by default. Emails `admin_email` whenever the plugin logs an error, with the run's full transcript attached. Rate-limited to one email per 15 minutes. |

### Google service account permissions

The same service account JSON is used for all Google integrations. It needs:

- **Google Sheet** — Editor (share the sheet with the service account email)
- **Google Drive folder** — Editor (share the folder with the service account email)
- **Google Docs** — Editor on the podcast script doc (share the doc with the service account email)
- **GA4 property** — Viewer (GA4 → Admin → Property Access Management → add the service account email)

### GA4 custom dimension

Register `article_url` as a custom dimension in GA4 — it is shared by all three tracking events:

**GA4 → Admin → Custom definitions → Custom dimensions → Create**
- Dimension name: `article_url`
- Scope: Event
- Event parameter: `article_url`

This one dimension covers `ev_news_click`, `ev_news_upvote`, and `ev_news_downvote` events. All three fire `article_url` as the event parameter so the same dimension is used for click tracking, upvote sync, and downvote sync.

---

## Smoke tests

All tests use WP-CLI and must be run from the WordPress root directory.

### Run the full suite

```bash
bash wp-content/plugins/ev-news-automator/tests/run-all.sh
```

Flags:

| Flag | Effect |
|---|---|
| `--skip-docs` | Skip test-03. Use this for routine checks — test-03 appends content to the real podcast Google Doc. |
| `--continue` | Run all tests even if one fails (default: stop on first failure). |

### Run individual tests

```bash
# Test 01 — Scraper + OpenRouter
# Fetches up to 3 articles per source, runs each through OpenRouter,
# saves results to tests/output/test-01-*.json. Nothing written to Sheets.
wp eval-file wp-content/plugins/ev-news-automator/tests/test-01-scraper-openrouter.php

# Test 02 — Google Sheets
# Verifies auth, lists tabs, detects the active session sheet,
# appends a test row, updates its click count, then deletes it.
# Leaves the sheet in its original state.
wp eval-file wp-content/plugins/ev-news-automator/tests/test-02-google-sheets.php

# Test 03 — Google Docs
# Appends a test section to the test podcast doc, then generates AEO «Резюме»
# briefs for 3 rows of a tab (default 20.10.2026) and writes them to the doc.
# The appended content must be removed manually from the Google Doc afterwards.
wp eval-file wp-content/plugins/ev-news-automator/tests/test-03-google-docs.php [tab]

# Test 04 — Google Analytics
# Verifies the service account can query the GA4 property and fetch
# ev_news_click events. Zero results is expected on a fresh install.
wp eval-file wp-content/plugins/ev-news-automator/tests/test-04-google-analytics.php

# Test 05 — AEO prompt A/B (exploration)
# Legacy vs production vs tests/prompts/*.txt variants on the same articles → side-by-side report.
wp eval-file wp-content/plugins/ev-news-automator/tests/test-05-aeo-prompt-ab.php [tab|rss] [limit] [body|excerpt]

# Test 06 — analyze() contract + AEO regression gate (run after any prompt change)
# Fails on contract/format breaks; reports lengths, on_topic agreement with the pre-1.3.0
# prompt, numbers not found in the source, and markets not named early.
wp eval-file wp-content/plugins/ev-news-automator/tests/test-06-analyze-contract.php [tab|rss] [limit] [body|excerpt]
```

Test output (JSON logs) is written to `tests/output/` and is git-ignored.

### Deployment checklist

Run the suite after every new deployment or configuration change:

```
[ ] test-01 passes  — scraper and AI summarisation working
[ ] test-02 passes  — Google Sheets read/write working
[ ] test-03 passes  — Google Docs append and Drive folder working
[ ] test-04 passes  — GA4 property access granted, custom dimension registered
[ ] test-06 passes  — after any change in prompts/ (AEO contract + regression gate)
```

---

## AEO content rules

The Bulgarian titles, descriptions and the podcast «Резюме» are written with answer-engine (AEO) rules. They live as editable prompt files in `prompts/`:

- `prompts/aeo-rules.md`: shared rules (answer first, explicit subjects, absolute dates, attribution, market/audience rules)
- `prompts/analysis-system.md`: title + description + on_topic/tags/region (sheet columns A/B/J/K/L)
- `prompts/podcast-summary.md`: the «Резюме» brief in the podcast Doc

Rationale, soft length targets and how to test a change: [docs/AEO_CONTENT_GUIDELINES.md](docs/AEO_CONTENT_GUIDELINES.md).

---

## Theme integration: EV News Feed page

The plugin writes `ev_news_live_articles` (a JSON-encoded array) to `wp_options` after every collection and sync run. The theme reads this option to power the **EV News Feed** page.

**Theme files:**

| File | Role |
|---|---|
| `page-ev-news-feed.php` | WordPress page template (`Template Name: EV News Feed`). Reads `ev_news_live_articles`, renders mobile feed + desktop grid. |
| `template-parts/ev-news-feed/card.php` | Single article card. Mobile: 70 vh full-bleed image with gradient overlay and title at bottom. Desktop: horizontal flex with thumbnail left, content right. |

**Article fields rendered** (from `ev_news_live_articles`):

| Field | Used for |
|---|---|
| `title` | Card headline |
| `link` | External link (opens in new tab with `rel="nofollow"`) |
| `source` | Source domain label (red, uppercase) |
| `description` | 2-line summary clamp |
| `pub_date` | Publication date in the card eyebrow |
| `upvote` | Count shown on the green upvote button |
| `downvote` | Count shown on the red downvote button |
| `added_date` | Drives the green "new" icon (shown when `added_date === today`) |

**Click counting** is wired via `data-ev-news-article` + `data-article-id` attributes on all article links. `ev-news-tracking.js` POSTs `/wp-json/ena/v1/open` (counted as unique clickers per article → sheet column G) and also pushes an `ev_news_click` event to `dataLayer` for GA4 reporting.

**Voting** is handled by `ev-news-voting.js`. Each card has upvote/downvote buttons (`data-ev-news-upvote` / `data-ev-news-downvote`). On page load the script calls `GET /wp-json/ena/v1/votes?ids=…` for live counts and the visitor's own votes; a click calls `POST /wp-json/ena/v1/vote {id, dir}` (optimistic UI, reconciled with the response). One vote per visitor per article, switchable, enforced by the table's primary key; the visitor is identified by a random server-set HttpOnly cookie `ena_vid` (1 year, no IP stored). Writes require a same-origin request and are rate limited per IP (30 votes / 60 opens per 10 minutes; behind Cloudflare the real IP comes from `CF-Connecting-IP`, trusted only from Cloudflare ranges). Rows older than 8 weeks are pruned weekly; the sheet keeps the final numbers. `ev_news_upvote` / `ev_news_downvote` are still pushed to `dataLayer` for GA4 reporting, but nothing reads them back.

OG images are loaded asynchronously by `ogimageloader.init.js` via the server-side proxy (`admin-ajax.php?action=fetch_og_image`).

**The EV News Feed page** lives at `/ev-news-feed/` (WP ID 8851). It is a **static, permanent page** — created once, never replaced. Its content changes automatically each session as `ENA_Sync` writes the active Sheet tab's articles to `ev_news_live_articles` after every collection run.

No new WP page is created per recording session. To start a new session after a Tuesday recording, create a new Sheet tab named `DD.MM.YYYY` and trigger "Run collection now" from the plugin dashboard — the page updates immediately.

**If the page ever needs to be recreated:**
1. Create a new Page, set the title to `EV News Feed`.
2. Under Page → Template, choose **EV News Feed**.
3. Publish. Update the **Upcoming Session Page ID** setting with the new page's ID.

---

## Dashboard

**EV News → Dashboard** shows:

- **Status cards** for the last Collection, Sync, and Podcast runs
- **Action buttons** to trigger any run manually
- **AI Usage Stats** — token counts broken down by summaries vs podcast scripts, estimated words generated, OpenRouter account credit balance (click Refresh to fetch live from the API)
- **Run log** and last run transcript

---

## Architecture

```
ENA_Plugin (singleton)
├── ENA_Settings        — wp_options wrapper
├── ENA_Logger          — run log + per-step transcript stored in wp_options; emails admin_email on error
├── ENA_HTTP            — wp_remote_* wrapper with SSRF protection
├── ENA_Google_Auth     — service account → JWT → OAuth2 token (cached in wp_options)
├── ENA_Sheets          — Google Sheets API (read, append, update, delete, trim)
├── ENA_Analytics       — GA4 Data API reader (legacy since 1.4.0; only test-04 uses it)
├── ENA_Votes           — local vote/click table + /wp-json/ena/v1 REST routes (source for sheet E/F/G)
├── ENA_Docs            — Google Docs + Drive API (create, append sections, move)
├── ENA_OpenRouter      — chat completions + local token usage tracking
├── ENA_Scraper         — RSS and HTML article fetching
├── ENA_Collector       — orchestrates scrape → summarise → append → trim
├── ENA_Sync            — pushes sheet rows to wp_options for the live theme feed
├── ENA_Podcast         — orchestrates scrape → AI script → append to Google Doc
├── ENA_Cron            — WP-Cron schedule registration and hook handlers
└── ENA_Ajax            — admin-ajax.php handlers for dashboard buttons
```
