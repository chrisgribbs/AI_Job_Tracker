# AI WorkWatch methodology

Current version: **2.11 (January 2027)**. It updates the project brief (sections 8, 9, 17, 18 and 22) to meet published research standards. Version 2.4 added the changes made after a review of 20 peer-reviewed papers ([LITERATURE-REVIEW.md](LITERATURE-REVIEW.md)); version 2.5 adds the changes made after an outside methodology review (PREREGISTRATION.md section 13). The coding rules are in [CODEBOOK.md](CODEBOOK.md).

## 0. AI assistance, and how the research is done

**This research is AI-assisted. It is not directed by AI.** The principal researcher, Dr Chris Gribble, sets the questions, the scope, the standards and the guardrails, brings the human resources expertise, and decides what is adopted. WorkWatch AI is the name for this research and the software that runs it; the research is not the output of a WordPress plugin, even though the public site runs as one.

**How the work is shared.** Dr Gribble's first brief set the main guardrails: exposure is not a chance of job loss, job ads are not job losses, unknown numbers stay unknown, and a person reviews every event. AI then helped with the original hypotheses, and from that point the work has been a collaboration in which each side has questioned and corrected the other.

**What Dr Gribble's direction changed.** The research plan and WorkWatch grew in scope and complexity through Dr Gribble's questions, decisions and corrections. Examples from the project's dated record (December 2026, Brisbane time):

| Date | What Dr Gribble did | What changed |
| --- | --- | --- |
| 20 Dec | Supplied the first brief, then chose a light WordPress plugin over the larger system it had described | The guardrails above, and a tool one researcher can maintain |
| 21 Dec | Asked how well the method would have performed in hindsight | The back-test and three new rules (section 11 of the test plan) |
| 21 Dec | Proposed testing whether effects grow as AI improves, and chose a full test where Claude had advised only a chart | H8 |
| 21 Dec | Brought outside feedback and asked for it to be evaluated critically, not just accepted | Only the points that held up were adopted |
| 22 Dec | Corrected a claim: this is not the first Australian test | The research page, this document and the literature review |
| 23 Dec | Supplied nine corrections to the employer tools | Their workforce calculations |
| 23 Dec | Required every reviewed paper to be read in full or left out | Papers replaced and several findings corrected, including one main conclusion |
| 24 Dec | Asked for weaker AI links to be shown, and challenged how Block's cuts were graded | Four grades of link, and 11 grades changed |

The human resources view also comes from Dr Gribble, including the position that staff resist technology unless its purpose is clearly defined and trust is high. That is now part of the employer readiness check.

**How AI's suggestions are treated.** They are judged on their merit. Some were adopted, some were changed and some were rejected.

**What AI did.** AI is used to speed up the work. The time saved has not been measured.

- Claude (by Anthropic) wrote the WorkWatch AI software and analysis code. It drafted this methodology, the codebook, the test plan, the literature review and most of the text on the public site, and searched for and summarised the studies in the research panel.
- Claude drafted hypotheses H1 to H7 at Dr Gribble's request. Dr Gribble reviewed them and approved the plan before the tests were run. H8 was Dr Gribble's idea; Claude designed the test.
- Dr Gribble also used ChatGPT (by OpenAI) for separate analysis outside this project, reviewed what it said and brought in only what they judged valid. The project's record does not show which items came from that work.
- WorkWatch AI uses AI models through OpenRouter to find news articles and draft event records, and the multi-model panel (section 6) publishes AI models' own judgements.

What is *not* left to AI:

| Output | Who produces it | Check |
| --- | --- | --- |
| Counted events | AI drafts; a person verifies every one against the source before it counts | Guardrails in section 3; the AI's numbers are dropped unless found word for word in the source |
| Statistics, intervals and verdicts | Code, from official ABS and JSA data, with rules fixed in advance | Unit tests with planted effects (`analysis/test_gradient.py`); code and data are public |
| Model judgements | AI models, labelled as such | Never used to compute a figure; scored in code once results arrive |
| Study summaries and the literature review | AI, accepted by the principal researcher | Each links to the page it was read from |
| Hypotheses, method and test plan | The principal researcher sets the questions and guardrails; AI drafts; the principal researcher decides what is adopted | Changes are dated in public commits and in the change log (section 9) |

AI-written text can misread a source or overstate a finding. Readers should follow the links to the original studies and data before relying on a summary. Corrections are welcome and are logged.

**Research process.** The method is improved in steps, and every step is dated and kept, so readers can see what was decided before and after each look at the data or the literature:

1. Project brief, then a methodology review against published research standards (version 2.0).
2. Counting rules, codebook and quality controls built (2.0 to 2.3).
3. Hypotheses, model and verdict rules fixed in a public commit before testing (c6655ca, 20 December 2026; [PREREGISTRATION.md](PREREGISTRATION.md)).
4. Fixed tests run and published, including inconclusive results (PREREGISTRATION.md section 10).
5. Hindsight back-test of the method, which added three rules (section 11, [BACKTEST.md](BACKTEST.md)).
6. Review of 20 peer-reviewed papers, which added exposure-band estimates and a parallel-trends sensitivity analysis, and changed how the employment result reads (section 12, [LITERATURE-REVIEW.md](LITERATURE-REVIEW.md)). Part 2 of the review, added 23 December 2026, covers 14 more papers on the employer tools, adoption timing and the use of AI in research. It changes no result. The first 20 papers were then read in full, five were replaced, and Part 1 was corrected in a dated section.
7. The review's recommendations built in on 23 December 2026 (version 2.7): two robustness checks and a test of leading indicators, fixed in public before they were run (PREREGISTRATION.md section 15), and the living-research process in section 8.

A change made after results are seen is never applied silently: it is recorded as an amendment, the fixed results stay published, and new results are shown beside them.

## 1. What the tracker measures

The tracker has two layers. They answer different questions and are never added together.

| Layer | Question | Method | Status |
|---|---|---|---|
| **Documented AI-attributed job cuts** (the counter) | Which Australian employers have said they cut or created jobs because of AI, and how many jobs did they report? | Verified event records from public sources, coded to [CODEBOOK.md](CODEBOOK.md) | Built (v0.2.0) |
| **Exposure gradient monitor** | Are occupations more exposed to AI faring worse than less exposed ones? | Step 1, trend identification on uploaded historical data, built (v0.8.0); step 2, pre-registered comparison-group design (see section 5), planned | Partly built |
| **Multi-model comparison** | What do five AI model families expect each hypothesis and forecast to show, and how well do they do? | Same prompt and data packet to each model via OpenRouter; scored in code (see section 6) | Built (v0.8.0) |

Public worry runs well ahead of measured losses. The University of Sydney's [2027 Skills Horizon](https://doi.org/10.25910/d443-2a97) found media talk of layoffs up 129% from 2021 to mid-2026 (PDF p. 53) and cites a Stanford survey in which 73% of AI experts but 23% of the public expect AI to help jobs (p. 99). The same report finds "scant evidence" of any large-scale job impact so far (p. 20). How each study in the research panel compares with the tracker's own data is in `data/research.json` (`compare`), and each study is labelled peer-reviewed, working paper or report (`evidence`). The Australian baseline is a long, steady shift that began well before AI. Borland and Coelli (2022, a conference paper) found that routine manual jobs fell by 10.9 points as a share of employment from 1986 to 2021, and routine office and sales jobs by 5.0 points since the early 2000s, with no sign that the pace of change had sped up. Some of the jobs in those groups are also rated highly exposed to AI, so a gap that widens after 2022 may partly be the old trend carrying on. That is why the tests compare each occupation with its own past.

**What is out of scope.** Stories about AI agents acting on their own raise real questions about safety. This research asks a different question: what are Australian employers doing with AI, and what is happening to jobs? A dramatic failure does not show that jobs are being lost, and a lack of job losses does not show that AI is safe. Such a story enters the event log only if a named employer changes Australian jobs because of it ([CODEBOOK.md](CODEBOOK.md) section 1).

The counter records **stated attribution, not cause**. Employers can blame AI for cuts made for other reasons ("AI washing"). The counter is a lower bound of documented cases, not an estimate of all jobs affected by AI. The public page says so wherever the numbers appear.

## 2. Counting rules (enforced in code)

An event adds to the headline only if all of these hold:

1. An editor has verified it (`review_status = verified`).
2. The employer itself links it to AI (`attribution` is `employer_stated` or `employer_mentioned`).
3. AI is the primary or a contributing cause (`ai_role`).
4. It is a reduction category, with an Australian number reported. The lower bound of a range is used.

Shown separately, never added in:

- Cuts linked to AI only by journalists, unions or analysts.
- Planned cuts. Each gets a follow-up after six months; reversed cuts drop out of the planned total.
- Jobs created.
- Work redesign and reskilling programs (`work_redesign`), such as CBA's Future Workforce program. Employers name AI here far more often than in redundancy announcements, a pattern the University of Sydney's Skills Horizon reports also describe from leader interviews.
- Events with no reported number (counted as events, not jobs).
- Ceilings ("up to 400", `number_precision = upper_bound`): listed as "up to", never counted until the outcome is known.
- Company-wide or multi-country cuts with no stated Australian share (`scope = global`): the figure stays in `global_jobs` and no Australian number can be stored.

Dates are effective dates, else announcement dates, never discovery dates. Global figures are never shared out to Australia.

### Strength of the AI link (added in 2.8)

The counter is a yes-or-no test, and on its own it hides two things: cuts where others see AI and the employer has not said so, and cuts where the employer names AI but gives little to support it. So each logged round that raises AI is also graded as stated by the employer, reported, possible or disputed, and employer-stated rounds are checked for warning signs of AI washing. The rules and the definition are in [CODEBOOK.md](CODEBOOK.md) sections 3a and 3b, and the coding is in `data/signals.json`.

- **The counting rule has not changed.** Grades are not used by the counter, the hypothesis tests or H7. The `stated` row equals the counter, and a test checks that.
- **The levels lead the counter (2.9).** Each level shows its own rounds and Australian jobs, with the reason it is included. Rounds with no Australian number still show as rounds. The levels are not added together, because they are not equally certain.
- **Both directions of error are shown (2.9).** If employers give AI too much credit (AI washing), the `stated` figure is too high; the page says how many of its jobs sit in rounds with a warning sign. If employers leave AI out (unstated AI), it is too low; the reported, possible and disputed levels are where that could show. A cut where no one mentions AI cannot be seen at all. The data show what was said, not an employer's motive or its public image, and our searches found no Australian study that measures how often either error happens.
- **Limits.** AI made the first coding from the source articles, or from the checked event record where the article was not reopened. No second person has checked it. The codes were written after most of these events had been read, so they describe this set and do not test anything. News coverage favours stories about AI, so weaker links are probably over-represented.

### Share of redundancy rounds that cite AI

A count of AI-attributed cuts says nothing on its own about how common AI is as a reason. So the tracker also logs **every reported Australian redundancy round**, whatever its cause, coded `reductions_not_ai` when no one links it to AI ([CODEBOOK.md](CODEBOOK.md) section 2a). These comparison rounds are never counted as AI cuts.

The share is: verified rounds where the employer itself links the cuts to AI (the counting rule's attribution and AI-role tests), over all verified rounds (`jobs_eliminated`, `reductions_announced`, `restructuring_mixed`, `reductions_not_ai`). It is shown with a Wilson 95% interval, and only once 20 rounds are verified. Rounds linked to AI only by journalists, unions or analysts are shown beside it. News coverage, and this tracker's own search, favour AI-linked cuts, so the share probably overstates how often AI is cited across all Australian redundancy rounds. Read it as a trend over time more than as a level.

## 3. Guardrails on the AI draft (prompt `extract-v2`)

The AI drafts events for review. It cannot publish. After every extraction, PHP checks the draft against the article. Each check can only remove or downgrade a claim:

| Check | Action if it fails |
|---|---|
| Evidence quote appears word for word in the article | All numbers removed |
| Each number appears in that quote | That number removed |
| Quote mentions Australia, a state or capital, or the ASX | Reviewer warned it may be a global figure |
| Employer attribution quote appears word for word | Attribution set to unconfirmed |
| Other reasons are given but AI is marked primary | Reviewer asked to confirm |
| Announcement date is after the article date | Date removed |

## 4. Quality and bias controls

- **Inter-coder reliability.** A random share (default 15%) of verified events, and every event of 100+ jobs, is blind second-coded by a different person. Krippendorff's alpha is reported publicly for category, attribution and number, with a bootstrap 95% interval (1,000 resamples of events, fixed seed, Hayes & Krippendorff 2007). Standard: ≥ 0.800 reliable, ≥ 0.667 tentative. **Alpha is not published until 20 events are double-coded**; until then the page says "not yet measured" and gives the count. Blind second coding needs a second person: until one is recruited, the page shows "not yet measured" rather than implying the control is running.
- **AI accuracy.** The AI draft is compared with the editor's final decision on every reviewed event. Acceptance rate (with a Wilson 95% interval) and alpha are shown on the Quality checks screen. Check them before changing a model or prompt. Agreement alone can hide mistakes when one answer is much more common, so misses and false alarms are also counted separately, with F1, for two fields: whether the employer linked the cut to AI, and whether an Australian number was reported. These are published once 20 reviewed drafts can be compared. They cover accepted events only; articles the AI never drafted are the recall audit's job.
- **Coverage bias.** News-derived event counts over-represent large and listed companies and change as sources are added (Earl et al., 2004). A **fixed source panel** (Settings) gives a separately reported figure that is comparable across periods. Change the panel rarely, and version it.
- **News attention to AI.** Many of our records come from news reports. When AI is in the headlines, reporters may be quicker to connect job cuts with it, and employers may be quicker to give it as a reason. We record who made the link and what the employer said, and we show weaker links separately. We have not yet measured how large this effect is. The sources already differ. In the feed of 24 December 2026, AI was raised other than as the employer's stated reason in 11 of the 18 rounds sourced to Information Age, a technology publication, and in 4 of the 36 sourced to ABC News. That does not show bias by either: the two cover different employers and different kinds of cuts. These are descriptive counts from a first coding that no second person has checked. Because attention could also change what employers say, the counter is not protected from it.
- **Recall audit.** Each quarter, every Australian event listed by other trackers (Changing Careers, TEKVA, AI Layoffs Tracker, DMA Academy, AI Layoffs Index, Aussie Layoffs) is checked against this tracker and marked in the tracker, left out under the codebook (with the reason), or missing. Recall, in-tracker over in-tracker plus missing, is shown on the methodology page with the list of misses (`data/recall_audit.json`). The first audit (20 December 2026) found 11 of 18, but read only part of two trackers' lists. The 21 December refresh read the full TEKVA, AI Layoffs Tracker and DMA Academy lists and found 11 of 22 (50%). The 23 December refresh added the 25 AI-linked rounds in Changing Careers' table, the 13 on Aussie Layoffs and the Australian rows of the AI Layoffs Index register, and found 28 of 41 (68%) before any additions; ten misses were then added from their own sources, making 38 of 41. The 68% is the fairer guide to what the tracker finds unaided, because events added from an audit raise recall by construction. The same refresh added 55 comparison rounds found through other trackers' lists, limited to those whose own source could be opened, so they are not a random sample of redundancy rounds. The AI drafter's acceptance rate cannot measure recall, because articles it never finds are never reviewed; this audit can.
- **Data checks in CI.** `tests/v090.php` checks every event in `data/events.json` on each release: unique key, source, evidence and date present, known codes, consistent numbers, comparison rounds without AI attribution, and an evidence quote that names AI or automation wherever the employer is said to make the link.
- **Duplicates.** Organisation names are normalised (legal suffixes removed, owner-defined aliases applied) and matched within 180 days.
- **Scale.** The counter is shown beside ABS total employment and annual retrenchments (`data/context.json`), so readers can judge size.
- **Reproducibility.** The counter is snapshotted daily with the method version, and served at `/wp-json/aiww/v1/counter-history`. Every event keeps its full revision history.
- **Open data.** Every verified event is published at `/wp-json/aiww/v1/events` (JSON) and `?format=csv`, under CC BY 4.0 ([data/LICENSE.md](../data/LICENSE.md)), with the method version and a `counted` flag on each row. `CITATION.cff` and `.zenodo.json` are ready for a versioned DOI.

## 5. Exposure gradient monitor (next phase)

This follows the Reserve Bank's published approach (RBA Insight 2026-09), then extends it. It is not the first Australian test of this kind: the Department of Employment and Workplace Relations published a similar model, on the same exposure scores and ABS survey, in July 2026. The full proposal, with the hypotheses, the data each needs and what forecasts are defensible, is in the project's forecasting method document; the hypotheses themselves are in `data/hypotheses.json`.

**Step 1: identify trends in historical data (built, `class-aiww-trends.php`).** ABS EQ08 (employment and hours by occupation unit group, ANZSCO, quarterly, February 2014 to February 2026, summed across sex and state) is committed under `data/history/` and loads with the feed; EQ08 is the last public release at unit-group level, because after the 2026 Labour Force modernisation the ABS publishes occupation by major group only. The JSA Internet Vacancy Index (online job ads by ANZSCO 4-digit occupation, monthly 3-month moving average, March 2006 to November 2026, national rows) is committed the same way and is replaced by each monthly file, which can be uploaded as the original Excel workbook. `data/history/manifest.json` lists each dataset with its source and whether more releases are expected, and WordPress admin prompts the site owner, with the source link and an upload button, when a dataset is missing or a newer release is due. Other series are uploaded as CSV (WorkWatch → Data sources → Historical occupation data), such as ABS Labour Force employment and hours by occupation from TableBuilder, plus the ABS ANZSCO-to-OSCA correspondence when codes are OSCA. In code, WorkWatch AI then:

- keeps only the same calendar month each year as the latest observation (monthly occupation data are not seasonally adjusted);
- fits a straight line through each occupation's logged values for 2014 to 2019 and measures how far the latest value sits from that line's projection, and the change since the same month of 2022 (ChatGPT was released on 30 November 2022: for job ads, whose latest month is November, the base is the month of release; for quarterly ABS data, whose latest month is February, it is February 2022, nine months before, and the page says so);
- regresses that deviation on standardised JSA automation exposure, weighted by 2021 employment (the weights of the fixed test plan), with HC1 robust standard errors and a 95% interval, and reports exposure fifths that each hold a fifth of 2021 employment. The overview lines use the same fifths (`AIWW_Trends::fifths()`), so the overview and the Research page describe the same groups of occupations;
- flags occupations with no exposure score, too little history, or a split or merged OSCA mapping.

This is descriptive, not causal, and is labelled so on the public Research page. Its results go into the model comparison packet for review.

**Step 2: the pre-registered test (planned).**


1. Map JSA automation and augmentation exposure (ANZSCO) to OSCA using the ABS correspondence. Flag split and merged occupations, and report results with and without them.
2. Group occupations into employment-weighted exposure quintiles.
3. Track employment, hours and unemployment (ABS Labour Force, Detailed: EQ08 ANZSCO unit groups from February 2014 to February 2026, the last unit-group release; OSCA major groups after that) and job ads (JSA Internet Vacancy Index), indexed to November 2022, split by age (15–24, 25–34, 35+).
4. Compare like months only, because monthly occupation data are not seasonally adjusted. Mark the 2026 Labour Force modernisation as a possible break.
5. Then estimate an event-study or difference-in-differences model with occupation and month fixed effects, a business-cycle sensitivity control, pre-trend checks and confidence intervals. Synthetic difference-in-differences is run beside it as a robustness check (PREREGISTRATION.md section 15). Fix the specification before running the test (done in commit c6655ca on 20 December 2026, an informal public date-stamp). The outcome data are public and step 1 has already described them, so the plan is not blind to the data: it freezes the model, the hypotheses and the verdict rules, and says so. The draft hypotheses H1 to H6 (employment, young workers, automation against augmentation, job ads leading, hours, and a placebo), with secondary checks H2b (entry-level share of ads) and S1 (JSA's scenario winners and losers), are in `data/hypotheses.json`, each with its test, smallest effect worth detecting and fixed verdict rules.
6. Repeat with a second exposure index and report where the two agree. Done on 23 December 2026 with Tolan et al. (2021), a peer-reviewed index that could be read in full; it replaced the planned Felten or Eloundou index. The two disagree on the sign for employment (PREREGISTRATION.md section 15.5). ILO 2025 is still planned.

**Checks added after the literature review (2.4, built).** `analysis/robustness.py` compares each employment-weighted exposure fifth with the least exposed fifth, because a single slope on a continuous score is causal only under a stronger assumption (Callaway, Goodman-Bacon and Sant'Anna 2026). It also gives each event study a parallel-trends sensitivity interval and breakdown value (Rambachan and Roth 2023), because a pass-or-fail placebo has low power (Roth 2022). Results are in PREREGISTRATION.md section 12: most of the pooled employment gap opened between 2019 and 2022, before ChatGPT's release on 30 November 2022. Synthetic difference-in-differences was added on 23 December 2026. It finds no employment gap. It does find a job-ads gap, which was already opening before that date (PREREGISTRATION.md section 15).

**Checks added after an outside methodology review (2.5, built).** `analysis/amendment3.py` re-runs H1, H4 and H5 and confirms the published results reproduce exactly; re-runs them with the break at 2023 Q1, the first quarter wholly after ChatGPT's release on 30 November 2022 (the November 2022 survey in 2022 Q4 was collected before it), which changes almost nothing; and gives every fixed test its minimum detectable effect at 80% power (about 6.5% per SD of exposure for employment, 15% for job ads, 1.7% for hours per worker). It also shows the H6 placebo could not have come out Rejected at this noise. The public findings now lead with the comparison against the year before that release, and the headline follows the formal tests rather than the descriptive intervals. Results are in PREREGISTRATION.md section 13.

The data needed is downloadable from the ABS and JSA. This can't be fetched from the build environment used so far, so it needs to run on the production server or be downloaded once by hand.

## 6. Multi-model comparison

Each pre-registered hypothesis and each forecast question in `data/hypotheses.json` is also put to five AI model families through WorkWatch AI's OpenRouter connection: DeepSeek, Claude (Anthropic), ChatGPT (OpenAI), Qwen and Mistral. Each model's answer is published under its model id. Each model also describes the trends it sees in the forecast series and the step 1 results, and reviews the method and the outcomes so far.

These are **model judgements, not statistical results**. No model output is ever used to compute a statistic, an estimate or an interval. Statistics are computed in code; the models are asked what they expect those statistics to show.

Rules (enforced in `class-aiww-panel.php`):

1. **Same input.** Every model gets the same system prompt (`panel-v3`) and the same data packet: the hypotheses, the JSA exposure summary, the latest ABS observations for each forecast series and the code-computed baseline ranges. The packet's SHA-1 fingerprint is stored with each run and published.
2. **Same settings.** Temperature 0 where the model accepts it (reasoning models do not), strict JSON schema, one call per model per run, no fallback to another provider (a failed model is recorded as failed, not replaced). No model sees another's answer.
3. **Model choice.** For each provider, the newest flagship-tier model on OpenRouter that supports strict JSON and is under the panel price ceiling, unless the site owner pins a model id in Settings. The exact model id is recorded.
4. **Answers.** Per hypothesis: expected verdict (`supported`, `rejected` or `inconclusive`), probability of `supported` (0 to 1) and a reason of up to 60 words. Per forecast: the low and high ends of an 80% range. No single-number forecasts are requested or shown. Per forecast series: the trend's direction (rising, falling, flat or mixed) and a description of up to 60 words. A review of the method (strengths, weaknesses, one suggestion) and of the outcomes so far, up to 80 words each. Charts are always drawn from the official data, never by a model.
5. **Validation in code.** Unknown ids, probabilities outside 0 to 1, non-numeric values and ranges with low above high are dropped, and the number dropped is shown.
6. **Scoring in code.** When a hypothesis gets its pre-registered statistical verdict in `data/hypotheses.json`, each model's probability gets a Brier score (inconclusive results are not scored). When the ABS figure for a forecast period arrives, each 80% range is checked for a hit and given an interval score (Gneiting and Raftery 2007, alpha 0.2), which penalises both width and misses. The code-computed baseline is scored the same way as the benchmark.
7. **Model reliability (computed in code, Research → Model reliability).** Agreement between models: share of model pairs giving the same verdict, and Krippendorff's alpha (nominal, any number of models, missing answers allowed), pooled over every hypothesis in every run with a seeded 500-draw bootstrap 95% interval; at least 10 judgements before a rating is given, with 0.8 counted as strong and under 0.667 as not reliable. The model that departs most is found by recomputing alpha with each model left out. Stability: each model against its own previous answer (same model version only), with the Wilson interval. Response: share of runs answered and items rejected as invalid. Accuracy, once results arrive: Brier score and its skill against a coin toss (0.25), and 80% range hits and interval score with skill against the code-computed statistical range. Agreement is not accuracy, and the page says so.
8. **Budget.** Runs go in the background (WP-Cron), started by hand or monthly on the 1st of each month in the site's time zone (Settings → Schedule). Each monthly run publishes the synthesis (consensus and the differences between models, explained) and each model's description of the trends and its forecast ranges. Each run has its own cost cap ($1.50 by default; five flagship models cost about $0.75), and the site's monthly AI budget still applies. Models are asked cheapest first, and a model is skipped only when its expected cost (prompt size and a full answer at OpenRouter's listed prices) no longer fits in what is left of the cap, so one expensive model never stops the cheaper ones. The comparison is not held to the news engine's daily budget, and does not use it up.
9. **Synthesis (computed in code).** Each model also tags its reasons from a fixed list (`reason_tags`, e.g. overseas evidence, too little time since 2022, exposure is not adoption) and its method concerns (`weakness_tags`). WorkWatch AI then computes, per hypothesis: the consensus probability as the median across models; agreement (all agree, most agree with a 60% majority, or split); robustness (at least four answers, not split, and the median stays on the same side of 50% whichever single model is left out); the reason tags cited only by each side of a disagreement; and any model more than 0.25 from the median, named with its own reason. Per forecast: the consensus 80% range (median low end to median high end), whether all ranges overlap, any model whose range misses the consensus range, and the distance and width relative to the statistical baseline. Per run: how many models raise each method concern. No model writes or sees the synthesis.
10. **Publication.** The public panel shows each model's answer in its own row, the code-computed baseline in a labelled row, and the spread across models (range of probabilities, count of each verdict, widest and narrowest ranges). Every run is published in full at `/wp-json/aiww/v1/model-panel`.

Limits: the models share much of their training data and may have read the same reports, so agreement between them is weak evidence. A median of LLM forecasts can match a human crowd but leans toward "yes" (Schoenegger et al. 2024), so the panel is expected to overstate the chance that a hypothesis is supported; its mean probability is compared with the share actually supported once verdicts arrive. Providers update models under the same name, so each answer belongs to its model id and date. The comparison can show whether models agree and whether any beats the statistical baseline; it cannot show whether AI is affecting jobs.

## 7. Quality framework

The public methodology page is set out under the seven dimensions of the ABS Data Quality Framework: institutional environment, relevance, timeliness, accuracy, coherence, interpretability and accessibility.

Still to do before claiming research standing:

- Mint a versioned DOI: switch on the Zenodo GitHub integration for this repository (the licence, `CITATION.cff` and `.zenodo.json` are in place), then cut a release.
- The hypotheses, tests and verdict rules were fixed in a public, dated commit (c6655ca, 20 December 2026) before the tests were run: an informal date-stamp, not a registry filing ([PREREGISTRATION.md](PREREGISTRATION.md) has the plan, the analysis code in `analysis/` and the power check). A hindsight back-test of the method since 2022 is in [BACKTEST.md](BACKTEST.md).
- Have a person check a sample of the AI-written study summaries against the papers ([SUMMARY-CHECK.md](SUMMARY-CHECK.md)).
- Recruit a second coder, so blind second coding and alpha can start.
- Ask one or two Australian labour economists to review this methodology, and list them and any conflicts of interest. Human expert review matters more here because so much of the work is AI-assisted (section 0).
- File the next test plan (OSCA data after February 2026) on a public registry before it is run.
- Write up the share of Australian redundancy rounds that cite AI as a research paper once 20 or more rounds are verified: our searches found no peer-reviewed study of AI as an employer's stated reason for job cuts (LITERATURE-REVIEW.md, Part 2).

## 8. Living research: looking forward as well as back

*Added 23 December 2026 at the principal researcher's direction.*

**The research is not static, for two reasons.** AI is advancing quickly, so a finding about 2023's tools may not hold for 2027's. And most data on jobs lag: they show what has already happened. Occupation-level employment arrives months late, and the free series ended in February 2026. Peer-reviewed studies often describe AI from two or more years earlier. A method that waited only for these would always be describing the past.

### 8.1 How it is kept current

| When | What is reviewed | What can change |
| --- | --- | --- |
| Daily | News of events | New draft events, each checked by a person |
| Monthly | JSA job ads | The descriptive trends, with the data date shown |
| Quarterly | ABS releases, new peer-reviewed studies, other trackers (the recall audit), and the indicator list below | The literature review, the indicator list, and whether a new test is needed |
| Any time | A major change in what AI can do, a break in a data series, or a study that contradicts a result here | An early review of the parts affected |

Rules that keep a moving project honest:

1. **Every result carries its dates**: the period its data cover and the day it was computed. It is a reading at that date.
2. **A new test gets a new dated plan before it is run.** New data never re-opens an old verdict quietly.
3. **Old results stay published** beside new ones, with the reason for the change in the change log.
4. **A change in AI is not a reason to change the rules after seeing the results.** It is a reason for a new test.
5. **Papers are added only if they can be read in full**, and are corrected in dated entries.

### 8.2 Leading and lagging indicators

A **lagging** indicator shows what has happened. A **leading** indicator tends to move first. A Reserve Bank staff paper calls job ads usually one of the first signs of a shift in employers' demand for workers ([RBA 2026](https://rba.gov.au/publications/insights/australian-economy/2026/monitoring-early-effects-of-ai-on-the-labour-market.html)). An earlier Bank study tested this on the unemployment rate from 1989 to 2019 ([RBA 2025](https://www.rba.gov.au/publications/bulletin/2025/apr/how-useful-are-leading-labour-market-indicators-at-forecasting-the-unemployment-rate.html)):

- A combined measure of ABS vacancies, ANZ-Indeed job ads and consumers' unemployment expectations improved forecasts up to six quarters ahead. Job ads alone did so for about three quarters.
- Employers' stated hiring intentions, and consumers' expectations alone, did no better than a simple benchmark.
- The JSA ads used in this project had too short a history to be tested reliably.

Those results are for the whole economy. They do not show that ads work for one occupation, or for AI.

| Indicator | Type | New data | Source | Status here |
| --- | --- | --- | --- | --- |
| Job ads by occupation | Candidate leading | Monthly | JSA Internet Vacancy Index | In use (H4). L1 finds a small lead over employment, below the size fixed as useful, and no gain in prediction |
| Employers' view of AI and their vacancies, now and over the next 12 months | Candidate leading | Quarterly since August 2026 | [ABS Job Vacancies](https://www.abs.gov.au/media-centre/media-releases/ai-has-low-impact-job-vacancies-august) | Added to the watch list. August 2026: 4% said AI had reduced their vacancies, under 1% said it had raised them; 8% expected a fall within a year and 1% a rise. Businesses with under five employees are left out. Employers' stated intentions have not forecast unemployment well, so treat the 12-month view with care |
| Announced cuts not yet made | Candidate leading | As reported | This tracker | In use, with a check after six months. The share that go ahead is the test of whether they lead |
| Weaker AI links (reported and possible) | Candidate leading | As reported | This tracker | New in 2.8. Totals are saved daily with the counter. Not tested. The test will be how often these links are later stated by the employer, with its rules fixed before it is run |
| Entry-level ads and young workers' jobs | Candidate leading | Quarterly | JSA, ABS | In use (H2, H2b). Inconclusive. The Reserve Bank paper says young people's outcomes may be an early signal, but they swing with the economy and vary a lot from quarter to quarter |
| Moves into and out of work | Candidate leading | Quarterly by exposure | ABS | Not yet held. The Reserve Bank paper found little difference by AI exposure so far, and the measure is volatile |
| AI skills in job ads | Candidate leading (use of AI) | To be decided | Several | Planned: PREREGISTRATION.md section 15.4. Dawson and others (2021) proposed this for Australia as a leading indicator of adoption by industry, but did not test it against later adoption or jobs. The Reserve Bank paper warns that part of any rise is a change in wording |
| Business use of AI | Moves before effects, but reported late | Every two years; monthly for small and medium firms | [ABS](https://www.abs.gov.au/media-centre/media-releases/business-adoption-artificial-intelligence-accelerates-2024-25); [National AI Centre tracker](https://www.ai.gov.au/news-and-insights/reports/ai-adoption-tracker/how-we-collect-data-ai-adoption) | Added to the watch list. ABS: about 12% of businesses used AI in 2024–25, 35% of large ones. The two surveys ask different questions and should not be joined |
| What AI can do | Moves first, link to jobs unproven | As models are released | METR, Epoch AI | In use (H8). Capability has grown fast without a matching change in jobs |
| Hours per worker | Moves with employment, or just before | Quarterly | ABS | In use (H5). Inconclusive |
| Employment and unemployment | Lagging | Monthly or quarterly | ABS | In use (H1). Unit-group data end February 2026 |
| Redundancies by occupation, and work and earnings a year later | Lagging | No fixed schedule; 2015-16 to 2023-24 so far | [JSA, Recent trends for displaced workers](https://www.jobsandskills.gov.au/publications/recent-trends-displaced-workers-australia), from tax records | New in 2.11 (R1 to R3, PREREGISTRATION.md section 18). Redundancies shifted towards exposed occupations over eight years, but the data cannot say why |
| Verified AI-attributed cuts | Lagging | As reported | This tracker | In use: the counter |
| Peer-reviewed studies | Lagging | Quarterly search | LITERATURE-REVIEW.md | In use |

### 8.3 Rules for leading indicators

1. **Candidate until shown.** An indicator is called leading only after a test, fixed in advance, shows on past Australian data that it moves first and by a useful amount. None has passed yet.
2. **A signal is a prompt, not a finding.** A move in a leading indicator starts a closer look. It never counts as evidence that AI has affected jobs, and it never enters the counter.
3. **False alarms are recorded.** When a candidate signals a change that does not arrive, that is published. The back-test already shows job-ad gaps this large at dates before AI.
4. **Several together.** One indicator moving alone is weak. The review looks for agreement between measures that come from different sources.
5. **Forecasts are ranges**, scored when the real figure arrives (section 6). The project does not forecast a number of jobs lost to AI.

**The gap this leaves.** No indicator here has yet been shown to give useful early warning of AI's effect on Australian jobs. Saying so, and testing candidates in public, is part of the contribution.

## 9. Change log

In every entry, ChatGPT's release means its public release on 30 November 2022 ([OpenAI's announcement](https://openai.com/index/chatgpt/)). On 24 December 2026 that date was written out wherever this document, the site, the reports and the AI prompts date something by ChatGPT. The same day, the public wording of the placebo-date test (running the test as if AI had arrived years earlier) was rewritten in plain words, and the Research and Hypotheses pages now lead with what each result means, with the technical figures folded beneath. One claim was withdrawn: the overview's job-ads chart said gaps as large as its own had been found at placebo dates. Those dates were tested per step of exposure, not on the chart's figures, and the closest matching comparison found a gap outside its placebo range (PREREGISTRATION.md section 15.5). No method, test or result changed.

On 25 December 2026, at the principal researcher's direction, section 0 and the site's statements on AI were reworded to say that the research is AI-assisted and directed by a person, how that direction shaped it, and how AI's suggestions are judged. The earlier wording was "AI-assisted and partly AI-generated". What AI wrote and drafted is still listed, and the use of ChatGPT outside this project is now disclosed. No method, test or result changed.

| Version | Date | Change |
|---|---|---|
| 2.11 | January 2027 | The principal researcher supplied Jobs and Skills Australia's data on redundancies by occupation and asked for it to be built in. Three secondary tests (R1 to R3) were fixed in a public commit before they were run (PREREGISTRATION.md section 18). R1: redundancy rates fell less in more AI-exposed occupations between 2015-16 and 2023-24 (Supported as an association; it cannot show an AI effect, it rests on professional occupations and it is not seen with a second index). R2: no lower chance of being back in work a year later, of a size that matters (Rejected). R3: earnings a year later (Inconclusive). Gross (2026), a working paper on Australian payroll records, joins the research list; its text and its Table 2 give different figures, so only its abstract and table are used. No count and no earlier verdict changes. |
| 2.10 | December 2026 | At the principal researcher's direction, the scope now says how this research differs from news about AI agents acting on their own, and news attention to AI is named as a possible bias that has not been measured. A codebook rule says that an agent failing is not a job event. No event, count, test or verdict changes. |
| 2.9 | December 2026 | At the principal researcher's direction, the counter now opens with the four levels side by side, each with why it is included. The opposite of AI washing is named (unstated AI), and the effect of each error on the counts is shown. Rounds were rechecked for an AI link, using the employer's own documents where they could be opened: Block, WiseTech (February 2026) and Bendigo Bank (April 2026) move from reported to stated. This reverses the 2.3 change for WiseTech, whose ASX release names AI. Five rounds gain a possible link and three a disputed one. No Australian number is attached to the three stated changes, so the count of jobs is unchanged. The counting rule, the tests and every verdict are unchanged. |
| 2.8 | December 2026 | At the principal researcher's direction: every round that raises AI is graded by the strength of the link (stated, reported, possible, disputed), AI is coded apart from automation and general technology, and AI washing is defined, with warning signs listed for employer-stated rounds. Weaker links join the list of candidate leading indicators. The counting rule, the tests and every verdict are unchanged. |
| 2.7 | December 2026 | Built in the literature review's recommendations. Section 8 added: the research is a living process, with a review cycle and a list of leading and lagging indicators. Amendment 4 fixed in public before it was run (PREREGISTRATION.md section 15): synthetic difference-in-differences, a second peer-reviewed exposure index (Tolan et al. 2021), and L1, a test of whether job ads lead employment by occupation (Inconclusive: a small lead, no gain in prediction). No earlier verdict changes. The AI draft's misses and false alarms are now measured by field and will be published at 20 events. Planner advice on augmenting now says to test it first. The first 20 papers of the review were read in full: five that could not be obtained were replaced, and the claim that job ads move before employment "in every study" was withdrawn as wrong. Mason, Chen and Evans (2025), Dawson and others (2021), Frank and others (2025) and Borland and Coelli (2022) added to the research panel in place of Cebulla (2024), Borland and Coelli (2017) and Arntz and others (2016), which had not been read in full. |
| 2.6 | December 2026 | Secondary test H8 added and run: does the gap between more and less AI-exposed occupations widen as frontier AI capability grows? Capability is METR's 50% task time horizon, recomputed in code from METR's raw runs (`analysis/capability.py`), with the Epoch Capabilities Index as a check. The plan, with a horse race against a straight-line trend so that a steady post-2022 trend cannot be credited to capability, was fixed in public commits before it was run (PREREGISTRATION.md section 14). Both outcomes Inconclusive; H8 changes no other verdict. |
| 2.5 | December 2026 | After an outside methodology review: corrected a label that called February 2022 the month ChatGPT launched; one definition of the exposure fifths (equal shares of 2021 employment) for the overview and the Research page, which had used two different job-ad calculations under one label; the descriptive gradient weighted by 2021 employment; the headline follows the formal tests; findings lead with the comparison against the year before ChatGPT, and job ads are read against the fake-date spread; minimum detectable effects, a 2023 Q1 break-date check and a note that H6 cannot come out Rejected at this noise (PREREGISTRATION.md section 13, `analysis/amendment3.py`); `upper_bound` and `lower_bound` number precision and a `global` scope so ceilings and company-wide figures can never be counted; model forecasts scored on every verdict (Inconclusive counts as not Supported) against the base rate rather than a coin toss; event regression fixtures (`tests/events.php`); the AI model panel (section 6) is hidden from the public site until the formal tests give it results to be scored against. |
| 2.4 | December 2026 | Added section 0: a statement that the research is AI-assisted and partly AI-generated, what is and is not left to AI, and the research process. Literature review of 20 peer-reviewed papers (LITERATURE-REVIEW.md). Exposure-band estimates and a parallel-trends sensitivity analysis added as a dated amendment (PREREGISTRATION.md section 12). Research panel: seven peer-reviewed studies added and every study labelled by evidence type. Model panel yes-bias stated as a limit. |
| 2.3 | December 2026 | Rechecked the first events against the codebook: CBA's July 2025 voice-bot cuts and WiseTech's restructure moved to `reported_inference` (the employers' quoted words do not name AI); CBA's reversal recorded; Qantas re-sourced to Reuters with the CEO's AI quote. Added comparison rounds (`reductions_not_ai`) and the share of redundancy rounds that cite AI; a bootstrap interval for alpha and a 20-event minimum before alpha is published; a quarterly recall audit against other Australian trackers; the open event export (JSON and CSV, CC BY 4.0) and citation files; codebook rules for paraphrase, syndicated copy, trade press and open-ended figures; data checks in CI; and the pre-registration draft with analysis code and simulated power. |
| 2.2 | December 2026 | Multi-model synthesis computed in code (consensus, agreement, leave-one-out robustness, differences explained by fixed reason tags); prompt `panel-v2`. ABS EQ08 occupation history committed to the repo; admin prompts when historical data are missing or due. JSA Internet Vacancy Index job ads by occupation committed (to November 2026); Excel upload for its monthly updates. |
| 2.1 | December 2026 | Added step 1 of the exposure gradient monitor (historical data upload and trend identification in code) and the multi-model comparison (section 6): pre-registered hypotheses and forecast questions in `data/hypotheses.json`, put to DeepSeek, Claude, ChatGPT, Qwen and Mistral with the same prompt and data, scored in code, published separately from statistical results. |
| 2.0 | December 2026 | Counter renamed to "Documented AI-attributed job cuts". Added attribution source, other stated reasons, six-month follow-up of planned cuts, blind second coding and reliability reporting, fixed source panel, alias-based duplicate matching, daily snapshots, official denominators, research panel and AI extraction guardrails (prompt `extract-v2`). Counting now requires the employer's own attribution; journalist-only links are shown separately. |
| 1.0 | December 2026 | First release (software v0.1.0): verified events only, AI primary or contributing, lower bound of ranges, occurred and planned separate. |

## References

The 34 papers reviewed (33 peer-reviewed and one conference paper) are listed in [LITERATURE-REVIEW.md](LITERATURE-REVIEW.md). Those cited above:

- Callaway, B., Goodman-Bacon, A. & Sant'Anna, P. (2026). Difference-in-differences with a continuous treatment. *American Economic Review*, 116(12). https://doi.org/10.1257/aer.20240137
- Borland, J. & Coelli, M. (2022). The Australian labour market and the digital economy. Paper for the ABS and Reserve Bank of Australia conference. Not peer-reviewed. https://www.rba.gov.au/publications/other-confs/abs-and-rba-joint-conferences/2022/pdf/abs-rba-conference-2022-borland-coelli.pdf
- Rambachan, A. & Roth, J. (2023). A more credible approach to parallel trends. *Review of Economic Studies*, 90(5). https://doi.org/10.1093/restud/rdad018
- Roth, J. (2022). Pretest with caution: event-study estimates after testing for parallel trends. *American Economic Review: Insights*, 4(3). https://doi.org/10.1257/aeri.20210236
- Schoenegger, P. et al. (2024). Wisdom of the silicon crowd: LLM ensemble prediction capabilities rival human crowd accuracy. *Science Advances*. https://doi.org/10.1126/sciadv.adp1528
- Tolan, S., Pesole, A., Martínez-Plumed, F., Fernández-Macías, E., Hernández-Orallo, J. & Gómez, E. (2021). Measuring the occupational impact of AI: tasks, cognitive abilities and AI benchmarks. *Journal of Artificial Intelligence Research*, 71, 191–236.
- Dawson, N., Williams, M.-A. & Rizoiu, M.-A. (2021). Skill-driven recommendations for job transition pathways. *PLOS ONE*, 16(8), e0254722. https://doi.org/10.1371/journal.pone.0254722
- Mason, C., Chen, H. & Evans, D. (2025). AI adoption and firm demand for workers and skills: New insights from Australia. *Australian Journal of Labour Economics*, 28(1), 1–24. https://ajle.org/index.php/ajle_home/article/download/303/225/400

Other references:

- Acemoglu, D., Autor, D., Hazell, J. & Restrepo, P. (2022). Artificial Intelligence and Jobs: Evidence from Online Vacancies. *Journal of Labor Economics*. https://www.nber.org/papers/w28257
- Australian Bureau of Statistics (2026). Update on the Labour Force Modernisation and future release plans. https://www.abs.gov.au/articles/update-labour-force-modernisation-and-future-release-plans
- Brynjolfsson, E., Chandar, B. & Chen, R. (2025, updated 2026). Canaries in the Coal Mine? Stanford Digital Economy Lab. https://digitaleconomy.stanford.edu/news/canariesaug26/
- Department of Employment and Workplace Relations (2026). The AI and employment in Australia report. https://www.dewr.gov.au/node/17696
- Earl, J., Martin, A., McCarthy, J. D. & Soule, S. A. (2004). The Use of Newspaper Data in the Study of Collective Action. *Annual Review of Sociology*, 30. https://www.annualreviews.org/doi/abs/10.1146/annurev.soc.30.012703.110603
- Gmyrek, P., Berg, J. et al. (2025). Generative AI and Jobs: A Refined Global Index of Occupational Exposure. ILO Working Paper 140. https://www.ilo.org/publications/generative-ai-and-jobs-refined-global-index-occupational-exposure
- Gneiting, T. & Raftery, A. E. (2007). Strictly Proper Scoring Rules, Prediction, and Estimation. *Journal of the American Statistical Association*, 102(477). https://doi.org/10.1198/016214506000001437
- Hayes, A. F. & Krippendorff, K. (2007). Answering the Call for a Standard Reliability Measure for Coding Data. *Communication Methods and Measures*, 1(1). https://doi.org/10.1080/19312450709336664
- Humlum, A. & Vestergaard, E. (2025). Large Language Models, Small Labor Market Effects. NBER w33777. https://www.nber.org/papers/w33777
- Jobs and Skills Australia (2025). Our Gen AI Transition. https://www.jobsandskills.gov.au/studies/generative-artificial-intelligence-capacity-study
- Reserve Bank of Australia (2025). How Useful are Leading Labour Market Indicators at Forecasting the Unemployment Rate? *Bulletin*, April. https://www.rba.gov.au/publications/bulletin/2025/apr/how-useful-are-leading-labour-market-indicators-at-forecasting-the-unemployment-rate.html
- Reserve Bank of Australia (2026). Monitoring Early Effects of AI on the Labour Market. RBA Insight 2026-09. https://rba.gov.au/publications/insights/australian-economy/2026/monitoring-early-effects-of-ai-on-the-labour-market.html
- Yale Budget Lab (2026). What we do and don't know about how AI is affecting the labor market. https://budgetlab.yale.edu/research/what-we-do-and-dont-know-about-how-ai-affecting-labor-market
