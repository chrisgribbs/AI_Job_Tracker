# Employer tools (WorkWatch Pro preview)

The **For employers** section of the tracker (`/ai-jobs-tracker/employers/`) is a workforce planning tool built on the tracker's open data. It is branded separately (Settings → Employer tools → Product name, default *WorkWatch Pro*) and does not change the research tracker, its method, its pre-registration or its open data.

## What it does

| Part | What the employer gets |
|---|---|
| **Quick role check** | Up to five job titles at a time. Each is matched to an ANZSCO v1.3 unit group and shown with its JSA automation and augmentation exposure in plain English, a planning pattern (Redesign, Augment or Human-centred), rate of skill change, entry-level share of job ads, change in online job ads (once IVI history is loaded), what it may mean for hiring, training and job design, and the research that covers that kind of work. |
| **Whole-workforce analysis** | Paste or upload a CSV of roles (role, headcount, team, optional ANZSCO code). Headcount-weighted exposure, the split by pattern with a sensitivity range, roles to redesign first, the junior pipeline, training priorities, roles where national hiring has cooled, the most resilient roles, a table by team and by role, unmatched roles, the research that covers the workforce, role-by-role detail, CSV download and a print or save-as-PDF layout. A link hands the roles to the planner. |
| **Workforce planner** | An in-browser scenario tool built to the Workforce Planner Implementation Brief. Build the workforce (roles, departments, FTE, optional headcount and cost; CSV import with suggested occupations to confirm; a fictional sample), review composition and coverage, set assumptions for the organisation, a department or a single role, see capacity with and without AI by role and department, compare example scenarios, and create a printable report or export JSON and CSV. Roles can be built from JSA's official ANZSCO tasks (custom roles). |

## Method

- **Matching.** `plugin/ai-workwatch/data/role-titles.json` maps about 1,000 common Australian job titles to ANZSCO unit groups. It was drafted with AI assistance from the ANZSCO descriptions. A title is matched exactly, then after removing seniority and contract words, then by the longest known title inside it, then by shared words. One-word and word-only matches are marked "possible, please check". A four-digit ANZSCO code always overrides the match.
- **Exposure.** JSA Generative AI Capacity Study scores, unchanged (`data/occupations.json`). Bands follow JSA: 0.7 and above high, 0.5 to 0.7 medium, 0.25 to 0.5 low, below 0.25 very low.
- **Patterns.** Our planning aid, not a JSA category: Redesign when automation exposure is 0.5 or more; Augment when automation is lower but augmentation is 0.5 or more; Human-centred when both are below 0.5. The workforce report shows the Redesign share at cut-offs of 0.45 and 0.55 as a range.
- **Flags.** "Fast skill change" and "entry-heavy" are the top quarter of occupations in the JSA data (rate of skill change 5.0 or more; 32% or more of job ads entry level). The junior pipeline flag needs both entry-heavy and automation exposure of 0.5 or more.
- **Research.** `plugin/ai-workwatch/data/role-evidence.json` holds 20 studies: randomised trials, administrative-data studies and official reports, each labelled peer-reviewed, working paper or report, with its design, finding, limits and the ANZSCO code prefixes it covers (or `*` for economy-wide). No news articles, vendor claims or opinion surveys. Each summary was checked against the source page on 21 December 2026.
- **No predictions.** Nothing says a job will be lost. Exposure is described as what the technology could do; job ads as demand across the whole economy.
- **No AI at run time.** All figures are computed in PHP from the data above.

## Workforce planner

**Model (version `capacity-v1`).** For each row: demand without AI D = FTE × (1 + g); share released r = e × a × s; capacity released C = D × r; capacity needed with AI P = D − C; change = P − FTE. g is workload growth over the horizon (or per year, compounded as (1 + g)^years − 1), e the share of work time eligible for AI assistance, a adoption across that eligible work, s net time saving after checking and rework. Totals are sums of rows, never an averaged rate. A row with any input missing is unmodelled and reported, not counted as zero; invalid inputs (negative FTE, growth below −100%, percentages outside 0 to 100, non-numbers) are rejected. A row releasing 90% or more is flagged as an extreme hypothetical. `AIWW_Planner::capacity()` (PHP) is the reference; `assets/aiww-planner.js` must give the same results, and `tests/planner.php` checks both against the brief's fixtures.

**Assumptions.** Nothing is pre-filled: every value is "not set" until the user chooses it. A role's own value wins over its department's, which wins over the organisation default. Conservative (25% adoption, 40% saving), Moderate (50/60) and Accelerated (80/70) are labelled uncalibrated examples for sensitivity testing. **Exposure scores never fill in e, a or s.**

**Custom roles from tasks.** `data/role-tasks.json` holds JSA's task-level automation and augmentation scores and JSA's (GPT-4 generated) reasons for all 357 occupations, 3,036 ANZSCO v1.3 tasks, from the Generative AI Capacity Study bespoke tables. The averages reproduce every JSA occupation score. For a role, the user ticks the tasks it does, enters time shares, marks the AI-eligible ones and can add tasks from up to three other occupations; the eligible share is then the time share of eligible tasks, with unclassified time treated as not eligible and shown. The ticked tasks' mean exposure is shown as context only. Tasks are served from the public REST route `GET /wp-json/aiww/v1/tasks/{code}`. Free-form worker attributes are not scored, because there is no evidence base to score them.

**Organisational AI readiness.** Seven items, each scored 0 to 4 with a description for every level: AI policy and accountability, how AI is used now (individual unsanctioned use scores low, because it is not organisational adoption), staff AI literacy, leadership commitment and willingness to invest, data and systems, risk, testing and human oversight, and staff engagement and change capacity. They draw on the Australian Government's Guidance for AI Adoption (AI6), ABS business AI use for 2024–25, and evidence that training and employer support drive worker AI use (Humlum and Vestergaard) and that gains follow complementary investment, often after a dip (McElheran, Yang, Kroff and Brynjolfsson 2025, a Census working paper). The readiness index is the mean score as a percentage, and a level is set only when all seven are answered: Early below 25, Developing 25 to 49, Established 50 to 74, Advanced 75 and above. Each level has a default range for the share of modelled released capacity likely to be realised within the horizon: Early 20–45%, Developing 35–65%, Established 55–85%, Advanced 75–100%. These are labelled planning judgements, not measured values, and the user can change them. Readiness never changes the assumptions. Results show the readiness-adjusted range of FTE and cost beside the modelled figure. Because released capacity is proportional to adoption, the range is the same as scaling adoption, and the page says so. Items at 2 or below are listed as priorities, with a next step for each. `AIWW_Planner::readiness()` and `adjust()` are the PHP reference implementation.

Released capacity is also shown in hours a week (1 FTE = 38 hours, the National Employment Standards full-time week), which reads better for small teams. Four fictional samples can be loaded: a small community NGO of 7 staff, a mower sales and service business, a clothing shop and a 90-FTE community services organisation, each with illustrative costs and readiness answers.

**Report.** Needs an acknowledgement first. It includes the readiness-adjusted range and the readiness table with priorities. It includes the summary, scenario comparison, results by role and department, the assumptions register with provenance, occupation context, method, sources and model version, the brief's limitations statement and the Fair Work note. The JSON export holds the exact inputs, model version and data vintages so a report can be reproduced.

**Not done from the brief:** a gold-standard evaluation of title-to-occupation mapping, user pilots, accounts and saved scenarios on the server, and payments.

## Workplace law

The tools are general planning information, not legal or employment advice, and include no Fair Work or IR templates. Every role card, the workforce report and the method panel say that any change to roles, duties, hours or headcount is subject to the Fair Work Act 2009, modern awards and enterprise agreements, including consultation about major workplace change, and to WHS law, and that employers should get their own Fair Work advice.

## Privacy

The workforce planner runs entirely in the browser. Its workforce, assumptions and task breakdowns are kept in that browser's local storage and are never sent to the site; only the public task lists are fetched. Clear removes them. It asks for roles and FTE, never names or details of individual staff, and nothing ranks or targets individual employees.

Only the role, headcount, team and code columns are read; every other column (names, emails, salaries) is dropped and listed as ignored. The list is analysed in the same request and is not saved, logged or sent anywhere. A per-visitor daily limit stores only a salted hash of the IP address for one day.

## Access and pricing

Everything is free while Settings → Employer tools → Workforce analysis access is *Free for everyone (preview)*.

- *Members with an active plan* gates the workforce analysis only (the quick check stays free). Access needs the WordPress user meta `aiww_employer_until` (YYYY-MM-DD) to be today or later. Set it with `AIWW_Employer::grant( $user_id, '2027-12-31' )` from a payment webhook or by hand; `AIWW_Employer::revoke()` removes it. Admins always have access, and the `aiww_employer_allowed` filter can override the decision.
- *Checkout link* (for example a Stripe Payment Link) is shown to visitors without a plan.
- *Plans* are one per line, `Name | price | what is included`, and appear when *Show plans* is ticked. The defaults follow [BUSINESS-MODEL.md](BUSINESS-MODEL.md): free tools, a A$750 one-off Workforce Diagnostic with 12 months of free re-runs, and a refresh edition.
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
| Module 2, scenario simulator | Done as the workforce planner (brief's capacity model, browser-only, report and exports) |
| Module 3, IR, Fair Work and psychosocial pack | Out of scope by decision (21 December 2026). The tools give no legal or IR advice and no templates; every role card and workforce report says that changes to roles, duties, hours or headcount are subject to the Fair Work Act, modern awards, enterprise agreements (including consultation about major workplace change) and WHS law, and that employers need their own Fair Work advice |
| Module 4, quarterly sector briefings | Not built |
| Saved snapshots and accounts | Not built; the access gate is ready for them |
