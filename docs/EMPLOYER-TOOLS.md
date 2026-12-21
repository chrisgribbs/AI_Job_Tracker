# Employer tools (WorkWatch Pro preview)

The **For employers** section of the tracker (`/ai-jobs-tracker/employers/`) is a workforce planning tool built on the tracker's open data. It is branded separately (Settings → Employer tools → Product name, default *WorkWatch Pro*) and does not change the research tracker, its method, its pre-registration or its open data.

## What it does

| Part | What the employer gets |
|---|---|
| **Quick role check** | Up to five job titles at a time. Each is matched to an ANZSCO v1.3 unit group and shown with its JSA automation and augmentation exposure in plain English, a planning pattern (Redesign, Augment or Human-centred), rate of skill change, entry-level share of job ads, change in online job ads (once IVI history is loaded), what it may mean for hiring, training and job design, and the research that covers that kind of work. |
| **Whole-workforce analysis** | Paste or upload a CSV of roles (role, headcount, team, optional ANZSCO code). Headcount-weighted exposure, the split by pattern with a sensitivity range, roles to redesign first, the junior pipeline, training priorities, roles where national hiring has cooled, the most resilient roles, a table by team and by role, unmatched roles, the research that covers the workforce, role-by-role detail, CSV download and a print or save-as-PDF layout. |

## Method

- **Matching.** `plugin/ai-workwatch/data/role-titles.json` maps about 1,000 common Australian job titles to ANZSCO unit groups. It was drafted with AI assistance from the ANZSCO descriptions. A title is matched exactly, then after removing seniority and contract words, then by the longest known title inside it, then by shared words. One-word and word-only matches are marked "possible, please check". A four-digit ANZSCO code always overrides the match.
- **Exposure.** JSA Generative AI Capacity Study scores, unchanged (`data/occupations.json`). Bands follow JSA: 0.7 and above high, 0.5 to 0.7 medium, 0.25 to 0.5 low, below 0.25 very low.
- **Patterns.** Our planning aid, not a JSA category: Redesign when automation exposure is 0.5 or more; Augment when automation is lower but augmentation is 0.5 or more; Human-centred when both are below 0.5. The workforce report shows the Redesign share at cut-offs of 0.45 and 0.55 as a range.
- **Flags.** "Fast skill change" and "entry-heavy" are the top quarter of occupations in the JSA data (rate of skill change 5.0 or more; 32% or more of job ads entry level). The junior pipeline flag needs both entry-heavy and automation exposure of 0.5 or more.
- **Research.** `plugin/ai-workwatch/data/role-evidence.json` holds 20 studies: randomised trials, administrative-data studies and official reports, each labelled peer-reviewed, working paper or report, with its design, finding, limits and the ANZSCO code prefixes it covers (or `*` for economy-wide). No news articles, vendor claims or opinion surveys. Each summary was checked against the source page on 21 December 2026.
- **No predictions.** Nothing says a job will be lost. Exposure is described as what the technology could do; job ads as demand across the whole economy.
- **No AI at run time.** All figures are computed in PHP from the data above.

## Workplace law

The tools are general planning information, not legal or employment advice, and include no Fair Work or IR templates. Every role card, the workforce report and the method panel say that any change to roles, duties, hours or headcount is subject to the Fair Work Act 2009, modern awards and enterprise agreements, including consultation about major workplace change, and to WHS law, and that employers should get their own Fair Work advice.

## Privacy

Only the role, headcount, team and code columns are read; every other column (names, emails, salaries) is dropped and listed as ignored. The list is analysed in the same request and is not saved, logged or sent anywhere. A per-visitor daily limit stores only a salted hash of the IP address for one day.

## Access and pricing

Everything is free while Settings → Employer tools → Workforce analysis access is *Free for everyone (preview)*.

- *Members with an active plan* gates the workforce analysis only (the quick check stays free). Access needs the WordPress user meta `aiww_employer_until` (YYYY-MM-DD) to be today or later. Set it with `AIWW_Employer::grant( $user_id, '2027-12-31' )` from a payment webhook or by hand; `AIWW_Employer::revoke()` removes it. Admins always have access, and the `aiww_employer_allowed` filter can override the decision.
- *Checkout link* (for example a Stripe Payment Link) is shown to visitors without a plan.
- *Plans* are one per line, `Name | price | what is included`, and appear when *Show plans* is ticked. The defaults follow the WorkWatch Pro blueprint's indicative tiers.
- *Pilot or briefing link* adds a "Get in touch" panel.

## Against the WorkWatch Pro blueprint

| Blueprint item | Status |
|---|---|
| Free open tracker kept separate | Done: separate product band and name; tracker unchanged |
| Module 1, exposure audit from CSV with board-ready report | Done, with print or save-as-PDF and CSV; no ABS employment baseline per occupation yet, because the occupation data has none |
| IVI job-ad trends per role | Done when IVI history is loaded on the Research data tab |
| Ranges, source vintages and caveats | Done: sensitivity range, data-vintage line, caveats on every figure |
| No PII, ephemeral processing | Done (processed in the request, not stored) |
| AI disclosure | Done in the method panel |
| Module 2, scenario simulator | Not built |
| Module 3, IR, Fair Work and psychosocial pack | Out of scope by decision (21 December 2026). The tools give no legal or IR advice and no templates; every role card and workforce report says that changes to roles, duties, hours or headcount are subject to the Fair Work Act, modern awards, enterprise agreements (including consultation about major workplace change) and WHS law, and that employers need their own Fair Work advice |
| Module 4, quarterly sector briefings | Not built |
| Saved snapshots and accounts | Not built; the access gate is ready for them |
