# AI WorkWatch methodology

Current version: **2.0 (December 2026)**. It updates the project brief (sections 8, 9, 17, 18 and 22) to meet published research standards. The review behind it is in the project's methodology review document. The coding rules are in [CODEBOOK.md](CODEBOOK.md).

## 1. What the tracker measures

The tracker has two layers. They answer different questions and are never added together.

| Layer | Question | Method | Status |
|---|---|---|---|
| **Documented AI-attributed job cuts** (the counter) | Which Australian employers have said they cut or created jobs because of AI, and how many jobs did they report? | Verified event records from public sources, coded to [CODEBOOK.md](CODEBOOK.md) | Built (v0.2.0) |
| **Exposure gradient monitor** | Are occupations more exposed to AI faring worse than less exposed ones? | Comparison-group design on official data (see section 5) | Planned |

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
- Events with no reported number (counted as events, not jobs).

Dates are effective dates, else announcement dates, never discovery dates. Global figures are never shared out to Australia.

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

- **Inter-coder reliability.** A random share (default 15%) of verified events, and every event of 100+ jobs, is blind second-coded by a different person. Krippendorff's alpha is reported publicly for category, attribution and number. Standard: ≥ 0.800 reliable, ≥ 0.667 tentative.
- **AI accuracy.** The AI draft is compared with the editor's final decision on every reviewed event. Acceptance rate (with a Wilson 95% interval) and alpha are shown on the Quality checks screen. Check them before changing a model or prompt.
- **Coverage bias.** News-derived event counts over-represent large and listed companies and change as sources are added (Earl et al., 2004). A **fixed source panel** (Settings) gives a separately reported figure that is comparable across periods. Change the panel rarely, and version it.
- **Duplicates.** Organisation names are normalised (legal suffixes removed, owner-defined aliases applied) and matched within 180 days.
- **Scale.** The counter is shown beside ABS total employment and annual retrenchments (`data/context.json`), so readers can judge size.
- **Reproducibility.** The counter is snapshotted daily with the method version, and served at `/wp-json/aiww/v1/counter-history`. Every event keeps its full revision history.

## 5. Exposure gradient monitor (next phase)

This follows the Reserve Bank's published approach (RBA Insight 2026-09), then extends it:

1. Map JSA automation and augmentation exposure (ANZSCO) to OSCA using the ABS correspondence. Flag split and merged occupations, and report results with and without them.
2. Group occupations into employment-weighted exposure quintiles.
3. Track employment, hours and unemployment (ABS Labour Force, OSCA back-cast from 2014) and job ads (JSA Internet Vacancy Index), indexed to November 2022, split by age (15–24, 25–34, 35+).
4. Compare like months only, because monthly occupation data are not seasonally adjusted. Mark the 2026 Labour Force modernisation as a possible break.
5. Then estimate an event-study or difference-in-differences model with occupation and month fixed effects, a business-cycle sensitivity control, pre-trend checks and confidence intervals. Use synthetic difference-in-differences if pre-trends differ (Yale Budget Lab method). Pre-register the specification before looking at results.
6. Repeat with a second exposure index (ILO 2025) and report where the two agree.

The data needed is downloadable from the ABS and JSA. This can't be fetched from the build environment used so far, so it needs to run on the production server or be downloaded once by hand.

## 6. Quality framework

The public methodology page is set out under the seven dimensions of the ABS Data Quality Framework: institutional environment, relevance, timeliness, accuracy, coherence, interpretability and accessibility.

Still to do before claiming research standing:

- Publish the verified event dataset and codebook under an open licence, with a versioned DOI (for example Zenodo).
- Pre-register the gradient analysis (Open Science Framework).
- Ask one or two Australian labour economists to review this methodology, and list them and any conflicts of interest.

## 7. Change log

| Version | Date | Change |
|---|---|---|
| 2.0 | December 2026 | Counter renamed to "Documented AI-attributed job cuts". Added attribution source, other stated reasons, six-month follow-up of planned cuts, blind second coding and reliability reporting, fixed source panel, alias-based duplicate matching, daily snapshots, official denominators, research panel and AI extraction guardrails (prompt `extract-v2`). Counting now requires the employer's own attribution; journalist-only links are shown separately. |
| 1.0 | December 2026 | First release (plugin v0.1.0): verified events only, AI primary or contributing, lower bound of ranges, occurred and planned separate. |

## References

- Acemoglu, D., Autor, D., Hazell, J. & Restrepo, P. (2022). Artificial Intelligence and Jobs: Evidence from Online Vacancies. *Journal of Labor Economics*. https://www.nber.org/papers/w28257
- Arntz, M., Gregory, T. & Zierahn, U. (2016). The Risk of Automation for Jobs in OECD Countries. OECD. https://www.oecd.org/en/publications/the-risk-of-automation-for-jobs-in-oecd-countries_5jlz9h56dvq7-en
- Australian Bureau of Statistics (2026). Update on the Labour Force Modernisation and future release plans. https://www.abs.gov.au/articles/update-labour-force-modernisation-and-future-release-plans
- Brynjolfsson, E., Chandar, B. & Chen, R. (2025, updated 2026). Canaries in the Coal Mine? Stanford Digital Economy Lab. https://digitaleconomy.stanford.edu/news/canariesaug26/
- Department of Employment and Workplace Relations (2026). The AI and employment in Australia report. https://www.dewr.gov.au/node/17696
- Earl, J., Martin, A., McCarthy, J. D. & Soule, S. A. (2004). The Use of Newspaper Data in the Study of Collective Action. *Annual Review of Sociology*, 30. https://www.annualreviews.org/doi/abs/10.1146/annurev.soc.30.012703.110603
- Gmyrek, P., Berg, J. et al. (2025). Generative AI and Jobs: A Refined Global Index of Occupational Exposure. ILO Working Paper 140. https://www.ilo.org/publications/generative-ai-and-jobs-refined-global-index-occupational-exposure
- Hayes, A. F. & Krippendorff, K. (2007). Answering the Call for a Standard Reliability Measure for Coding Data. *Communication Methods and Measures*, 1(1). https://doi.org/10.1080/19312450709336664
- Humlum, A. & Vestergaard, E. (2025). Large Language Models, Small Labor Market Effects. NBER w33777. https://www.nber.org/papers/w33777
- Jobs and Skills Australia (2025). Our Gen AI Transition. https://www.jobsandskills.gov.au/studies/generative-artificial-intelligence-capacity-study
- Reserve Bank of Australia (2026). Monitoring Early Effects of AI on the Labour Market. RBA Insight 2026-09. https://rba.gov.au/publications/insights/australian-economy/2026/monitoring-early-effects-of-ai-on-the-labour-market.html
- Yale Budget Lab (2026). What we do and don't know about how AI is affecting the labor market. https://budgetlab.yale.edu/research/what-we-do-and-dont-know-about-how-ai-affecting-labor-market
