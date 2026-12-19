# AI WorkWatch Australia

A lightweight WordPress plugin that tracks **documented, verified** AI-related employment events in Australia, next to official labour statistics.

No Laravel, no separate server. Everything runs inside WordPress:

| Part | How it works |
|---|---|
| **Claude data feed** | Claude curates `data/*.json` in this repo. The plugin pulls them on schedule or on demand (WorkWatch → Data sources → Sync). |
| **Review queue** | Every new or changed event lands as *pending*. Only events you approve appear publicly or count. |
| **Counters** | Verified reductions today / month / year / all time, planned reductions and jobs created, all calculated in SQL. |
| **ABS statistics** | Pulls series you choose from the ABS Data API (no key). Dataflow search is built in. |
| **AI engine (optional)** | "Sign in with OpenRouter" (OAuth PKCE, no key to paste). Discovers articles via RSS/GDELT, keyword-filters, de-duplicates, and asks a cheap model for a structured extraction that goes to the review queue. Hard daily and monthly budgets. |
| **Updates** | Bump the version and push to `main`; the GitHub Action publishes release `vX.Y.Z` with `ai-workwatch.zip`. The plugin turns on WordPress auto-updates for itself (Settings → Auto-update plugin), so new releases install on their own. |
| **Health check** | `/wp-json/aiww/v1/status` shows plugin version, last feed sync, errors and event counts. No secrets. |

## Install

1. Download `ai-workwatch.zip` from the latest [release](../../releases).
2. WordPress → Plugins → Add New → Upload Plugin.
3. Settings → General → Timezone: **Brisbane**.
4. WorkWatch → Data sources → **Sync feed now**.
5. Put `[ai_workwatch_dashboard]` on a page (for example `/ai-jobs-tracker/`).

## Shortcodes

| Shortcode | Shows |
|---|---|
| `[ai_workwatch_dashboard]` | Everything on one page |
| `[ai_workwatch_counter]` | National verified counter |
| `[ai_workwatch_events limit="10" category="" scope="QLD"]` | Latest verified events |
| `[ai_workwatch_occupations]` | Searchable occupation and AI exposure table |
| `[ai_workwatch_briefing count="1"]` | Latest daily briefing |
| `[ai_workwatch_stats label="…"]` | Chart of one ABS series |
| `[ai_workwatch_methodology]` | Methodology and limitations |

## Data rules the code enforces

- Unknown job numbers stay unknown (`NULL`). The AI's numbers are dropped unless its evidence quote is found word for word in the article.
- Only *verified* events with AI as the primary or a contributing cause are counted. Ranges count at the lower figure.
- Occurred and planned reductions are separate. Events are dated by effective or announcement date, never by discovery date.
- Edits never overwrite history: every change stores the previous version with a reason. Feed changes send an event back to review.
- Repeat imports (feed, ABS, articles) update in place; they never duplicate.
- No AI or external calls happen when someone views a page.

## Running schedule

WP-Cron checks hourly and runs at the configured times (default 06:00, 12:00, 18:00 Brisbane). WP-Cron only fires on site traffic, so for exact timing add a server cron:

```
*/15 * * * * curl -s https://chrisgribble.com/wp-cron.php?doing_wp_cron >/dev/null
```

## Releasing an update

1. Bump `Version:` and `AIWW_VERSION` in `plugin/ai-workwatch/ai-workwatch.php`.
2. Commit and push to `main`.
3. The Action sees the new version, creates release `vX.Y.Z` and attaches the ZIP. WordPress shows the update within 6 hours (or click "Check again" on Dashboard → Updates).

See [docs/FEED-FORMAT.md](docs/FEED-FORMAT.md) for the JSON feed format.
