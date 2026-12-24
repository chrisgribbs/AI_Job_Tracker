# Literature review: AI exposure and the Australian labour market

Version 2, 23 December 2026 (Part 1 written 21 December 2026). Part of the AI WorkWatch research record ([METHODOLOGY.md](METHODOLOGY.md), section 0 and section 8).

> **AI-assisted.** The principal researcher, Dr Chris Gribble, commissioned this review, set its scope and reading standard, and read and accepted it. An AI model (Claude, Anthropic) did the research and drafting: it searched for the papers, read them, and wrote the summaries and judgements below. Every paper is cited with the page it was read from so the summaries can be checked against the originals. Treat the summaries as a careful reader's notes, not as the authors' own words.

How Part 1 changed the project is recorded under "What changed after this review".

**Extended on 23 December 2026.** Part 2, at the end, adds 14 papers on the areas the project has grown into since Part 1 was written. It also corrects Part 1, which is left as written so the record shows what was known when. All 20 places in Part 1 have since been read in full: five papers were replaced, and one main conclusion, that job ads move before employment, was wrong. See “Part 1 read in full”. The principal researcher has read the recommendations in Part 2 and asked for them to be built in.

**Date note, 24 December 2026.** Statements timed by ChatGPT now give its public release date, 30 November 2022 ([OpenAI's announcement](https://openai.com/index/chatgpt/)), in both parts. No finding changed.

## Summary

AI Market Watch is on track: its central design, an exposure-gradient comparison of occupations before and after ChatGPT's release on 30 November 2022, is the design the best peer-reviewed studies use, and its inconclusive results match what population-level studies find elsewhere. Across the 20 peer-reviewed papers reviewed here, no study using national data finds a measurable aggregate employment effect of generative AI yet; the clear effects are in narrow settings (freelance platforms, single firms, lab tasks).

Three findings matter most for the project:

- **The method needs one fix.** The main model estimates a single slope on a continuous exposure score. Callaway, Goodman-Bacon and Sant’Anna (2026, *AER*) show that this kind of estimate is only a clean causal comparison across doses under a stronger assumption than ordinary parallel trends. Roth (2022) and Rambachan and Roth (2023) show that a pass-or-fail placebo, like H6, is a weak gate. Both point to the same upgrade: report dose bins and a parallel-trends sensitivity analysis.
- **The H3 result has support.** The project’s one interval that excludes zero (automation exposure negative, augmentation exposure positive) is the pattern the micro studies predict: substitution where AI does the task (Hui et al. 2024; Demirci et al. 2025), gains where it assists the worker (Brynjolfsson et al. 2025; Noy and Zhang 2023).
- **The project’s most original part has no peer-reviewed literature.** There is no peer-reviewed study of employer-stated AI attribution in layoff announcements, and no peer-reviewed causal study of generative AI and Australian employment. The documented-cuts counter and the Australian gradient test both address real gaps in the journals. The gradient test is not the first Australian test of its kind, though: DEWR published a similar model in a government report in July 2026 (see the last section).

The main weakness is the evidence base the project shows readers: only 1 of the 16 studies in its research panel (Acemoglu et al. 2022) is a peer-reviewed journal article. The recommendations section lists what to add.

## What the project covers

AI Market Watch (WorkWatch AI, [repository](https://github.com/chrisgribbs/ai_job_tracker)) asks whether AI is changing Australian work, and answers with three separate layers that are never added together ([METHODOLOGY.md](https://github.com/chrisgribbs/ai_job_tracker/blob/main/docs/METHODOLOGY.md), version 2.3).

| Layer | Question | Method | Status (21 Dec 2026) |
| --- | --- | --- | --- |
| Documented AI-attributed job cuts | Which Australian employers say they cut or created jobs because of AI, and how many? | Verified event records coded to a codebook; counts only the employer’s own attribution; lower bounds; planned cuts followed up at six months; share of all redundancy rounds that cite AI | Built; recall audit found 11 of 22 events listed by other trackers (50%); second coder not yet recruited |
| Exposure-gradient test | Have more AI-exposed occupations done worse since November 2022 than their own 2014–2019 paths predict? | JSA automation and augmentation exposure for 357 ANZSCO unit groups; ABS EQ08 employment and hours, EQ07a age split, JSA job ads; detrended continuous-dose difference-in-differences with wild cluster bootstrap; hypotheses H1 to H6 fixed in a dated commit (c6655ca) before testing | Run 20 Dec 2026: every verdict Inconclusive; H3 automation −7.1% per SD (−13.2% to −0.9%), augmentation +5.7%; placebo H6 not passed |
| Multi-model panel | What do five AI model families expect each hypothesis and forecast to show, and are they accurate? | Same prompt and data to DeepSeek, Claude, ChatGPT, Qwen and Mistral; probabilities and 80% ranges scored with Brier and interval scores | Built; no hypothesis has a scorable verdict yet |

The project also back-tests the method since 2022 with fake break dates and shuffled exposure ([BACKTEST.md](https://github.com/chrisgribbs/ai_job_tracker/blob/main/docs/BACKTEST.md)), and since 21 December 2026 requires two years of post-break data and a shuffle test before any verdict. Its published research panel (`data/research.json`) holds 16 items, mostly government, think-tank and working-paper sources.

## How the papers were chosen

Twenty papers were selected to test each of the project’s three layers against the literature, not to survey AI and work in general. Google Scholar blocks automated access, so the search ran through web search, publisher pages, RePEc/IDEAS, Crossref and author-hosted full texts, using the terms a Scholar search would use (generative AI, occupational exposure, employment, difference-in-differences, Australia, automation risk, event data, forecasting).

Inclusion rules:

1. Published in a peer-reviewed journal (venue confirmed on the publisher, Crossref or RePEc record). Working papers such as Brynjolfsson et al.’s *Canaries in the Coal Mine?* and Humlum and Vestergaard’s Danish study are discussed only as context, because they are not yet peer-reviewed.
2. Speaks directly to one of the project’s design choices: how exposure is measured, what effects to expect, how to identify them, or how to collect and score the evidence.
3. Read beyond the abstract: for each paper the full text or an author-hosted version was opened where available, and data, design, estimates and stated limits recorded. Where only the abstract could be opened, the entry says so. Three foundational papers (Arntz et al. 2017, Autor et al. 2003, Earl et al. 2004) were not reopened and are summarised from their published versions.

The 20 papers fall into five groups: exposure measures (5), theory and macro (2), causal evidence on AI and labour (6), Australian evidence (2), and methods the project relies on (5).

## The 20 papers

| # | Paper | Venue | Setting | Design | Headline finding | Bears on |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | Frey and Osborne (2017) | *Technological Forecasting and Social Change* 114 | US, 702 occupations | Expert labels + classifier | 47% of US jobs at high risk | Exposure scores |
| 2 | Arntz, Gregory and Zierahn (2017) | *Economics Letters* 159 | US, PIAAC | Task-level re-estimate | About 9% at high risk, not 38% | Exposure scores |
| 3 | Felten, Raj and Seamans (2021) | *Strategic Management Journal* 42(12) | US | Ability-to-AI-application linkage | AIOE, AIIE, AIGE indices | Second exposure index |
| 4 | Eloundou, Manning, Mishkin and Rock (2024) | *Science* 384 | US | Human + GPT-4 task rubric | 80% of workers have ≥10% of tasks exposed | Generative-AI exposure |
| 5 | Casas, Fernández-Macías et al. (2026) | *Structural Change and Economic Dynamics* | Europe, 2008–2024 | 352 benchmarks to abilities to tasks | Exposure rising fast in all occupations | Exposure changes over time |
| 6 | Autor, Levy and Murnane (2003) | *Quarterly Journal of Economics* 118(4) | US, 1960–1998 | Task model | Computers replace routine tasks, complement non-routine | Automation vs augmentation |
| 7 | Acemoglu (2025) | *Economic Policy* 40(121) | US | Task-based macro model | TFP gain ≤0.66% over 10 years | Expected effect size |
| 8 | Acemoglu, Autor, Hazell and Restrepo (2022) | *Journal of Labor Economics* 40(S1) | US vacancies 2010–2018 | Exposure × establishment | Exposed firms cut non-AI hiring; no aggregate effect | Job ads, aggregation |
| 9 | Kauhanen and Rouvinen (2025) | *Applied Economics Letters* | Finland, all wage earners | Synthetic DiD | No significant employment or earnings effect after 2 years | Design benchmark |
| 10 | Hui, Reshef and Zhou (2024) | *Organization Science* | Upwork, 92,547 freelancers | DiD | Writers: jobs −2%, earnings −5.2% | Substitution |
| 11 | Demirci, Hannane and Zhu (2025) | *Management Science* 71(10) | Global freelance platform | DiD | Automation-prone posts −21% | Substitution, job ads |
| 12 | Brynjolfsson, Li and Raymond (2025) | *Quarterly Journal of Economics* 140(2) | 5,172 support agents | Staggered rollout | Resolutions/hour +15%; +36% for least skilled | Augmentation |
| 13 | Noy and Zhang (2023) | *Science* 381 | 444 professionals | RCT | Time −37%, quality +0.45 SD | Augmentation |
| 14 | Borland and Coelli (2017) | *Australian Economic Review* 50(4) | Australia | Descriptive labour-market review | No fall in total work, no faster churn | Australian baseline |
| 15 | Cebulla (2024) | *Labour and Industry* 34(3) | Australia, Census 2011–2021 | Panel, 5 exposure indices | Exposed occupations grew | Australian baseline |
| 16 | Earl, Martin, McCarthy and Soule (2004) | *Annual Review of Sociology* 30 | Event data | Review | News data biased toward large, newsworthy events | Counter |
| 17 | Roth (2022) | *AER: Insights* 4(3) | Methods | Theory + 12 replications | Pre-trend tests have low power and distort estimates | H6 placebo |
| 18 | Rambachan and Roth (2023) | *Review of Economic Studies* 90(5) | Methods | Partial identification | Robust intervals under bounded trend violations | H1–H5 inference |
| 19 | Callaway, Goodman-Bacon and Sant’Anna (2026) | *American Economic Review* 116(12) | Methods | Theory | Dose comparisons need stronger assumptions | Continuous exposure dose |
| 20 | Schoenegger et al. (2024) | *Science Advances* | 12 LLMs, 31 questions | Forecasting tournament | LLM median matches human crowd; leans yes | Model panel |

### Exposure measures

**1. Frey and Osborne (2017), “The future of employment: How susceptible are jobs to computerisation?”** Machine-learning experts hand-labelled 70 occupations as automatable or not; a Gaussian-process classifier using nine O\*NET bottleneck variables (perception and manipulation, creative and social intelligence) extended this to 702 US occupations. With a 0.7 cut-off, 47% of US employment was rated high risk. The paper defined a whole literature and was applied to Australia (about 40% of jobs). Critiques matter for the project: Coelli and Borland (2019) show the labels are subjective, the U-shaped risk distribution is largely an artefact of the model, and the 47% figure moves from 64% to 31% as the cut-off moves from 0.5 to 0.9; on 2013–2018 US data its scores add nothing once routine-task measures are controlled for. **For the project:** a whole-occupation probability is the wrong unit; the project’s use of task-based JSA scores is the better choice.

**2. Arntz, Gregory and Zierahn (2017), “Revisiting the risk of automation.”** Using PIAAC worker-level task data, they show that jobs inside one occupation differ a lot in their tasks. Allowing for this cuts the US high-risk share from 38% (occupation-based) to about 9%. **For the project:** exposure varies within occupations, so the exposure dose is measured with error. Measurement error in a continuous dose biases the gradient toward zero, which is one reason H1 may be underpowered.

**3. Felten, Raj and Seamans (2021), “Occupational, industry, and geographic exposure to artificial intelligence.”** The AI Occupational Exposure index links the Electronic Frontier Foundation’s AI progress measures for 10 applications (image recognition, translation, reading comprehension and others) to 52 O\*NET abilities through a crowd survey, then aggregates to occupations, industries (AIIE) and US counties (AIGE). It measures what AI can do, not whether it is used, and it predates generative AI (an LLM-specific update exists only as a working paper). **For the project:** this is the most common second index in the literature. Cebulla (2024) found it among the few indices partly related to Australian employment change. It is a strong candidate for the “second exposure index” robustness check the methodology plans (currently ILO 2025).

**4. Eloundou, Manning, Mishkin and Rock (2024), “GPTs are GPTs: Labor market impact potential of LLMs.”** Human annotators and GPT-4 rated each O\*NET task on whether an LLM, alone or with software built on it, could cut the time to do it by half at equal quality. About 80% of US workers have at least 10% of tasks exposed and 19% have at least half. Exposure rises with wages and education, the reverse of earlier automation waves. The authors state that they make no prediction about adoption or timing. **For the project:** this is the closest peer-reviewed analogue to the JSA scores. It shows that GPT-based ratings can track human ratings, but also that exposure is a capability measure, not an adoption or displacement measure.

**5. Casas, Fernández-Macías, Martínez-Plumed, Gómez, González Vázquez and Salotti (2026), “A rising tide: revisiting the occupational impact of AI in the generative era.”** Read as the JRC working-paper version. They link 352 AI benchmarks to 14 cognitive abilities, 108 tasks and 127 ISCO occupations, weighting by research intensity, and track exposure from 2008 to 2024. Exposure grew exponentially across all occupational groups, led by ideas-related abilities (comprehension and expression, attention and search, reasoning). High-skilled occupations are most exposed, but the rise is broad-based. **For the project:** a static 2025 exposure score treats 2022 and 2026 exposure as the same. If exposure has risen everywhere, the cross-occupation gradient shrinks relative to the level, which weakens a gradient design.

### Theory and expected effect size

**6. Autor, Levy and Murnane (2003), “The skill content of recent technological change.”** The task model: computers substitute for routine cognitive and manual tasks and complement non-routine analytic and interactive tasks. Over 1960–1998, industries and occupations that computerised moved away from routine tasks, and this accounts for a large share of the shift in demand toward college-educated labour. **For the project:** this is the theory behind splitting automation from augmentation (H3). Its lesson is that task reallocation within jobs shows up before headcount falls, which supports testing hours (H5), job ads (H4) and job content, not just employment.

**7. Acemoglu (2025), “The simple macroeconomics of AI.”** Using task-exposure estimates and experimental cost savings in a task-based model, he estimates a total factor productivity gain of no more than 0.66% over 10 years, and under 0.53% after adjusting for hard-to-learn tasks. He argues the gains come from a small share of tasks that are both exposed and profitable to automate, and that new tasks created by AI are uncertain. **For the project:** small aggregate effects are the expected result, not a failure of the method. The project’s smallest effect worth detecting (1 to 2% per SD) is plausible against this benchmark, which means the power problem is structural.

### Causal evidence on AI and labour

**8. Acemoglu, Autor, Hazell and Restrepo (2022), “Artificial intelligence and jobs: Evidence from online vacancies.”** Using US Burning Glass vacancies (2010–2018) and each establishment’s baseline occupation mix, they find that a one SD rise in Felten exposure goes with about 16% more AI vacancies, changed skill requirements, and fewer non-AI vacancies (about −12% for 2014–2018, smaller with firm fixed effects). They find no detectable effect at the occupation or industry level, and say they cannot yet reconcile the two. **For the project:** this is the strongest support for H4 (ads move first), and the clearest warning that establishment effects can wash out at occupation level. The vacancy-to-employment link is a proxy, as the authors note.

**9. Kauhanen and Rouvinen (2025), “Assessing early labour market effects of generative AI: Evidence from population data.”** Finnish register data on all wage earners, two years after ChatGPT's release on 30 November 2022, compared across occupations by exposure with synthetic difference-in-differences. No statistically significant difference in employment or earnings; results are similar within occupational groups. The working-paper version reported faster wage growth in exposed occupations, which did not hold up as significant in the published version. **For the project:** the nearest peer-reviewed analogue to H1. A null with near-complete population data in a small, open, high-income economy is what the Australian result also shows, and it validates the project’s planned synthetic DiD option. Only the abstract and publisher summary could be opened.

**10. Hui, Reshef and Zhou (2024), “The short-term effects of generative AI on employment: Evidence from an online labor market.”** Difference-in-differences on 92,547 Upwork freelancers from January 2022 to April 2023, with freelancer and month fixed effects and occupation clustering. After ChatGPT's release on 30 November 2022, writing freelancers lost 2.0% of monthly jobs and 5.2% of monthly earnings relative to others; image-AI tools had similar effects on designers. Higher-quality freelancers were hurt at least as much. Limits stated by the authors: off-platform work is unseen, the profiles are one snapshot, and the effects are short-run. **For the project:** clear substitution exists where the whole task is automatable. The finding that top performers are not protected argues against assuming only low-skill or junior workers lose.

**11. Demirci, Hannane and Zhu (2025), “Who is AI replacing? The impact of generative AI on online freelancing platforms.”** About eight months after ChatGPT's release on 30 November 2022, job posts for automation-prone writing and coding work fell 21% relative to manual-skill work; image-generation tools cut image-creation posts by 17%. Remaining posts were more complex and paid more. Declines were steeper where Google Trends showed more awareness of ChatGPT. **For the project:** demand (posts) responds before supply, supporting H4, and the composition of ads changes, supporting H2b’s entry-level measure. Read from the Crossref abstract and publisher pages.

**12. Brynjolfsson, Li and Raymond (2025), “Generative AI at work.”** A GPT-based assistant rolled out to 5,172 customer-support agents (mostly in the Philippines) at a Fortune 500 software firm. Resolutions per hour rose about 15% (preferred estimate), with about 36% gains for the least skilled and near-zero gains for the most experienced. Customer sentiment improved, escalations fell and attrition fell. Agents who used the tool kept some of the gains during outages, suggesting learning. The authors note it is one firm and do not estimate employment. **For the project:** this is augmentation evidence: productivity rises fastest for novices. It is the micro basis for the project’s H3 augmentation result, and a reason not to assume young or entry-level workers lose first (H2).

**13. Noy and Zhang (2023), “Experimental evidence on the productivity effects of generative AI.”** A pre-registered experiment with 444 college-educated professionals on realistic writing tasks. ChatGPT cut time by about 37% and raised graded quality by 0.45 SD; weaker writers gained most, compressing the distribution. Time moved from drafting to editing. Two weeks later, treated workers were more likely to use ChatGPT in their jobs. Short, self-contained tasks likely overstate real gains. **For the project:** task restructuring within jobs is fast and large, so hours (H5) and job content may move before headcount. The study’s pre-registration is a model for the project’s own.

### Australian evidence

**14. Borland and Coelli (2017), “Are robots taking our jobs?”** Using ABS series on total hours, employment and occupational change, they show that the total amount of work in Australia has not fallen since computers spread, and that the pace of occupational change and job turnover has not accelerated. They also show the flaws in forecasts of mass job loss, applying the Arntz et al. task method to Australia. Only the abstract and introduction could be opened. **For the project:** this sets the Australian baseline. Its measures of the pace of change in the occupational mix are simple, peer-reviewed series the project could track alongside the gradient test.

**15. Cebulla (2024), “The time-less threat of automation: Has new technology been the predicted job killer?”** Census employment for 475 ANZSCO four-digit occupations in 2011, 2016 and 2021, and the Internet Vacancy Index, regressed on five exposure indices (Frey and Osborne, two OECD measures, Felten AIOE, and a work-task automatability model) across five sectors. No index was consistently related to employment change; exposed occupations often grew, including within manufacturing, which lost about 20% of jobs. Explanatory power was low (R² rarely above 0.1). **For the project:** the only peer-reviewed study testing exposure indices against Australian occupation data. It ends in 2021, before generative AI, which leaves 2022 onward open. Its finding that indices measuring current capability work better than forward-looking ones supports using more than one index.

### Methods the project relies on

**16. Earl, Martin, McCarthy and Soule (2004), “The use of newspaper data in the study of collective action.”** Reviews selection bias (which events get reported) and description bias (how accurately) in news-derived event data. Larger, more dramatic, more proximate events and those involving prominent actors are over-reported, and coverage shifts with news attention. Fixed source sets and stable coding rules reduce drift. **For the project:** this is why the counter is a lower bound and why the fixed source panel and recall audit exist. The audit’s 50% recall is consistent with the selection bias this literature describes.

**17. Roth (2022), “Pretest with caution: Event-study estimates after testing for parallel trends.”** Pre-trend tests often have low power: a linear violation that passes the test half the time can still bias estimates by as much as the estimated effect. Conditioning on passing makes the bias worse. In 12 published papers, many had pre-tests too weak to detect important violations. He recommends sensitivity analysis instead of relying on a pass or fail. **For the project:** H6 is a pass-or-fail gate. The project’s back-test already found that placebo breaks give spreads as large as the real estimates. Roth’s result says to report how large a trend violation would overturn the result, not only whether the placebo passes.

**18. Rambachan and Roth (2023), “A more credible approach to parallel trends.”** Instead of assuming parallel trends hold exactly, bound how far post-period violations can differ from pre-period ones (for example, no more than a multiple M of the largest pre-period violation, or a smooth trend). This gives robust confidence sets and a “breakdown” value of M at which the result stops excluding zero. **For the project:** this is the formal tool for the problem H6 revealed. Applied to the H3 automation estimate, it would show how much differential pre-trend that interval can absorb.

**19. Callaway, Goodman-Bacon and Sant’Anna (2026), “Difference-in-differences with a continuous treatment.”** With a continuous dose, ordinary parallel trends identifies the effect of each dose on those who received it, but comparing effects across doses (the slope) also requires “strong parallel trends” or picks up selection bias. Two-way fixed effects slope coefficients are weighted averages that can be hard to interpret. **For the project:** the main model, `beta × exposure × post`, is exactly this estimand. The H1 to H5 coefficients are only causal slopes under the stronger assumption. Reporting effects by exposure quintile against the lowest quintile, and using the paper’s estimators, would address this.

**20. Schoenegger, Tuminauskaite, Park, Bastos Valdece and Tetlock (2024), “Wisdom of the silicon crowd.”** A median of 12 LLMs forecast 31 binary questions from a Metaculus tournament. The LLM crowd beat a 50% coin toss (Brier 0.20 vs 0.25) and was statistically indistinguishable from 925 human forecasters (0.19), but forecasts leaned toward yes (mean about 57% when 45% resolved yes) and were overconfident. Showing GPT-4 and Claude 2 the human median improved them. **For the project:** the panel’s median aggregation and Brier scoring follow this paper’s design. Its acquiescence bias predicts that the panel will overstate the probability that H1 to H5 are “supported”; that should be reported as a known bias, and checked against the 0.25 coin-toss benchmark the project already uses.

## What the literature agrees on

**1. Aggregate effects so far are small or undetectable.** Every peer-reviewed study using national or population data finds no clear employment effect: Finland after two years (Kauhanen and Rouvinen 2025), US occupations and industries before generative AI (Acemoglu et al. 2022), and Australia from 2011 to 2021 (Borland and Coelli 2017; Cebulla 2024). Acemoglu’s (2025) model says this is expected: under 0.7% TFP over a decade. The project’s Inconclusive verdicts sit squarely in this consensus.

**2. Clear effects appear where the unit is narrow.** Freelance platforms show substitution within months (Hui et al. 2024: −5.2% earnings; Demirci et al. 2025: −21% posts). Single firms and experiments show large augmentation (Brynjolfsson et al. 2025: +15% output; Noy and Zhang 2023: −37% time). The gap between narrow and aggregate effects is itself a finding: Acemoglu et al. (2022) see effects within establishments that vanish at occupation level.

**3. Automation and augmentation pull in opposite directions.** The task model (Autor et al. 2003) predicts it; the micro studies show it. Where AI does the whole task, demand falls; where it assists the worker, output and sometimes demand rise. The project’s H3 result (automation −7.1%, augmentation +5.7% per SD) shows this pattern in Australian data, but it is not a finding: it does not survive correction for testing five hypotheses. That it contradicts JSA’s assumption that augmentation is neutral is consistent with the micro evidence, not an anomaly.

**4. Demand signals move before employment.** Vacancies and job posts respond first in every study that measures both (Acemoglu et al. 2022; Demirci et al. 2025). This supports H4, while the back-test warns that job-ad gaps of the same size also appear at fake dates.

**5. Exposure is not adoption, and it is a moving target.** All five exposure papers measure technical capability. Eloundou et al. (2024) and Felten et al. (2021) say so directly; Arntz et al. (2017) show exposure varies within occupations; Casas et al. (2026) show it is rising fast everywhere. A single fixed score is a noisy, shrinking proxy for treatment.

**6. Junior and low-skill workers are not clearly the losers.** In augmentation settings the least experienced gain most (Brynjolfsson et al. 2025; Noy and Zhang 2023). In substitution settings, top freelancers lose at least as much (Hui et al. 2024). The widely cited evidence that young workers in exposed jobs are losing out is still a working paper. The project’s H2 (young workers hit harder) is therefore a genuinely open question, and its inconclusive +1.5% estimate is consistent with the peer-reviewed record.

**7. Credible design now means robustness to trend violations.** The methods literature has moved past a single placebo test toward sensitivity analysis (Roth 2022; Rambachan and Roth 2023) and toward estimands that are clear about what a continuous dose identifies (Callaway et al. 2026).

## Gaps in the literature, and where the project fits

| Gap | What the peer-reviewed record holds | Does the project fill it? |
| --- | --- | --- |
| Australian causal evidence since ChatGPT's release on 30 November 2022 | None. The two Australian papers end in 2017 and 2021. RBA, DEWR and JSA work is not peer-reviewed, but DEWR's July 2026 report includes a similar model on the same exposure scores and ABS survey | Partly: the H1–H6 gradient test is not the first Australian test; DEWR's came first. It adds a plan fixed in public before the tests were run, placebo dates and open code. Publishing it in a journal would still help fill the peer-reviewed gap |
| Employer-stated AI attribution (“AI washing”) | No peer-reviewed study of whether firms’ AI explanations for layoffs match the facts; only press and think-tank commentary | Yes, uniquely: the counter, the share of redundancy rounds citing AI, and the six-month follow-up of planned cuts are original data. No comparable dataset exists in the journals |
| Augmentation measured at population level | Augmentation is shown in single firms and experiments, not in national data | Partly: H3’s augmentation estimate is a population-level test, but only one interval excludes zero and it fails the placebo gate |
| Exposure versus actual use | Exposure indices are capability measures; almost no peer-reviewed study links occupational exposure to measured adoption | No. The project uses JSA exposure only. Usage data (Anthropic Economic Index, ABS business AI-use surveys) could be added as a second dose |
| Young and entry-level workers | No peer-reviewed estimate yet; the key US evidence is a working paper | Partly: H2 and H2b test it, but sub-major-group age cells are coarse and the result is inconclusive |
| Job creation and new tasks | Theory predicts new tasks (Acemoglu 2025; Autor et al. 2003) but empirical work on AI-created jobs is thin | Partly: the project tracks employer-stated AI job creation and new role types, which few studies do |
| Speed of exposure change | Only Casas et al. (2026) track exposure over time | No. The project uses one static JSA score |
| Hours and intensive margin | Few studies of hours; Noy and Zhang show time reallocation in tasks | Yes: H5 tests hours per worker (inconclusive, +0.7%) |
| LLM forecasts of economic outcomes | Peer-reviewed LLM forecasting work uses general questions, not labour-market hypotheses scored against official data | Yes: the multi-model panel, scored with Brier and interval scores against ABS releases, is novel. It needs time to accumulate scored items |
| Pre-registration in AI labour research | Rare outside experiments (Noy and Zhang is an exception) | Yes, with a caveat: the plan is a dated commit written after seeing descriptive data, which the project discloses. A registry filing would strengthen it |

## Recommendations for the project

None of these are made in the repository yet; they are for review first. Changes to the analysis would be reported as deviations from the fixed plan, as its section 11 already does.

**Method (highest priority)**

1. **Report effects by exposure quintile, not only as a slope.** Estimate each quintile against the least-exposed quintile, and add the Callaway, Goodman-Bacon and Sant’Anna (2026) continuous-dose estimator. This shows whether the H1 and H3 slopes rest on strong parallel trends.
2. **Add a Rambachan and Roth (2023) sensitivity analysis to every main estimate.** Publish the breakdown value: how large a post-2022 trend violation, relative to the largest pre-period one, would make the H3 automation interval include zero. This turns the H6 pass-or-fail gate into a graded statement.
3. **Run synthetic difference-in-differences as a standard robustness check**, as Kauhanen and Rouvinen (2025) did for Finland. That makes the Australian and Finnish results directly comparable.
4. **Use Felten et al.’s AIOE, or Eloundou et al.’s GPT exposure, as the second index** alongside or instead of ILO 2025. Both are peer-reviewed, both have ANZSCO crosswalks via ISCO or O\*NET, and Cebulla (2024) found AIOE partly predictive in Australia.
5. **Treat measurement error in exposure as a reason for low power**, and say so beside the power check. Arntz et al. (2017) show within-occupation variation is large.

**Evidence base**

6. **Add peer-reviewed studies to the research panel.** Priority: Kauhanen and Rouvinen (2025), Hui et al. (2024), Demirci et al. (2025), Brynjolfsson et al. (2025), Eloundou et al. (2024), Cebulla (2024) and Borland and Coelli (2017). Label each item as peer-reviewed, working paper or report, so readers can weigh them.
7. **Use Cebulla (2024) as the Australian pre-period baseline** in the methodology: it shows exposure indices did not predict Australian employment change from 2011 to 2021.

**Counter and model panel**

8. **Position the counter as original research on stated attribution.** The literature has no study of AI-washing in layoff announcements. A short paper on the share of Australian redundancy rounds that cite AI, with Earl et al. (2004) as the methods frame, would be publishable once 20+ rounds are verified.
9. **Report the model panel’s yes-bias.** Following Schoenegger et al. (2024), publish the panel’s mean probability of “supported” against the eventual share supported, and keep the 0.25 coin-toss benchmark.
10. **File the next test plan on a registry** (OSF or AEA RCT Registry style) before the 2026 Q3+ OSCA-based extension is run, to move beyond an informal dated commit.

## References

The 20 reviewed papers, with the page each was read from.

1. Acemoglu, D. (2025). The simple macroeconomics of AI. *Economic Policy*, 40(121), 13–58. [RePEc record](https://ideas.repec.org/a/oup/ecpoli/v40y2025i121p13-58..html)
2. Acemoglu, D., Autor, D., Hazell, J. & Restrepo, P. (2022). Artificial intelligence and jobs: Evidence from online vacancies. *Journal of Labor Economics*, 40(S1), S293–S340. [Full text](https://pascual.scripts.mit.edu/research/ai_jobs/ai_jobs.pdf)
3. Arntz, M., Gregory, T. & Zierahn, U. (2017). Revisiting the risk of automation. *Economics Letters*, 159, 157–160.
4. Autor, D., Levy, F. & Murnane, R. (2003). The skill content of recent technological change. *Quarterly Journal of Economics*, 118(4), 1279–1333.
5. Borland, J. & Coelli, M. (2017). Are robots taking our jobs? *Australian Economic Review*, 50(4), 377–397. [Abstract](https://au.vlex.com/vid/are-robots-taking-our-855675183)
6. Brynjolfsson, E., Li, D. & Raymond, L. (2025). Generative AI at work. *Quarterly Journal of Economics*, 140(2), 889–942. [Full text](https://economics.mit.edu/sites/default/files/2026-11/GenerativeAIatWork_qjae044.pdf)
7. Callaway, B., Goodman-Bacon, A. & Sant’Anna, P. (2026). Difference-in-differences with a continuous treatment. *American Economic Review*, 116(12), 4437–4483. [AEA](https://www.aeaweb.org/doi/10.1257/aer.20240137)
8. Casas, P., Fernández-Macías, E., Martínez-Plumed, F., Gómez, E., González Vázquez, I. & Salotti, S. (2026). A rising tide: Revisiting the occupational impact of AI in the generative era. *Structural Change and Economic Dynamics*. [ScienceDirect](https://sciencedirect.com/science/article/pii/S0954349X26001396); [working paper](https://ideas.repec.org/p/ipt/laedte/202602.html)
9. Cebulla, A. (2024). The time-less threat of automation: Has new technology been the predicted job killer? *Labour and Industry*, 34(3), 298–321. [Article](https://informahealthcare.com/doi/full/10.1080/10301763.2024.2363573)
10. Demirci, O., Hannane, J. & Zhu, X. (2025). Who is AI replacing? The impact of generative AI on online freelancing platforms. *Management Science*, 71(10), 8097–8108. [Crossref](https://api.crossref.org/works/10.1287%2FMNSC.2024.05420)
11. Earl, J., Martin, A., McCarthy, J. & Soule, S. (2004). The use of newspaper data in the study of collective action. *Annual Review of Sociology*, 30, 65–80.
12. Eloundou, T., Manning, S., Mishkin, P. & Rock, D. (2024). GPTs are GPTs: Labor market impact potential of LLMs. *Science*, 384(6702), 1306–1308. [Preprint](https://arxiv.org/abs/2303.10130v4)
13. Felten, E., Raj, M. & Seamans, R. (2021). Occupational, industry, and geographic exposure to artificial intelligence. *Strategic Management Journal*, 42(12), 2195–2217. [RePEc record](https://ideas.repec.org/a/bla/stratm/v42y2021i12p2195-2217.html)
14. Frey, C. B. & Osborne, M. (2017). The future of employment: How susceptible are jobs to computerisation? *Technological Forecasting and Social Change*, 114, 254–280. [RePEc record](https://econpapers.repec.org/RePEc:eee:tefoso:v:114:y:2017:i:c:p:254-280); critique in [Coelli and Borland (2019)](https://melbourneinstitute.unimelb.edu.au/__data/assets/pdf_file/0005/3197111/wp2019n10.pdf)
15. Hui, X., Reshef, O. & Zhou, L. (2024). The short-term effects of generative artificial intelligence on employment: Evidence from an online labor market. *Organization Science*. [Full text](https://www.ifo.de/DocDL/cesifo1_wp10601.pdf)
16. Kauhanen, A. & Rouvinen, P. (2025). Assessing early labour market effects of generative AI: Evidence from population data. *Applied Economics Letters*. [ETLA record](https://www.etla.fi/julkaisut/akateemiset-julkaisut/assessing-early-labour-market-effects-of-generative-ai-evidence-from-population-data.md)
17. Noy, S. & Zhang, W. (2023). Experimental evidence on the productivity effects of generative artificial intelligence. *Science*, 381(6654), 187–192. [Full text](https://economics.mit.edu/sites/default/files/inline-files/Noy_Zhang_1_0.pdf)
18. Rambachan, A. & Roth, J. (2023). A more credible approach to parallel trends. *Review of Economic Studies*, 90(5), 2555–2591. [RePEc record](https://ideas.repec.org/a/oup/restud/v90y2023i5p2555-2591..html)
19. Roth, J. (2022). Pretest with caution: Event-study estimates after testing for parallel trends. *American Economic Review: Insights*, 4(3), 305–322. [Full text](https://scholar.harvard.edu/sites/scholar.harvard.edu/files/jroth/files/roth_pretrends_testing.pdf)
20. Schoenegger, P., Tuminauskaite, I., Park, P., Bastos Valdece, R. & Tetlock, P. (2024). Wisdom of the silicon crowd: LLM ensemble prediction capabilities rival human crowd accuracy. *Science Advances*. [Preprint](https://arxiv.org/html/2402.19379v6); [LSE record](https://researchonline.lse.ac.uk/id/eprint/125626)

Entries 3, 4 and 11 were not opened in this review; their summaries rest on the published versions as widely cited, and on the project’s own reading in its methodology. Project documents: [METHODOLOGY.md](https://github.com/chrisgribbs/ai_job_tracker/blob/main/docs/METHODOLOGY.md), [PREREGISTRATION.md](https://github.com/chrisgribbs/ai_job_tracker/blob/main/docs/PREREGISTRATION.md).

## What changed after this review

The review was folded into the project on 21 December 2026 (method version 2.4). Changes, each recorded as a dated amendment rather than a silent edit:

| Recommendation | What was done | Where |
| --- | --- | --- |
| 1. Exposure bands, not only a slope | Done. Each exposure fifth is compared with the least exposed fifth, with the same model and bootstrap | `analysis/robustness.py`; [PREREGISTRATION.md](PREREGISTRATION.md) section 12 |
| 2. Parallel-trends sensitivity | Done, in a simple conservative form of Rambachan and Roth's relative-magnitudes bound, with breakdown values | Same |
| 3. Synthetic difference-in-differences | Planned, not yet run | METHODOLOGY.md section 5 |
| 4. Peer-reviewed second exposure index | Planned: Felten et al. AIOE or Eloundou et al. GPT exposure, mapped to ANZSCO | METHODOLOGY.md section 5 |
| 5. Exposure measurement error noted as a power limit | Done | PREREGISTRATION.md section 12 |
| 6. Peer-reviewed studies in the research panel, labelled by evidence type | Done: seven added; every study labelled peer-reviewed, working paper or report | `data/research.json` |
| 7. Cebulla (2024) as the Australian pre-period baseline | Done | METHODOLOGY.md section 1 and research panel |
| 8. Counter positioned as research on stated attribution | Recorded as a research aim | METHODOLOGY.md section 7 |
| 9. Model panel yes-bias reported | Done as a stated limit | METHODOLOGY.md section 6 |
| 10. Registry filing for the next test plan | Planned | METHODOLOGY.md section 7 |

*Update, 23 December 2026: rows 3 and 4 have now been run (PREREGISTRATION.md section 15) and change no verdict. The second score is Tolan and others (2021). Row 7 no longer stands: Cebulla (2024) could not be read in full, so Borland and Coelli (2022) is used instead.*

The new checks changed how the H1 result reads. The pooled H1 estimate (−3.7% per SD) compares 2023–2026 with all of 2014–2019. Against the year just before ChatGPT's release on 30 November 2022, employment in more exposed occupations is −0.3% per SD (−3.6% to +3.0%): most of the pooled gap opened between 2019 and 2022, before generative AI. This is consistent with the failed H6 placebo, and it is the kind of problem the review's methods papers warn about. Full results: [PREREGISTRATION.md](PREREGISTRATION.md) section 12 and `analysis/results/robustness-v1.json`.

The H3 result (automation exposure negative, augmentation exposure positive) has not yet been put through the same band and sensitivity checks, so the review's reading of it as consistent with the micro evidence should be held loosely until it is.

## How this relates to DEWR's test

The project's gradient test is not the first Australian test of its kind. The Department of Employment and Workplace Relations published [The AI and employment in Australia report](https://www.dewr.gov.au/node/17696) in July 2026, before this project's tests were run. Its main model compares 355 occupations by JSA automation exposure against their trends before ChatGPT's release on 30 November 2022, using the ABS Labour Force Survey from February 2015 to February 2026. It finds employment about 2% lower per SD of exposure by February 2026. The result is not statistically significant with two other exposure measures, or when the COVID period is left out of the years before that release.

## Part 2: the wider project (23 December 2026)

The review did need expanding. Part 1 covers AI exposure and employment. It has almost nothing on the employer tools, the worked examples, the adoption-timing advice, or the use of AI to do the research. Part 2 adds 14 papers, numbered 21 to 34, bringing the review to 34.

Every paper in Part 2 has now been read from start to finish. A paper stayed only if its whole text could be obtained. What that changed is listed under “What the full reading changed”.

Three findings matter most:

- **Part 1 missed an Australian study.** Mason, Chen and Evans (2025) compared 4,395 Australian firms using job ads to the end of 2023. Firms that adopted AI early advertised more non-AI jobs afterwards, not fewer. The effect is weak, by the authors’ own description, and the study does not show cause.
- **The employer tools rest on thinner evidence than the exposure test.** No study read here shows that a readiness score predicts success, or measures time saved in a small Australian organisation. The best evidence of gains comes from one very large online retailer, not a small employer.
- **The project’s use of AI is itself a research risk.** AI summaries of studies tend to overstate them, AI coding gets worse as categories get harder, and different AI models often make the same mistakes. The project has controls for each, but has measured only some of them.

### How these papers were chosen

- **Search.** More than 44 web searches on 23 December 2026, by topic and by known title. Google Scholar blocks automated access, so publisher pages, RePEc, PubMed Central, arXiv and university repositories were used instead.
- **Selection.** Each paper had to be peer-reviewed, bear on something the project claims or does, and be available in full. Australian, small-organisation and field evidence came first.
- **Reading.** An AI model (Claude) read the raw text of each paper from beginning to end, not a summary of it. The table says which version was read and what was not seen. No person has yet checked these entries against the papers.
- **Limits.** This is a structured narrative review, not a systematic one. One AI model chose the search terms and the papers, with no second reviewer. Requiring the full text favours open-access work, so some good papers are missing. “None found” below means none found in these searches.

### The 14 papers

| # | Paper | Setting and design | Main finding | What was read |
| --- | --- | --- | --- | --- |
| 21 | Mason, Chen and Evans (2025) | 4,395 Australian firms, job ads 2016–2023; regression | AI adopters’ non-AI job ads grew about 36% faster, a weak effect | Whole article |
| 22 | Autor, Chin, Salomons and Seegmiller (2024) | US occupations 1940–2018; patents linked to jobs, with instruments | Augmentation raises demand for an occupation, automation lowers it | Whole journal article, not its online appendix |
| 23 | Humlum and Vestergaard (2025) | Denmark, 18,109 workers in 11 exposed occupations; survey and registers | Use is uneven even within the same workplace and tasks | Whole article and supplement |
| 24 | Vaccaro, Almaatouq and Malone (2024) | 106 experiments; meta-analysis | People with AI beat people alone, but not the better of the two | Whole article and supplement |
| 25 | Fang, Yuan, Zhang, Donati and Sarvary (2026) | One global online retailer; seven randomised field experiments | Sales effects from none to 16.3%, depending on what AI replaced | Whole author version, with appendices |
| 26 | Alsawalqah and others (2026) | 15 interviews on small and medium firms in Jordan | Unclear uses, cost and old systems hold firms back | Whole article, not its supplement |
| 27 | Gómez and Palomas (2024) | 76 Spanish savings banks and cash machines, 1988–2004; panel | Early adopters kept a lead after others caught up | Whole accepted manuscript, with appendices |
| 28 | Geppert and others (2026) | 67 Swiss firms and 10 interview checks; readiness questionnaire | Readiness answers rise with AI use, but success was not tested | Whole article, not its supplement |
| 29 | Wang and Henderson (2026) | Five newly qualified vocational trainers in Victoria; case study | AI drafts look plausible but must be checked against unit requirements | Whole text, supplied by the principal researcher; its two tables and one figure were not seen |
| 30 | Kletter and others (2026) | Three Austrian nursing homes, 43 people; design study | 11 of 17 checked AI care notes contained errors | Whole article and supplement |
| 31 | Berntsen and others (2026) | Two Norwegian vocational schools; case study | Teachers learned AI largely on their own | Whole article, with appendix |
| 32 | Lin and Zhang (2025) | News articles on protests; AI coding against human coding | Moderate on yes/no questions, poor on harder categories | Whole author version |
| 33 | Kim, Garg, Peng and Garg (2025) | Over 350 AI models; benchmark and résumé tests | Models often give the same wrong answer | Whole paper, with appendices |
| 34 | Peters and Chin-Yee (2025) | 10 AI models, 4,900 summaries of studies | AI summaries overgeneralise more than expert ones | Whole article |

### Jobs and AI use

**21. Mason, Chen and Evans (2025), “AI adoption and firm demand for workers and skills.”** Firms that advertised for AI skills in 2016–2019 (322 of 4,395) were compared with the rest in 2020–2023, allowing for industry, location and past advertising. Non-AI ads grew about 36% faster in adopters (25% to 47%). Adoption added only about 1% to what the model explains, and the authors call the effects weak. Exposure to AI made no difference on its own. Ads for more exposed occupations grew more slowly in firms that had not adopted AI. **Limits:** ads are not jobs, and extra ads may be replacing people who left. One AI ad was enough to count as an adopter, and only 25% of 9.55 million ads could be matched to an employer. The period includes COVID and barely covers generative AI. A check on 373 large firms was too small to settle whether workforces grew. **For the project:** the exposure test compares occupations and cannot see which employers use AI. This study suggests that difference matters.

**22. Autor, Chin, Salomons and Seegmiller (2024), “New Frontiers.”** Patents are matched to what an occupation produces (augmentation) and to the tasks it does (automation). A 10% rise in augmentation exposure raised an occupation’s employment by about 0.36% a decade; the same rise in automation exposure cut it by about 0.42%. About 60% of 2018 employment was in kinds of work added since 1940, an estimate from shares of job titles rather than a count of workers. The two exposures are strongly correlated (0.74 for 1980–2018). **Limits:** US patents and text matching. Dead job titles are not removed, so jobs lost cannot be measured. Automation’s effect appears to have grown since 1980 and augmentation’s to have weakened, but the authors say their measures are too new for firm conclusions. They leave AI as an open question. **For the project:** this is national evidence for the split behind H3, from before generative AI. The overlap is the same difficulty the project met: H3’s two halves are hard to tell apart.

**23. Humlum and Vestergaard (2025), “The unequal adoption of ChatGPT.”** By January 2024, 41% had used ChatGPT for work, from 65% of marketing workers to 12% of financial advisers. Women were 16 percentage points less likely to have used it, and still 12 points less likely when compared with men in the same workplace with the same tasks. Among workers who saw large time savings but did not plan to use it, 42% said they needed training and 36% said their employer restricted use. Telling workers about expected time savings changed what they believed, not what they did. **Limits:** 18% of those invited answered, all 11 occupations were chosen as exposed, and time savings are what workers expected, not measured. **For the project:** exposure is not use. Training and employer rules matter to people who are willing but held back, which supports costing training.

### Automate, augment, and small organisations

**24. Vaccaro, Almaatouq and Malone (2024), “When combinations of humans and AI are useful.”** Across 370 effect sizes, people with AI did better than people alone (g = 0.64) but worse than the better of the person or the AI (g = −0.23). Losses were in decision tasks. Creation tasks leaned positive (0.19), but not clearly, and only 34 of the 370 effects were of that kind. Combining helped where the person was the stronger partner (0.46) and hurt where the AI was (−0.54). Showing the AI’s explanation or confidence made no difference. **Limits:** results vary widely, there are signs of publication bias in the 0.64 figure, most tasks were in laboratories, and the studies end in mid-2023. In over 95% of effects the person made the final decision, so other ways of sharing work were hardly tested. **For the project:** “augment” is not automatically the safe choice. The advice should turn on who does the task better, which only testing shows. Keeping a person in charge can still be right where a rare mistake is costly.

**25. Fang, Yuan, Zhang, Donati and Sarvary (2026), on generative AI and sales in online retail.** Customers or products were randomly given an AI-supported or the usual process in seven parts of one large retailer, in 2023–2024. An AI chatbot raised sales by 16.3% where the alternative was no reply at all. Against human agents it made no clear difference. AI with a person to take over did 25% better than no reply, and 11.5% better than people alone, though that last result is uncertain. Better search added 2.9% and product descriptions 2.1%. AI-written Google ad titles got about 10% fewer clicks. **Limits:** one very large platform, trials of one day to two months, and sales rather than profit; the cost of the AI is not reported. Two results came from the company and could not be checked. One author worked for the company and two were consultants to it. Gains looked larger for small sellers, but mostly not reliably so. **For the project:** the gain depended on what was there before. AI helped most where nobody was doing the job. The planner should ask what happens now, not only what AI could do.

**26. Alsawalqah and others (2026), on AI in small and medium firms.** Fifteen people were interviewed: five AI suppliers, five firms using AI and five considering it, with from under 10 to 200 staff. Expected benefit, support from the owner or manager, money and competition pushed firms to adopt. Firms still considering it were held back by not knowing which use would pay, cost, old systems, unclear rules and staff acceptance. Six of the 15 raised fear of job loss. **Limits:** one country, a third of those interviewed sell AI, employees were not interviewed, and no results were measured. **For the project:** it supports starting from one clear use and showing the full cost. It cannot say whether doing so works.

**27. Gómez and Palomas (2024), “The returns of early adoption of information technologies.”** Early adopters of cash machines still earned a higher return on assets in 2000–2004 (about 0.33 points), after others had matched them on machines. About 78% of the lead came from being early, not from having more machines. It came from revenue, not efficiency. The authors tested reputation, location, technical staff and network effects, and none explained it. **Limits:** 11 early adopters among 76 banks, one technology, and banks chose when to adopt. Every bank studied adopted in the end, so it says nothing about never adopting. The authors say AI is harder to study this way. **For the project:** it shows a lead from moving early can last. It does not show that waiting on AI will be costly. The “Start now or wait?” section is right to label its conclusion a judgement.

**28. Geppert and others (2026), “An organizational GenAI status assessment.”** This is the closest published equivalent found to the planner’s readiness questions: 24 items in nine groups, taking about eight minutes. In 67 Swiss firms, answers on people, processes, market, leadership, usability and trust rose with how much AI the firm said it used (correlations 0.41 to 0.56). Answers on data and infrastructure, partnerships and regulation did not. Checked against interviews in 10 firms, 56 of 106 comparisons agreed, 3 disagreed and 47 were unclear. **Limits:** firms volunteered, one person answered for each, and only three did not use AI. Everything was measured once, so readiness may come from using AI rather than lead to it. Success was not measured. A business association funded it. **For the project:** the planner’s 25 items are in the same position: reasonable, but not shown to predict success. Keeping the score out of the savings figures is the right choice.

### The training and care examples

**29. Wang and Henderson (2026), “Generative AI integration in Australian VET.”** Five trainers in Victoria, within two years of finishing the Certificate IV in Training and Assessment, were interviewed about using AI to prepare materials. They found the drafts plausible and useful for low-risk work, but often at the wrong qualification level, missing practical steps, or weak at linking an assessment to numbered unit requirements. None had practical guidance from their employer; one was told not to use AI for assessment questions. Four relied on free tools. The authors call this a problem of checking compliance, not mainly of factual errors. **Limits:** five people, one state, one interview each, all known to the interviewer. What they said was not tested against actual AI output. Interviews took place before the 2025 Standards took full effect, and before the regulator’s 2026 guidance that AI cannot replace professional judgement. **For the project:** it is the only Australian evidence here for the training organisation example. It supports the example’s step of checking each draft against the unit of competency, and the need for written rules and paid tools. It gives no time figures, so the hours in the example remain illustrative.

**30. Kletter and others (2026), on AI documentation with care workers.** A prototype turned recorded care conversations into draft notes. On average 55% of segments were relevant and 15% were wrong; 23% could be used as they stood. Private family details crept in. Five of 22 notes were thrown out because the AI had silently cut off part of the conversation, and only one worker noticed anything missing. **Limits:** 24 workers and 19 residents took part, but seven workers judged the notes. It used a locally run model, in aged care. People unable to consent were left out, and time saved was not measured. The authors say correcting notes may cancel the time saved. **For the project:** the NDIS example treats progress notes as a promising task. This supports its caution about checking and consent, and gives no basis for a savings figure. Checking must include looking for what is missing, not only what is wrong.

**31. Berntsen and others (2026), “Vocational teachers as AI pioneers.”** Teachers in an IT and media programme used AI for planning, feedback and adapting tasks, and moved assessment towards how students worked. Most of their learning was self-directed, and some paid for their own tools. **Limits:** four or five teachers (the paper gives both numbers), chosen as early adopters. Neither learning nor time was measured, and the authors used ChatGPT in part of their own analysis. **For the project:** with paper 29, it supports costing ongoing learning and tools in the training organisation example.

### AI as coder, judge and research assistant

**32. Lin and Zhang (2025), “Navigating the risks of using large language models for text annotation.”** GPT-4 matched human coding 82–85% of the time on a yes/no question, but that flatters it: on a stricter measure that balances misses and false alarms (F1) it scored 0.61 to 0.64. On protest size it scored 0.43 to 0.46. Repeated runs were very consistent on the first (0.93) and only moderate on the second (0.52). The authors advise two separate sets of 100 to 200 human-coded cases, one to improve the instructions and one to test them. Where accuracy matters, they would use AI as an assistant with people deciding. **Limits:** one subject, and models from 2024. **For the project:** the tracker’s AI drafts event records and a person verifies each one. How often the drafts are wrong, by field, has not been published. When it is, percentage agreement alone will not be enough. No second person has yet coded the events.

**33. Kim, Garg, Peng and Garg (2025), “Correlated errors in large language models.”** On one leaderboard, two models that were both wrong gave the same wrong answer 60% of the time, against about a third by chance. More accurate models were more alike, even across companies. Models used as judges marked shared mistakes as correct, and marked down models better than themselves. **Limits:** multiple-choice questions only. **For the project:** this gives measured support for its rule that agreement between models is not evidence. Three companies’ models checking each other are not three independent checks.

**34. Peters and Chin-Yee (2025), “Generalization bias in large language model summarization.”** AI summaries of medical articles had nearly five times the odds of overgeneralising compared with expert summaries (4.85, 3.06 to 7.70). That figure covers two OpenAI models and DeepSeek, not Claude. Asking for accuracy made it worse. The Claude models tested did not differ clearly from the original abstracts, yet one still overgeneralised in 22% of its summaries, and they are older than the one used here. **Limits:** mostly medical papers. **For the project:** this review is AI-written, so the risk applies to it. A person should check a sample of its summaries against the papers.

### Corrections to Part 1

Three older papers in Part 1 were summarised without being opened. Two have now been read from start to finish. For Arntz and others (2017), only the abstract could be opened; it confirms the 38% and 9% figures.

| Part 1 said | Correction |
| --- | --- |
| The two Australian papers end in 2017 and 2021 | Mason and others (2025) use Australian job ads to 2023. No peer-reviewed study was found that estimates generative AI’s effect on Australian employment |
| Augmentation is shown in single firms and experiments, not in national data | Autor and others (2024) show it in US national data for 1940–2018. It remains true for generative AI, as far as these searches found |
| The counter fills its gap “uniquely”, and nothing beyond commentary exists on AI washing | Too strong. A search cannot show that nothing exists. These searches found no peer-reviewed study of AI as an employer’s stated reason for job cuts |
| Autor, Levy and Murnane (2003) shows tasks change within jobs before headcount falls | The paper shows computers shifting work away from routine tasks, with almost 40% of their contribution coming from change within the same occupation. It does not test which comes first. Using it to support testing hours and job ads is the project’s reasoning |
| Earl and others (2004): fixed sources and stable rules reduce drift | The paper’s main remedies are using several sources and statistical correction. What newspapers leave out is the main error, not wrong facts; two sources overlapped on just over 40% of strikes. Bias can only be judged against an independent source, so the 50% recall figure should not be read as a measure of bias. The paper is about protests, not layoffs |

**How the 20 papers in Part 1 were read.** Part 1 did not record this fully. It names three read only in part or as an abstract: Kauhanen and Rouvinen (2025), Demirci and others (2025), and Borland and Coelli (2017). It names Casas and others (2026) as read in a working-paper version. Arntz and others (2017) is abstract only. Only Autor, Levy and Murnane (2003) and Earl and others (2004) are confirmed as read from start to finish. The other 13 have not been confirmed either way and need the same reading as Part 2. *Since done: see “Part 1 read in full”.*

### Gaps, and what this project adds

| Gap in the literature | What the project adds | What it does not add |
| --- | --- | --- |
| Generative AI and Australian employment | A public test with rules fixed in advance, placebo dates and open code | A finding: every formal test so far is inconclusive. It is not the first Australian test; DEWR’s came first |
| AI as an employer’s stated reason for cuts | An open Australian record with a source for every event, a codebook, and comparison rounds that do not cite AI | Scale or cause: three cuts count so far. Other trackers exist, and coding by a second person has not started |
| Whether AI saves time in small organisations | A trial design with timing before and after, usual-way jobs for comparison, and rules fixed in advance | Any result: the trial has not started. Five to ten volunteers cannot speak for small organisations generally |
| Whether readiness scores predict success | A structured set of items that could be tested | Validation: none yet, and the trial is too small to provide it |
| AI in Australian training and disability services | Worked examples that set official rules beside tasks and costs. Paper 29 studied trainers’ experience, not tasks, time or cost | Evidence: the organisations are fictional and the figures illustrative |
| When to adopt generative AI | Both sides of the argument, with the judgement labelled | New evidence on timing |
| Exposure compared with actual use | Nothing yet. The test uses exposure only | A measure of use. Mason and others show one way, using AI skills in job ads |
| How reliable AI is as a research assistant | A dated public record of what AI did, what people approved and what was corrected, including the errors above | A measured error rate, or a comparison with research done without AI |

The strongest claims to originality are the record of stated reasons, and the open account of doing research with AI. Both need human checking before they are written up.

**Areas this review does not cover.** No good paper that could be read in full was found on these, so the project should not claim support from the literature for them:

- **Whether AI advice helps small businesses.** At least one published trial exists, but its full text could not be obtained.
- **Whether small firms do better by moving first or second.** The same applies.
- **Whether the reasons employers give for layoffs are true.** The papers that could be read were about other questions.

### What should change in the project

These are the recommendations as first written. The table below them shows where each one stands.

1. **Measure the AI’s coding.** Compare AI drafts with the verified records, field by field, and publish error rates that count misses and false alarms separately. Recruit the second coder.
2. **Check a sample of the summaries.** A person reads five to ten of the 34 papers against the entries here and records any errors.
3. **Add paper 21 to the public research panel.** It is the most relevant Australian study the site does not show.
4. **Adjust the trial before it starts.** Record how each task is done now, including tasks nobody has time for, each organisation’s readiness answers and any training. Ask more than one person where possible. This describes differences; it cannot prove them.
5. **Reword “augment” advice.** Say that people working with AI can do worse than the better of the two alone, and that a short test should decide.
6. **Look for a measure of use.** Try AI skills in Australian job ads as a second measure beside exposure, with its plan fixed first.
7. **Review the planner’s “Start now or wait?” sources.** It cites a UK study of very small firms that could not be obtained in full for this review.
8. **Read the rest of Part 1 in full.** Use the same rule: replace any paper that cannot be obtained.

**Where each one stands (23 December 2026).** The principal researcher read these recommendations and asked for all of them to be built in.

| Recommendation | Status | Where |
| --- | --- | --- |
| 1. Measure the AI’s coding | Built. Misses and false alarms are counted by field, and will be published once 20 drafts can be compared. The second coder still has to be recruited | METHODOLOGY.md section 4, methodology page |
| 2. Check a sample of summaries | Ready for a person. Eight papers were drawn at random, with a form to fill in | SUMMARY-CHECK.md |
| 3. Add paper 21 to the panel | Done | Research page |
| 4. Adjust the trial | Done, before any organisation has joined | Trial plan, participant information and workbook |
| 5. Reword “augment” advice | Done | Planner report, “Where to focus” |
| 6. Look for a measure of use | Planned. The rules will be fixed before any data are looked at | PREREGISTRATION.md section 15.4 |
| 7. Review the “Start now or wait?” sources | Done. The study that could not be read is no longer cited | Planner report |
| 8. Read the rest of Part 1 | Done | “Part 1 read in full”, below |
| From Part 1: synthetic difference-in-differences | Run. It changes no verdict | PREREGISTRATION.md section 15 |
| From Part 1: a second peer-reviewed score | Run, with Tolan and others (2021). It changes no verdict | PREREGISTRATION.md section 15 |
| From Part 1: file the next plan on a registry | Waiting for a person, because it needs an account | METHODOLOGY.md section 7 |

### What the full reading changed

The first version of Part 2, earlier on 23 December 2026, relied on a page reader that returned extracts. The principal researcher asked for every paper to be read line by line, and for papers that could not be downloaded to be left out.

- **Taken out, because the full text could not be obtained:** Otis and others (2026), Nafizah and others (2024), Jöhnk and others (2021), and Eshghi and Astvansh (2023). Claims that rested on them are gone. So is background reading seen only in part.
- **Added, after reading in full:** papers 25, 26, 28 and 29.
- **Figures corrected:** paper 22’s correlation is 0.74, not 0.67. Paper 23’s figures now come from the journal article, and its training and restriction figures apply only to workers who saw large time savings but did not plan to use ChatGPT.
- **Reading corrected:** paper 32 was described as good on yes/no questions. Its stricter scores are only moderate.
- **Limits added:** most other entries now carry cautions that the extracts had missed, such as the weak effect in paper 21 and the unnoticed missing text in paper 30.

### Part 1 read in full: replacements and corrections

*Added later on 23 December 2026. Part 1 itself is unchanged, so the record shows what was believed at the time. Where Part 1 and this section differ, use this section.*

All 20 places in Part 1 now hold a paper read from start to finish. Fifteen are the original papers. Five could not be obtained in full, so they are no longer relied on and have been replaced.

| No longer relied on | Replaced by | What the replacement adds |
| --- | --- | --- |
| 2. Arntz and others (2017) | Frank, Ahn and Moro (2025), “AI exposure predicts unemployment risk”, *PNAS Nexus* | Tested exposure scores against US unemployment claims, 2010 to 2020. Scores agreed little with each other, any single score explained at most 10.7% of the variation, and Frey and Osborne’s explained almost none. Several together explained 29.8%. It does not show cause. The project should not rest on one score |
| 3. Felten and others (2021) | Tolan and others (2021), *Journal of Artificial Intelligence Research* | A score built from AI research activity, 14 abilities and 59 kinds of task, for 119 occupations. The authors measure technical potential only, and did not check it against job outcomes. It is now the project’s second score |
| 5. Casas and others (2026) | Septiandri, Constantinides and Quercia (2024), “The potential impact of AI innovations on U.S. occupations”, *PNAS Nexus* | Matched 24,758 US AI patents from 2015 to 2022 to written job tasks. Exposure arrived at different times: health jobs in 2016, software and factory jobs later. Its list differs sharply from scores based on language models, with insurance underwriters and proofreaders among the least affected. It does not cover language models. The link it reports with vacancies (0.58) appears only after one sector is removed; with every sector it is 0.28 and not significant |
| 14. Borland and Coelli (2017) | Borland and Coelli (2022), “The Australian labour market and the digital economy”, a conference paper for the ABS and Reserve Bank, **not peer-reviewed** | By the same authors, with later data. Hours of work per person have not fallen since computers spread. Routine manual work fell by 10.9 points as a share of jobs from 1986 to 2021, and routine office and sales work by 5.0 points since the early 2000s. The change has been steady and was under way by the 1970s |
| 15. Cebulla (2024) | Dawson, Williams and Rizoiu (2021), “Skill-driven recommendations for job transition pathways”, *PLOS ONE* | Used 8 million Australian job ads from 2012 to 2020. It proposes AI skills in job ads as an early sign of AI adoption by industry, but did not test whether the sign came before adoption or job changes. One author worked for an AI workforce company during part of the study |

That makes 33 peer-reviewed papers and one conference paper across the two parts.

**What this means for the project.** Borland and Coelli (2022) matters most. Routine office and sales jobs were shrinking as a share of Australian work for about 20 years before ChatGPT's release on 30 November 2022. Our reading is that many of those jobs are also rated highly exposed to AI, so the old trend alone could widen the gap. That is a further reason to measure each occupation against its own past, and not to read a gap as an effect of AI.

#### Corrections to what Part 1 said

| Paper or point | Part 1 said | After reading in full |
| --- | --- | --- |
| **Point 4: demand signals move before employment** | Vacancies and job posts respond first “in every study that measures both” | **Wrong.** Neither study cited shows this. Acemoglu and others (2022) worked out their employment figure from vacancies. Demirci and others (2025) measured posts only. Whether ads lead jobs is an open question, and the project’s own test found only a small lead that did not improve prediction |
| **Point 1: small effects are expected** | Acemoglu’s model predicts small effects on jobs | The model is about productivity, not employment. It does not say what to expect for jobs. The Australian support named there, papers 14 and 15, had not been read in full |
| **Point 5: exposure is not adoption** | All five exposure papers measure what AI could do, and exposure is rising fast everywhere | The first half stands, and now rests on papers 1 and 4 and the three replacements. “Everywhere” does not: the replacement for paper 5 shows it arriving unevenly |
| **Point 6: junior workers are not clearly the losers** | Novices gain most from AI, which is “a reason not to assume young or entry-level workers lose first” | Too strong. Neither study of novices measured hiring or demand for junior workers. The question is open |
| 1. Frey and Osborne | 47% of US jobs at high risk | Correct, but the authors say they make no attempt to estimate how many jobs will be automated, and say only “perhaps a decade or two”. Their accuracy check shows that the model reproduces their own labels, not that the labels were right. Read in the 2013 version |
| 4. Eloundou and others | 80% of workers have at least 10% of tasks exposed; 19% have at least half | These figures give half weight to tasks that need extra software. With a language model alone, 3% of workers have over half their tasks exposed. Three of the four authors worked at OpenAI or a body linked to it |
| 7. Acemoglu | Listed as one of 20 separate sources | Its inputs come partly from papers 4, 12 and 13, so it is not independent support for them |
| 8. Acemoglu and others | Strongest support for ads moving first | It covers 2010 to 2018, before generative AI, and compares firms with each other. Firms with more exposed work advertised fewer other jobs, but firms that actually took up AI hired more. Results were weaker with other exposure scores |
| 9. Kauhanen and Rouvinen | No significant effect | The working paper read here compares only the most and least exposed tenth of jobs, with wide margins of error. It finds pay about 2% higher in exposed jobs. The published abstract calls the pay result not significant |
| 10. Hui and others | Earnings fell 5.2%; top freelancers hurt at least as much | Among people who kept working, the fall in earnings was not significant. The finding on top freelancers is only suggestive for ChatGPT, and clearer for image tools |
| 11. Demirci and others | Posts fell 21% | That is the simplest estimate. Methods designed for this kind of data put it nearer 16%. Writing fell about 30% and software about 21%. There were only eight job groups to compare |
| 12. Brynjolfsson and others | Little gain for the most experienced | Top performers’ quality fell slightly. Managers chose who got the tool, and it ran on GPT-3 in 2020 and 2021 |
| 13. Noy and Zhang | 444 people, 37% less time; evidence of AI helping workers | Those are working-paper figures. The journal version reports 453 people, 40% less time and 18% higher quality. Most people handed in AI text unedited, and editing added nothing, so the authors say it mostly replaced effort and could reduce demand for writers |
| 17. Roth | 12 replications; testing first makes the bias worse | The simulations were modelled on 12 papers, not replications of them. Testing first usually makes the bias worse, not always |
| 18. Rambachan and Roth | The formal tool for the project’s trend problem | True, but the size of the allowed error has to come from knowledge of the subject, not convention |
| 19. Callaway and others | The project could use the paper’s estimators | Not fully. Every occupation has some exposure, so there is no unexposed group. Comparing with the least exposed still mixes in differences between the groups |
| 20. Schoenegger and others | The group of models matched the human crowd | Based on 31 questions, none about jobs. The test that the two were equal was not planned in advance. Simply averaging the human and machine forecasts did better than letting the model revise its own |

Some papers were read in an author’s version, because the journal version was not available: 1, 4, 7, 9, 10, 11, 13, 19, 20 and the replacement for 5. Online supplements were not read for 18, 19 or the replacement for 2.

H8 in the test plan quotes Casas and others (2026) for the idea that exposure is rising in every occupation. That paper could not be read in full, and its replacement does not support so broad a claim. The plan is left as written because it was fixed before the test. H8’s result was inconclusive, so no finding depends on it.

### References for Part 2

- Alsawalqah, H., Alshamaila, Y., Al-Shamaileh, O., Aljarah, I., Abadleh, A. & Al-Madi, N. (2026). Drivers and barriers of AI tool adoption in Jordanian SMEs: A qualitative TOE-based study. *Frontiers in Artificial Intelligence*, 9, 1801583. [Full text](https://pmc.ncbi.nlm.nih.gov/articles/PMC13649747/)
- Autor, D., Chin, C., Salomons, A. & Seegmiller, B. (2024). New frontiers: The origins and content of new work, 1940–2018. *Quarterly Journal of Economics*, 139(3), 1399–1465. [Full text](https://economics.mit.edu/sites/default/files/2026-04/New-Frontiers-QJE-v139%283%29-p1399-1465-Aug-2024.pdf)
- Berntsen, S. K., Granborg, Ø., Karstensen, S., Lahn, L. C. & Aakernes, N. (2026). Vocational teachers as AI pioneers. *International Journal for Research in Vocational Education and Training*, 13(3), 424–442. [Full text](https://www.pedocs.de/volltexte/2026/35357/pdf/IJRVET_2026_3_Berntsen_et_al_Vocational_Teachers_as_AI_Pioneers.pdf)
- Fang, L., Yuan, Z., Zhang, K., Donati, D. & Sarvary, M. (2026). Generative artificial intelligence and sales productivity: Field experiments in online retail. *Management Science*. DOI 10.1287/mnsc.2026.00623. [Record](https://pubsonline.informs.org/doi/10.1287/mnsc.2026.00623); [author version read, 29 June 2026](https://arxiv.org/pdf/2510.12049v6)
- Geppert, T., Block, A., Gröbli, M., Russ, C., Winter, M. & Gellrich, M. (2026). An organizational GenAI status assessment: Development and first field application in Switzerland. *Frontiers in Artificial Intelligence*, 9, 2019447. [Full text](https://pmc.ncbi.nlm.nih.gov/articles/PMC13856228/)
- Gómez, J. & Palomas, S. (2024). The returns of early adoption of information technologies: Order of adoption or level of adoption advantages? *MIS Quarterly*, 48(3), 1047–1076. [Accepted manuscript](https://zaguan.unizar.es/record/150745/files/texto_completo.pdf)
- Humlum, A. & Vestergaard, E. (2025). The unequal adoption of ChatGPT exacerbates existing inequalities among workers. *PNAS*, 122(1), e2414972121. [Full text](https://pmc.ncbi.nlm.nih.gov/articles/PMC11725873/)
- Kim, E., Garg, A., Peng, K. & Garg, N. (2025). Correlated errors in large language models. *Proceedings of the 42nd International Conference on Machine Learning*, PMLR 267, 30038–30066. [Record](https://proceedings.mlr.press/v267/kim25e.html); [author version](https://arxiv.org/html/2506.07962v1)
- Kletter, R., Hirschmanner, M., Frijns, H. A., Mayer-Haas, E. & Koeszegi, S. T. (2026). Developing an LLM-based documentation support system with care workers. *Frontiers in Digital Health*, 8, 1972601. [Full text](https://www.frontiersin.org/journals/digital-health/articles/10.3389/fdgth.2026.1972601/full)
- Lin, H. & Zhang, Y. (2025). Navigating the risks of using large language models for text annotation in social science research. *Social Science Computer Review*, in press when checked. [Record](https://researchconnect.stonybrook.edu/en/publications/navigating-the-risks-of-using-large-language-models-for-text-anno/); [author version](https://arxiv.org/pdf/2503.22040v2)
- Mason, C., Chen, H. & Evans, D. (2025). AI adoption and firm demand for workers and skills: New insights from Australia. *Australian Journal of Labour Economics*, 28(1), 1–24. [Full text](https://ajle.org/index.php/ajle_home/article/download/303/225/400)
- Peters, U. & Chin-Yee, B. (2025). Generalization bias in large language model summarization of scientific research. *Royal Society Open Science*, 12(4), 241776. [Full text](https://pmc.ncbi.nlm.nih.gov/articles/PMC12042776/)
- Vaccaro, M., Almaatouq, A. & Malone, T. (2024). When combinations of humans and AI are useful: A systematic review and meta-analysis. *Nature Human Behaviour*, 8(12). [Full text](https://pmc.ncbi.nlm.nih.gov/articles/PMC11659167/)
- Wang, N. & Henderson, M. J. (2026). Generative AI integration in Australian VET: Regulatory constraints and newly qualified trainers. *International Journal of Training Research*, published online 1 August 2026. [Full text](https://doi.org/10.1080/14480220.2026.2712983)

**Papers that replaced others in Part 1**

- Borland, J. & Coelli, M. (2022). The Australian labour market and the digital economy. Paper for the Australian Bureau of Statistics and Reserve Bank of Australia conference, February 2022. Not peer-reviewed. [Full text](https://www.rba.gov.au/publications/other-confs/abs-and-rba-joint-conferences/2022/pdf/abs-rba-conference-2022-borland-coelli.pdf)
- Dawson, N., Williams, M.-A. & Rizoiu, M.-A. (2021). Skill-driven recommendations for job transition pathways. *PLOS ONE*, 16(8), e0254722. [Full text](https://doi.org/10.1371/journal.pone.0254722)
- Frank, M., Ahn, Y.-Y. & Moro, E. (2025). AI exposure predicts unemployment risk. *PNAS Nexus*, 4(4), pgaf107. [Full text](https://doi.org/10.1093/pnasnexus/pgaf107)
- Septiandri, A. A., Constantinides, M. & Quercia, D. (2024). The potential impact of AI innovations on U.S. occupations. *PNAS Nexus*, 3(9), pgae320. [Article](https://doi.org/10.1093/pnasnexus/pgae320); [author version read](https://arxiv.org/abs/2312.04714v5)
- Tolan, S., Pesole, A., Martínez-Plumed, F., Fernández-Macías, E., Hernández-Orallo, J. & Gómez, E. (2021). Measuring the occupational impact of AI: Tasks, cognitive abilities and AI benchmarks. *Journal of Artificial Intelligence Research*, 71, 191–236.

Part 1 papers reopened: Autor, Levy and Murnane (2003), [full text](https://www.frbsf.org/alm-skillcontent-qje.pdf); Earl and others (2004), [full text](https://users.ssc.wisc.edu/~oliver/SOC924/Articles/EarlEtAl2004_AnnRevSoc_NewspaperData.pdf); Arntz and others (2017), [abstract](https://www.zew.de/PU79247-1).
