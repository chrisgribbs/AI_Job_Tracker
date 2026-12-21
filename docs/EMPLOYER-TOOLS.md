# Employer tools (WorkWatch Pro preview)

The **For employers** section of the tracker (`/ai-jobs-tracker/employers/`) is a workforce planning tool built on the tracker's open data. It is branded separately (Settings → Employer tools → Product name, default *WorkWatch Pro*) and does not change the research tracker, its method, its pre-registration or its open data.

## Finding the tools

WorkWatch Pro is kept visibly apart from the research tracker. It is reached from its own button in the masthead (and the WorkWatch Pro group in the phone Menu, the footer and the Help guide), not from the tracker's section bar, and it has its own look: steel blue rather than the tracker's teal, a plain background with no grid or glow, sentence-case sans-serif type, solid buttons and its own set of plain line icons (`AIWW_Icons::line()`). On every employer page:

- the **section bar** lists the three tools with the open one marked; on narrow screens, where that bar folds into Menu, a compact switcher above the tool does the same job. The tools are listed once, not repeated as cards;
- the **tool comes first**: a heading, one line and the form. What Pro is, the data vintages and the method sit in one folded panel below (`#aiww-emp-method`), which opens for printing;
- the **breadcrumb** reads site / tracker / WorkWatch Pro / tool;
- links lead back to the research tracker and to how the tools work.

## What it does

| Part | What the employer gets |
|---|---|
| **Quick role check** | Up to five job titles at a time. Each is matched to an ANZSCO v1.3 unit group and shown with its JSA automation and augmentation exposure in plain English, a planning pattern (Redesign, Augment or Human-centred), rate of skill change, entry-level share of job ads, change in online job ads (once IVI history is loaded), what it may mean for hiring, training and job design, and the research that covers that kind of work. |
| **Whole-workforce analysis** | Paste or upload a CSV of roles (role, headcount, team, optional ANZSCO code). Headcount-weighted exposure, the split by pattern with a sensitivity range, roles to redesign first, the junior pipeline, training priorities, roles where national hiring has cooled, the most resilient roles, a table by team and by role, unmatched roles, the research that covers the workforce, role-by-role detail, CSV download and a print or save-as-PDF layout. A link hands the roles to the planner. |
| **Workforce planner** | An in-browser scenario tool built to the Workforce Planner Implementation Brief. Build the workforce (roles, departments, FTE, optional headcount and cost; CSV import with suggested occupations to confirm; a fictional sample), review composition and coverage, set assumptions for the organisation, a department or a single role, see capacity with and without AI by role and department, compare example scenarios, and create a printable report or export JSON and CSV. Roles can be built from JSA's official ANZSCO tasks (custom roles). |
| **AI cross-check** | Under the quick role check results and under the workforce report, optional plain-English commentary written by Claude, checked by ChatGPT, checked again by Gemini and finalised by Claude, with a code check of every number after each pass. The reader watches it happen: which model is working, what it checks, what it found and changed, and which claims the code blocked. Needs a short sign-up; one run per person. |

## Method

- **Matching.** `plugin/ai-workwatch/data/role-titles.json` maps about 1,000 common Australian job titles to ANZSCO unit groups. It was drafted with AI assistance from the ANZSCO descriptions. A title is matched exactly, then after removing seniority and contract words, then by the longest known title inside it, then by shared words. One-word and word-only matches are marked "possible, please check". A four-digit ANZSCO code always overrides the match.
- **Exposure.** JSA Generative AI Capacity Study scores, unchanged (`data/occupations.json`). Bands follow JSA: 0.7 and above high, 0.5 to 0.7 medium, 0.25 to 0.5 low, below 0.25 very low.
- **Patterns.** Our planning aid, not a JSA category: Redesign when automation exposure is 0.5 or more; Augment when automation is lower but augmentation is 0.5 or more; Human-centred when both are below 0.5. The workforce report shows the Redesign share at cut-offs of 0.45 and 0.55 as a range.
- **Flags.** "Fast skill change" and "entry-heavy" are the top quarter of occupations in the JSA data (rate of skill change 5.0 or more; 32% or more of job ads entry level). The junior pipeline flag needs both entry-heavy and automation exposure of 0.5 or more.
- **Research.** `plugin/ai-workwatch/data/role-evidence.json` holds 20 studies: randomised trials, administrative-data studies and official reports, each labelled peer-reviewed, working paper or report, with its design, finding, limits and the ANZSCO code prefixes it covers (or `*` for economy-wide). No news articles, vendor claims or opinion surveys. Each summary was checked against the source page on 21 December 2026.
- **No predictions.** Nothing says a job will be lost. Exposure is described as what the technology could do; job ads as demand across the whole economy.
- **No AI in the figures.** All figures are computed in PHP from the data above. The optional AI cross-check (below) only writes and checks commentary, and code checks every number it writes.

## Workforce planner

**Model (version `capacity-v1`).** For each row: demand without AI D = FTE × (1 + g); share released r = e × a × s; capacity released C = D × r; capacity needed with AI P = D − C; change = P − FTE. g is workload growth over the horizon (or per year, compounded as (1 + g)^years − 1), e the share of work time eligible for AI assistance, a adoption across that eligible work, s net time saving after checking and rework. Totals are sums of rows, never an averaged rate. A row with any input missing is unmodelled and reported, not counted as zero; invalid inputs (negative FTE, growth below −100%, percentages outside 0 to 100, non-numbers) are rejected. A row releasing 90% or more is flagged as an extreme hypothetical. `AIWW_Planner::capacity()` (PHP) is the reference; `assets/aiww-planner.js` must give the same results, and `tests/planner.php` checks both against the brief's fixtures.

**Assumptions.** Nothing is pre-filled: every value is "not set" until the user chooses it. A role's own value wins over its department's, which wins over the organisation default. Conservative (25% adoption, 40% saving), Moderate (50/60) and Accelerated (80/70) are labelled uncalibrated examples for sensitivity testing. **Exposure scores never fill in e, a or s.**

**Custom roles from tasks.** `data/role-tasks.json` holds JSA's task-level automation and augmentation scores and JSA's (GPT-4 generated) reasons for all 357 occupations, 3,036 ANZSCO v1.3 tasks, from the Generative AI Capacity Study bespoke tables. The averages reproduce every JSA occupation score. For a role, the user ticks the tasks it does, enters time shares, marks the AI-eligible ones and can add tasks from up to three other occupations; the eligible share is then the time share of eligible tasks, with unclassified time treated as not eligible and shown. The ticked tasks' mean exposure is shown as context only. Tasks are served from the public REST route `GET /wp-json/aiww/v1/tasks/{code}`. Free-form worker attributes are not scored, because there is no evidence base to score them.

**AI readiness and workforce transformation (model `capacity-v2`, rubric `readiness-v2`).** Implements Chris's *AI Readiness, Systems Analysis and Workforce Transformation* addendum (21 December 2026) inside the planner, still entirely in the browser. Nine steps, only the first open at the start, each opened from a step bar or the Next button (tables wrap, or stack as cards in narrow panels, so nothing scrolls sideways): organisation and workforce; composition and research context; systems; workforce capability; readiness diagnostic; assumptions and timing; capacity results; costs and ROI scenario; roadmap, report and export. The addendum's caveat statement sits beside the readiness diagnostic, every calculator and the report (`AIWW_Planner::caveat()`, shared with the other employer tools).

- **Capacity.** Automation and augmentation are separate. For each role: D = F × (1 + g); automation = D × a × p(a) × s; augmentation = D × u × p(u) × q ÷ (1 + q); requirement = D − automation − augmentation + N (new AI-related work); net released = D − requirement. a and u are disjoint task-time shares (a + u ≤ 100%, otherwise a validation error). q is an output-per-hour gain, converted to time saved for fixed output; quality or output gains are not turned into FTE. Missing inputs leave a role unmodelled. Shares come from the role's task inventory when it has one: each ANZSCO task is classified automation, augmentation, human-led or unknown, with time shares; unknown and untimed time is labelled. The earlier single-share model is kept as `capacity-v1` for comparison, and saved data or exports from it keep the workforce and ask for new assumptions.
- **Readiness.** 25 items in five equally weighted domains (systems, workforce capability, governance and risk, business processes, leadership and investment), each 0 to 4 or "Not known / need advice", with an evidence status (self-reported, documented, independently reviewed, observed). Unknown is missing, never zero. A domain is scored with 4 of 5 answers; the overall index needs every domain and the five critical items (S4, G2, G3, G4, G5) known. A critical item unknown or rated 1 or less marks the organisation "not implementation-ready: review required". **Readiness never multiplies capacity.** It sets gates, routes advice (IT, HR, security and privacy, operations, finance, and always Fair Work advice for staff changes), feeds the roadmap and offers a deployment-timing suggestion the user can choose to apply. The 7-item readiness range drafted earlier in PR 39 was replaced before release, because it acted as a multiplier.
- **Systems.** A catalogue by category with example product names and custom entries: product and edition, users, data held, current AI use (including unofficial), integration evidence (unknown until vendor documentation is checked or it is tested), constraint, opportunity and next action, with automatic flags. No vendor claims are made and no credentials are collected.
- **Workforce capability.** Eight capabilities rated 0 to 4 or unknown for each department (never named people), with how they were assessed and editable target levels; gaps become training priorities.
- **Timing and money.** Benefits start in a chosen year and ramp linearly to full adoption. Capacity value (net released FTE × the organisation's own fully loaded cost) is kept separate from realised benefits: allocation shares for cash savings, avoided hiring and service (together at most 100%, remainder unrealised), plus contribution margin (not gross revenue) and other evidenced benefit, against one-off implementation, training, ongoing and advice costs. Scenario ROI = net ÷ costs only when costs are above zero; payback is from cumulative net; negative results stay visible. Every amount must be entered, or ROI is unavailable.
- **Tests.** `tests/planner.php` runs every acceptance fixture in the addendum in PHP and the same in JavaScript (readiness 0, 100 and 45; unknown critical and missing items; invalid responses; overlapping shares; zero adoption; the five-FTE example 5.50 / 0.7392 / 4.9108; 25% output gain = 20% time; missing inventory; ROI 300%, −100% and unavailable).
- **Not done from the addendum:** server-side private report storage and accounts, optional separate reviewers and anonymous staff surveys, a verified vendor source registry, the validation dataset and inter-rater studies, and longitudinal follow-up with consenting organisations. The addendum's illustrative price list was not adopted; see BUSINESS-MODEL.md.

**Report.** Needs an acknowledgement first. It follows the addendum's report outline: executive summary, workforce, research context, systems, capability, readiness with critical barriers, capacity scenarios, costs and ROI, roadmap, who to involve, method and assumptions register, and limitations with the Fair Work note. It includes the summary, scenario comparison, results by role and department, the assumptions register with provenance, occupation context, method, sources and model version, the brief's limitations statement and the Fair Work note. The JSON export holds the exact inputs, model version and data vintages so a report can be reproduced.

**Not done from the brief:** a gold-standard evaluation of title-to-occupation mapping, user pilots, accounts and saved scenarios on the server, and payments.

## AI cross-check

Code: `includes/class-aiww-crosscheck.php`, `assets/aiww-crosscheck.js`; tests: `tests/crosscheck.php`. Admin: WorkWatch → Cross-check.

**Where it runs.** Under the quick role check (facts from `AIWW_CrossCheck::facts_from_roles()`: each matched occupation's official ANZSCO name, JSA scores, flags and job-ad change, the research covering them, and how many entered titles matched nothing; never the titles typed) and under the workforce report (below). Both share the sign-up, the one run per person and the daily cap.

**What goes in.** A facts packet built in PHP from the workforce analysis (`AIWW_CrossCheck::facts_from_workforce()`): headcount, coverage, average exposure, pattern shares and their sensitivity range, flag counts, the twelve largest occupations by official ANZSCO name with their JSA scores and job-ad change, the research library entries that cover them, definitions and data vintages. Never the employer's own role titles, team names or other entries. The packet is signed (HMAC with the site's salt), so the endpoint only sends figures this site computed.

**The four passes.** Each pass is one REST call (`aiww/v1/crosscheck/step`), so the page shows each as it runs.

| Pass | Default model | Does |
|---|---|---|
| 1. Draft | anthropic/claude-sonnet-5.5 | Writes 6 to 10 claims (finding, implication or caveat), each citing the fact ids it rests on |
| 2. Check and recommend | openai/gpt-6.2-sol | Checks every claim on six dimensions (numbers, nothing made up, overreach, underreach, assumptions, caveats), tests each assumption against the facts, lists facts left out, recommends changes and rewrites the claims |
| 3. Check again | google/gemini-4-neon | The same checks from scratch on the revised claims, and checks pass 2's recommendations, saying where it disagrees |
| 4. Final evaluation | the pass 1 model | Weighs both checkers against the facts, resolves every issue (fixed, removed, kept or added, with reasons) and writes the final claims and a two-sentence reliance note |

Models are set under WorkWatch → Cross-check; all four run through the site's OpenRouter sign-in, so no other API keys are needed.

**The code check.** After every pass, code checks each claim (`AIWW_CrossCheck::verify()`): every number must appear in a fact the claim cites (rounding to fewer decimals is allowed, changing or adding precision is not; a 0 to 1 score may be written as a percentage, 0.63 as 63%). A number that is in another report figure the claim did not cite is not a failure: code adds that figure as the claim's source and says so. A number in no figure fails. Overreach wording is not flagged when it is negated ("does not mean roles will be replaced"); every cited fact must exist; findings and implications must cite something; wording that predicts or overstates job losses fails as overreach; and the set must say that exposure is potential, not a prediction. The result goes to the next pass as a finding to fix. After pass 4, claims that fail are **blocked**: they are not part of the commentary and are shown to the reader as blocked, with the reason. This follows the brief's rule that one model agreeing with another is not validation: the facts are the reference, and code has the last word.

**What the reader sees (v0.19.2).** The cross-check sits straight after the results: under the role card for one role, after the cards with a link at the top for several, and right after "Your workforce at a glance" in the workforce report. Claude's first draft appears as soon as it is written in "The commentary, as it stands", and each later pass revises it in place, with every claim marked added, rewritten (word-level changes struck through and highlighted), removed or unchanged, and with its code-check result. Every cell of the check matrix can be hovered or tapped to show exactly what was found, on which claim (the claim as the reviewer received it and as it now reads), and what happened to it: rewritten in the same pass, sent on, fixed by a later pass, fixed by code, or blocked. Amber means found and sent on; red is used only for claims still failing at the end and blocked. The result adds a before-and-after table (first draft against final, changes marked) and "Every check made, in one list".

**Order once a run finishes (v0.19.3).** The clean final commentary moves to the top of the cross-check, with no change marks: what the figures show, what they may mean, and what to keep in mind, then the caveat, cost and audit download. Below it, under "How this commentary was checked: the full record", every update stays recorded: the four pass cards, the tracked changes of the final pass, the check matrix with its explanations, the before-and-after table, the full check list and the evidence used. In the quick role check the supporting research ("The research behind this reading", per role plus the economy-wide evidence once) now comes last, after the cross-check.

**What the reader sees.** The four passes as cards with live status, timer and cost; a progress bar; a matrix of the six checks by the four passes, each cell showing what the AI raised and what the code check found (green, amber or red); a "now working" panel naming the model and what it is checking; a timestamped activity log of every issue, tested assumption and code result; an expandable record of each pass (claim-by-claim verdicts, assumptions tested, facts left out, recommendations, resolutions, and every claim marked new, rewritten or unchanged with its code check); and the final commentary with hover-to-see figure ids, the blocked claims, the reliance note and a JSON download of the full audit trail. It prints with the report.

**Readiness addendum, section 11 and 12 controls.** Agreement between the models is not treated as evidence: every pass is told so, the page says so beside the panel and above the final commentary, and the result is labelled AI-drafted, AI-checked and not reviewed by a person. No figure is generated by a model; every figure is a fact computed in code, and code blocks any claim whose numbers are not in the figures it cites. Research facts carry their evidence-registry id (for example `[peng-2023]`), and the final result lists every cited figure with its id and computed value, so each claim can be traced in print. Unknown stays unknown: missing data is stated in the facts and the models are told not to treat it as zero, low or high. The section 12 experimental-use caveat is shown beside the cross-check and in the final result. The admin page records, by day, finished and stopped runs, claims published, claims blocked by code, issues the AI checkers raised and code failures across passes, as a running record of what the checks catch (not a measure of accuracy, which needs claims checked by a person against the sources). If a pilot or briefing link is set, the result offers "Report a problem with this commentary".

**Access and cost.** Settings (WorkWatch → Cross-check): who can run it (everyone after signing up, by default; or admins and paid members, admins only, or off), a daily spend cap across everyone (default US$5, a separate pot from the AI engine's budget, reset at 00:00 UTC, which is 10am in Brisbane), runs per person (default 1, by email address; admins unlimited) and runs per connection a day (default 3, a backstop against made-up emails). A run costs roughly US$0.10 to US$0.20 with the default models. The admin page shows today's spend against the cap, runs by day, and the sign-ups.

**Sign-up and privacy.** Before a visitor's first run: first name, last name, work email, organisation and an optional, unticked box agreeing that the contact name in Settings may contact them about WorkWatch Pro. A collection notice says what is collected, why, that it is stored on the site apart from any workforce data, never sent to the AI models, not sold or shared, and that people can ask to see, correct or delete it (with a link to the site's privacy policy if one is set). Sign-ups are kept in their own table, `wp_aiww_signups`; admins can export them as CSV and delete any of them. Only contact people who ticked the box. Runs are kept as a transient for an hour so the page can follow them, then discarded.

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

## PDF exports (v0.21.0)

Every PDF uses one corporate design: the planner report, the whole-workforce analysis and the quick role check, with the AI cross-check when it has been run. Each has a navy cover with key figures, charts beside tables that carry the same numbers, table headings that repeat across pages, and a running header and page number.

- PDFs are made by the browser's own print dialog, so nothing is sent to a server. Styles are in `assets/aiww-report.css`, loaded for print on the employer pages only.
- Colours: navy `#1f3a5f`, blue `#1f5fae`, teal `#14a898`, amber `#c2620a`. The typeface is Manrope, bundled with the plugin (SIL Open Font License, `assets/LICENSE-manrope.txt`).
- The planner report is built in `assets/aiww-planner.js` (`reportHtml`). The other covers and charts come from `print_cover()` and `print_chart()` in `includes/class-aiww-employer.php`, and the page setup from `print_head()`. The `@page cover` rule must stay after the general `@page` rule.
- Checked in Chromium. Safari and Firefox have not been checked and may leave out the running header or the edge-to-edge cover.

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
