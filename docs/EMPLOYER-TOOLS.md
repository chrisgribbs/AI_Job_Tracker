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

**AI readiness and workforce transformation (model `capacity-v2`, rubric `readiness-v2`).** Implements Chris's *AI Readiness, Systems Analysis and Workforce Transformation* addendum (21 December 2026) inside the planner, still entirely in the browser. Nine steps, each collapsible and linked from a step bar: organisation and workforce; composition and research context; systems; workforce capability; readiness diagnostic; assumptions and timing; capacity results; costs and ROI scenario; roadmap, report and export. The addendum's caveat statement sits beside the readiness diagnostic, every calculator and the report (`AIWW_Planner::caveat()`, shared with the other employer tools).

- **Capacity.** Automation and augmentation are separate. For each role: D = F × (1 + g); automation = D × a × p(a) × s; augmentation = D × u × p(u) × q ÷ (1 + q); requirement = D − automation − augmentation + N (new AI-related work); net released = D − requirement. a and u are disjoint task-time shares (a + u ≤ 100%, otherwise a validation error). q is an output-per-hour gain, converted to time saved for fixed output; quality or output gains are not turned into FTE. Missing inputs leave a role unmodelled. Shares come from the role's task inventory when it has one: each ANZSCO task is classified automation, augmentation, human-led or unknown, with time shares; unknown and untimed time is labelled. The earlier single-share model is kept as `capacity-v1` for comparison, and saved data or exports from it keep the workforce and ask for new assumptions.
- **Readiness.** 25 items in five equally weighted domains (systems, workforce capability, governance and risk, business processes, leadership and investment), each 0 to 4 or "Not known / need advice", with an evidence status (self-reported, documented, independently reviewed, observed). Unknown is missing, never zero. A domain is scored with 4 of 5 answers; the overall index needs every domain and the five critical items (S4, G2, G3, G4, G5) known. A critical item unknown or rated 1 or less marks the organisation "not implementation-ready: review required". **Readiness never multiplies capacity.** It sets gates, routes advice (IT, HR, security and privacy, operations, finance, and always Fair Work advice for staff changes), feeds the roadmap and offers a deployment-timing suggestion the user can choose to apply. The 7-item readiness range drafted earlier in PR 39 was replaced before release, because it acted as a multiplier.
- **Systems.** A catalogue by category with example product names and custom entries: product and edition, users, data held, current AI use (including unofficial), integration evidence (unknown until vendor documentation is checked or it is tested), constraint, opportunity and next action, with automatic flags. No vendor claims are made and no credentials are collected.
- **Workforce capability.** Eight capabilities rated 0 to 4 or unknown for each department (never named people), with how they were assessed and editable target levels; gaps become training priorities.
- **Timing and money.** Benefits start in a chosen year and ramp linearly to full adoption. Capacity value (net released FTE × the organisation's own fully loaded cost) is kept separate from realised benefits: allocation shares for cash savings, avoided hiring and service (together at most 100%, remainder unrealised), plus contribution margin (not gross revenue) and other evidenced benefit, against one-off implementation, training, ongoing and advice costs. Scenario ROI = net ÷ costs only when costs are above zero; payback is from cumulative net; negative results stay visible. Every amount must be entered, or ROI is unavailable.
- **Tests.** `tests/planner.php` runs every acceptance fixture in the addendum in PHP and the same in JavaScript (readiness 0, 100 and 45; unknown critical and missing items; invalid responses; overlapping shares; zero adoption; the five-FTE example 5.50 / 0.7392 / 4.9108; 25% output gain = 20% time; missing inventory; ROI 300%, −100% and unavailable).
- **Not done from the addendum:** server-side private report storage and accounts, optional separate reviewers and anonymous staff surveys, a verified vendor source registry, the validation dataset and inter-rater studies, and longitudinal follow-up with consenting organisations. The addendum's illustrative price list was not adopted; see BUSINESS-MODEL.md.

**Report.** Needs an acknowledgement first. It follows the addendum's report outline: executive summary, workforce, research context, systems, capability, readiness with critical barriers, capacity scenarios, costs and ROI, roadmap, who to involve, method and assumptions register, and limitations with the Fair Work note. It includes the summary, scenario comparison, results by role and department, the assumptions register with provenance, occupation context, method, sources and model version, the brief's limitations statement and the Fair Work note. The JSON export holds the exact inputs, model version and data vintages so a report can be reproduced.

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
