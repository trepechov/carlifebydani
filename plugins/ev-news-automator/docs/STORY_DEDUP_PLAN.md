# Same-story filter at ingestion — plan

Status: **IMPLEMENTED 2026-12-19 as plugin 1.5.0 (uncommitted, undeployed)**; default `dedup_mode` = filter.

What shipped (differs from the plan below): `includes/class-ena-story-dedup.php` (+ `ENA_OpenRouter::dedup_match/dedup_verify`,
`ENA_Sheets::recent_rows`), table `ena_dup_skips`, settings `dedup_mode` (off/log/filter) and `dedup_model`
(default `openai/gpt-6-luna-pro`, separate from the summary model because gpt-5-nano returns no matches), a
**second per-pair verifier call** (`prompts/story-dedup-verify.md`: a pair is dropped only if the verifier confirms it),
candidates chunked at 40 per call, dashboard list "Skipped duplicate stories" with **Add anyway**.

Step-0 eval (tests/test-08, 300 labelled rows, 3-day window): Opus one-call 59-61% precision / 65-71% recall
(fails gate); + strict verifier 100% / 52%; Sonnet + relaxed verifier 100% precision (0 false drops) / 33% recall with
one failed batch. Shipped anyway on the owner's decision: a missed duplicate costs one extra row, a false drop is the
only real harm, and precision held at 100%. Recall is the thing to tune from real `ena_dup_skips` / run-log data.
Model comparison (same replay, relaxed verifier, all 0 false drops): Sonnet 5.5 33% recall, openai/gpt-6-luna 58%,
**openai/gpt-6-luna-pro 67% (chosen default)**; luna/luna-pro cost $0.10/$0.50 per M tokens, far below Sonnet.
Known limits: 3-day window caps recall near 91%; Sonnet first stage is cautious (more eager first-stage prompt is the
obvious next tweak, the verifier already guards precision).

## Goal

When the collector finds an article that is the same story as one **already in the recent tabs** (or
as another article in the same batch), it is **not added**. Forward-looking only: existing sheet
rows and old tabs are never touched, there is no new sheet column, and the feed/sync/podcast code is
unchanged.

## Evidence (read-only sample)

Hand-clustered the last 3 prod tabs (08.12, 15.12, 22.12): 31 of 300 articles (10.3%) were a repeat
of a story already present; 24 stories, 8 of them 3×. 4 of the 24 re-appeared 3–9 days later in the
next tab. Full list: `reports/ev-news/2026-12-17-duplicate-analysis.md`. That list doubles as the
answer key for the step-0 eval below (used for testing only, nothing is written back).

Why not a rule: a tag-overlap rule measured ~50% precision (three different Rivian R2 stories share
tags) and misses untagged or inconsistently tagged rows. "Same event" needs an LLM judgement.

## Design

### Where it plugs in

`ENA_Collector::run()`, after URL dedup (`class-ena-collector.php`, the `dedupe` step) and **before**
the `analyze()` loop:

```
scrape → URL dedup → [NEW] same-story filter → analyze() only the survivors → append
```

Filtering before `analyze()` also saves the per-article page scrape and the big LLM call for the
~10% that would be dropped.

### The check: one batched call per run

New `ENA_OpenRouter::find_same_story( array $candidates, array $existing )`, prompt in
`prompts/story-dedup.md` (same loading pattern as `analysis-system.md`).

- **Candidates** (this run's new articles): `id | source | pub_date | original title | excerpt ≤200 chars`.
- **Existing**: rows from the same 3 newest tabs `existing_urls()` already reads
  (`recent_session_tabs()`), limited to `pub_date` within ±3 days of the candidates, capped ~150:
  `id | source | pub_date | bg_title | first sentence of bg_summary`. Comparing an English title with a
  Bulgarian one is fine for the model, and the numbers/names in titles carry the match.
- **Output**: `{"matches":[{"id":"n3","same_as":"e17","reason":"…"}]}` where `same_as` is an existing
  id or another candidate id.
- **Prompt rule**: "same specific event or announcement". Same brand or model alone is not a match;
  a follow-up or reaction (stock drop after the news) is not a match; **when unsure, no**.
  Negative examples: the Rivian R2 stories, Tesla Model 3 price vs range.
- Temperature 0. Skipped entirely when there are 0 candidates, or 0 existing + 1 candidate.

### Which copy wins

- Existing row always wins over a candidate (first seen keeps its votes; nothing already live changes).
- Within a batch, the earliest `pub_date` wins; a same-day tie goes to the earlier source in the
  settings list. Only the winner continues to `analyze()`.
- Not in v1: swapping in a "better" source later (the original press release over a rewrite).

### Dropped means remembered, not forgotten

A dropped article is not in the sheet, so on the next run its URL is "new" again and would be
re-judged every run. That wastes calls and can flip-flop (dropped at 10:00, added at 11:00 when the
candidate set differs). So every decision is stored:

- Small table `{prefix}ena_dup_skips` (`url`, `same_as_link`, `reason`, `source`, `decided_at`),
  created the way `ENA_Votes` creates `ena_votes`. Pruned after ~7 days (older than the article age
  cutoff, so it can never come back anyway).
- `run()` treats these URLs like `existing_urls()`: skipped before the LLM call.
- It is also the **audit trail**: the admin page lists what was filtered, which story it matched and
  why, and offers **"Add anyway"** (force-appends that URL, removes it from the skip table).
  This is the undo for a false match, since nothing is written to the sheet.

### Failure mode: fail open

Call fails (429, parse error, missing key) or returns invalid ids → log a `warn`, add every candidate
as today. Never blocks collection. Ids that do not exist, self-matches and cycles are dropped during
validation.

### Manual add

`add_manual()` runs the same check against the recent tabs and shows an admin **warning**
("looks like the same story as …") but still adds the row: the editor chose that URL on purpose.

### Rollout

1. **Dry run** (setting `dedup_mode = log`): decisions are written to the skip table and the run log,
   but every article is still added. Review ~1 week of matches.
2. **Enforce** (`dedup_mode = filter`): matches are dropped. `off` keeps today's behaviour.

## Implementation steps

| # | Step | Files | Effort |
|---|---|---|---|
| 0 | **Offline eval.** Replay the filter over the last 4–6 prod tabs in chronological order against the labelled clusters; measure precision and recall. Also compare title+excerpt input against full BG summaries. Gate: precision ≥95%, recall ≥70% | `tests/test-07-story-dedup.php`, `prompts/story-dedup.md` | 0.5–1 d |
| 1 | `find_same_story()` + prompt loading + JSON validation | `class-ena-openrouter.php` | 0.5 d |
| 2 | Skip table: install, read/write, prune, admin list + "Add anyway" | new `class-ena-dup-skips.php`, `class-ena-ajax.php`, admin view | 0.75 d |
| 3 | Collector integration: candidate/existing sets, winner rule, `dedup_mode`, logging, fail-open; manual-add warning | `class-ena-collector.php`, `class-ena-settings.php`, `class-ena-ajax.php` | 0.5 d |
| 4 | Docs/"How it works" text, README, version bump | `class-ena-docs.php`, `README.md` | 0.25 d |

About **2–2.5 days** plus the 1-week dry run. No sheet schema change, so the `A:L` range sites,
`ENA_Sync`, `ENA_Podcast` and the theme card are untouched.

Cost: one extra call per run with candidates, ~10–15k input tokens, minus the `analyze()` calls it
saves on dropped articles.

## Risks

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| False match drops a real story | Medium | Medium | Step-0 precision gate, "unsure = no", dry-run week, audit list + "Add anyway" |
| Thin input (HTML sources have a title only) lowers recall | Medium | Low | Nothing worse than today; step 0 shows if analyzing first is worth the extra cost |
| Run order: `usort` recency and 429 early-stop interact with the filter | Low | Low | Filter runs before the loop; articles not attempted after a 429 are not recorded as skips |
| Skip table grows | Low | Low | 7-day prune |
| Interplay with the Tue 01:00 rollover | Low | Medium | Same 3-tab set as the rollover fix, so Monday's stories are already known |

## Decisions needed

1. **Filter before `analyze()` (recommended) or after?** Before is cheaper and saves scrapes; after has
   richer text (BG summary with numbers). Step 0 can measure both.
2. **Window:** ±3 days of `pub_date` across the 3 newest tabs (catches the cross-tab repeats). OK?
3. **Admin "Add anyway" list in v1**, or log-only? Recommended: in v1, it is the only undo.
