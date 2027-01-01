# AI WorkWatch Australia

WorkWatch AI tracks **documented, verified** Australian job changes that employers link to AI, next to official labour statistics and the published research, and tests whether AI is changing Australian work. The public site runs as a lightweight WordPress plugin.

> Dr Chris Gribble directs this research: setting the questions, scope, standards and guardrails, bringing the HR expertise, judging AI's suggestions on their merit, and deciding what is adopted. AI helps speed up the work: Claude (by Anthropic) wrote the code, drafted most of the original hypotheses, the method, test plan and literature review, and wrote most of the site's text. A person checks every counted event, and every statistic is computed in code from official data. Details: [METHODOLOGY.md](docs/METHODOLOGY.md) section 0.

Method: [docs/METHODOLOGY.md](docs/METHODOLOGY.md) · Coding rules: [docs/CODEBOOK.md](docs/CODEBOOK.md) · Literature review: [docs/LITERATURE-REVIEW.md](docs/LITERATURE-REVIEW.md)

No Laravel, no separate server. Everything runs inside WordPress:

| Part | How it works |
|---|---|
| **Claude data feed** | Claude curates `data/*.json` in this repo. The plugin pulls them on schedule or on demand (WorkWatch → Data sources → Sync). |
| **Review queue** | Every new or changed event lands as *pending*. Only events you approve appear publicly or count. |
| **Counter** | Documented AI-attributed job cuts (employer's own attribution only) already made and announced, side by side, month by month over the last year, with this month, last month, this year and all time, and each naming the events it is made of. Announced cuts are followed up after six months. Also jobs created. All calculated in SQL. Shown beside ABS employment and retrenchment figures, with a daily snapshot history. |
| **Strength of the AI link** | Rounds of cuts that raise AI are graded as stated by the employer, reported, possible or disputed, with a check for warning signs of AI washing. Shown side by side at the top of the counter and never added together. From `data/signals.json`. |
| **Research panel** | "What the research says": curated studies with method and limits, from `data/research.json`. |
| **Quality checks** | Blind second coding, Krippendorff's alpha, AI-draft accuracy, and planned cuts due for follow-up (WorkWatch → Quality checks). |
| **ABS statistics** | Pulls series you choose from the ABS Data API (no key). Dataflow search is built in. |
| **Research plan and trends** | Pre-registered hypotheses and forecast questions from `data/hypotheses.json`, shown on the Research page. Upload historical occupation data as CSV (Data sources tab) and WorkWatch AI identifies trends in code: each occupation against its own 2014–2019 path, the exposure gradient with a 95% interval, and exposure quintiles. |
| **Multi-model comparison** | Puts the same hypotheses, forecast questions and data to DeepSeek, Claude, ChatGPT, Qwen and Mistral through OpenRouter (AI engine tab, or monthly). Each model's expected verdicts, 80% ranges, trend descriptions and review of the method and outcomes are published as model judgements, separate from the statistics, with the spread between models, and scored in code when results arrive. `/wp-json/aiww/v1/model-panel` publishes every run. |
| **AI engine (optional)** | "Sign in with OpenRouter" (OAuth PKCE, no key to paste). Discovers articles via RSS/GDELT, keyword-filters, de-duplicates, and asks a cheap model for a structured extraction that goes to the review queue. Hard daily and monthly budgets. |
| **Updates** | Bump the version and push to `main`; the GitHub Action publishes release `vX.Y.Z` with `ai-workwatch.zip`. The plugin turns on WordPress auto-updates for itself (Settings → Auto-update plugin), so new releases install on their own. |
| **Open data** | `/wp-json/aiww/v1/events` serves every verified event as JSON, and as CSV with `?format=csv`, under CC BY 4.0 ([data/LICENSE.md](data/LICENSE.md)). Cite with [CITATION.cff](CITATION.cff). |
| **Fixed-in-advance analysis** | `analysis/gradient.py` is the exposure-gradient difference-in-differences (Model 1, H1 to H6, with secondary checks H2b and S1) with a wild cluster bootstrap and a simulated power check; `analysis/hypotheses.py` runs them; `analysis/robustness.py` adds the exposure-band and parallel-trends sensitivity checks from the literature review (PREREGISTRATION.md section 12); [docs/PREREGISTRATION.md](docs/PREREGISTRATION.md) is the test plan, fixed in a public commit (c6655ca, 20 December 2026) before the tests were run. Tests: `python3 -I analysis/test_gradient.py`. `analysis/h8.py` is the secondary test H8, fixed on 21 December 2026 before it was run (PREREGISTRATION.md section 14): does the exposure gap widen as frontier AI capability grows? Capability is METR's task time horizon, recomputed from METR's raw runs by `analysis/capability.py`, with the Epoch Capabilities Index as a check; tests: `python3 -I analysis/test_h8.py`. `analysis/displaced.py` compares redundancies by occupation, and what follows them, with AI exposure (secondary tests R1 to R3, fixed on 2 January 2027 before they were run, PREREGISTRATION.md section 18); tests: `python3 -I analysis/displaced.py selftest`. A hindsight back-test since ChatGPT's release on 30 November 2022 (replay, placebo dates and shuffled exposure) is in `analysis/backtest.py` and [docs/BACKTEST.md](docs/BACKTEST.md). |
| **Employer tools (WorkWatch Pro preview)** | The *For employers* section: a free quick check of up to five job titles, and a quick workforce analysis from a pasted or uploaded role list, each matched to an ANZSCO occupation and read against JSA exposure, job-ad trends and rigorous research, with plain-English implications, CSV and print-to-PDF; and a detailed workplace planner and AI readiness assessment (automation and augmentation scenarios, a 25-item readiness diagnostic with critical gates, systems and capability review, ROI scenario, roadmap and downloadable report). Nothing entered is stored on the server. An optional AI cross-check adds commentary written by Claude, checked by ChatGPT and Gemini and finalised by Claude, with code checking every number after each pass, shown live step by step (one free run per signed-up person, US$5 a day cap). Free now, with an access switch and plan tiers ready for paid plans. See [docs/EMPLOYER-TOOLS.md](docs/EMPLOYER-TOOLS.md). |
| **Health check** | `/wp-json/aiww/v1/status` shows plugin version, last feed sync, errors and event counts. No secrets. `/wp-json/aiww/v1/counter-history` returns every daily counter snapshot. |

## Install

1. Download `ai-workwatch.zip` from the latest [release](../../releases).
2. WordPress → Plugins → Add New → Upload Plugin.
3. Settings → General → Timezone: **Brisbane**.
4. WorkWatch → Data sources → **Sync feed now**.
5. The plugin creates the `/ai-jobs-tracker/` page for you the first time you open the admin after installing or updating, with `[ai_workwatch_app]` on it and a full-width template if your theme has one. It never makes a second copy; if the page goes missing, use **WorkWatch › Shortcodes › Create or repair pages**. It gives the tracker its own look and navigation inside the site, with a section for each part at a clean URL such as `/ai-jobs-tracker/events/`. Use a full-width page template if your theme has one.

## Shortcodes

| Shortcode | Shows |
|---|---|
| `[ai_workwatch_app theme="dark" full="1" home=""]` | The tracker as its own section: a skip-to-content link, top bar with breadcrumb and data status, section navigation led by the research itself (Research, Hypotheses and Methodology, always visible, also on phones), then the data and guides (Overview, Explorer, Events, New jobs, Occupations, Statistics, Briefings, Careers; under a More button on phones and tablets), WorkWatch Pro for employers reached from its own button in the masthead and kept visibly separate (its own colour, tool menu and breadcrumb), a footer index of every page, light and dark modes, and a Help guide (top bar, or press ?) with a glossary, common questions and "How to read this page" tips on every section. `theme` sets the default mode (readers can switch), `full="0"` keeps it inside the content width, `home` changes the "back to site" link. The page holding it is found when saved; the theme's site header and page title are hidden there because the tracker has its own top bar (with a link back to the main site) and masthead. The Overview opens with the 5 occupations most and least exposed to AI automation (JSA scores, with each one's change in online job ads since Nov 2022) and two trend charts, job ads and employment for the most against the least exposed fifth of occupations, indexed to 2022, before the documented-cuts counter. The Explorer section ranks documented cuts by industry, employer and occupation, most to least, with search and drill-down to each event and source, and ranks occupations by official AI exposure once that data is imported. |
| `[ai_workwatch_dashboard]` | Everything on one page |
| `[ai_workwatch_careers]` | Evidence-based guidance for worried workers, school students and uni or TAFE students, with free official tools (`?aiww_for=worker`, `school` or `tertiary` opens a tab). From `data/guidance.json`. |
| `[ai_workwatch_new_jobs]` | What jobs AI is creating: jobs created that employers link to AI (counted like cuts), job-ad signals, kinds of new roles and verified hiring announcements. From `data/creation.json` and the events table. |
| `[ai_workwatch_counter]` | Documented AI-attributed job cuts, with official figures for scale |
| `[ai_workwatch_research limit="20" type=""]` | What the research says |
| `[ai_workwatch_model_panel]` | What AI models predict: each model's answers, the statistical baseline and the spread, labelled as model judgements |
| `[ai_workwatch_events limit="10" category="" scope="QLD"]` | Latest verified events |
| `[ai_workwatch_occupations]` | Searchable occupation and AI exposure table |
| `[ai_workwatch_briefing count="1"]` | Latest daily briefing |
| `[ai_workwatch_stats label="…"]` | Chart of one ABS series |
| `[ai_workwatch_methodology open="1"]` | Methodology, quality and limitations (ABS Data Quality Framework), with live reliability figures |

## Data rules the code enforces

- Unknown job numbers stay unknown (`NULL`). The AI's numbers are dropped unless its evidence quote is found word for word in the article.
- Only *verified* events where the **employer itself** links the cuts to AI, as the primary or a contributing cause, are counted. Links made only by journalists are shown separately. Ranges count at the lower figure.
- The AI's numbers are also dropped if they do not appear in its evidence quote, and its employer attribution is dropped unless the employer's words are found in the article.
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
3. The Action sees the new version, creates release `vX.Y.Z` and attaches the ZIP. WordPress shows the update within about an hour (or click "Check again" on Dashboard → Updates).

See [docs/FEED-FORMAT.md](docs/FEED-FORMAT.md) for the JSON feed format.

## Credits

Icons: [Phosphor Icons](https://phosphoricons.com) (MIT licence, `plugin/ai-workwatch/assets/LICENSE-phosphor.txt`), bundled as inline SVG.
