# Back-test: how the method would have read in hindsight

**Run 21 December 2026** with `python -I analysis/backtest.py` (999 bootstrap draws, seed 20261220; 500 shuffles). Every number is in [`analysis/results/backtest-v1.json`](../analysis/results/backtest-v1.json).

This is a brief check on the method in [PREREGISTRATION.md](PREREGISTRATION.md), done after the tests were run. It is not part of the fixed test plan and it changes no verdict. The method was not developed on this history; the question is only how it would have behaved if it had been running all along.

Generative AI reached the labour market at scale only from ChatGPT's release on 30 November 2022, so the real break stays at 2022 Q4. Earlier years are used only as a control: there was no generative AI to find in them, so the method should find nothing there.

## 1. Replay since ChatGPT's release on 30 November 2022

The method run at each half-year, using only the quarters up to that point. Effects are per standard deviation of automation exposure, against each occupation's own 2014–2019 path.

| Data to | H1 employment | H4 job ads | H5 hours per worker | S1 JSA losers minus gainers |
|---|---|---|---|---|
| 2023 Q2 | −3.7% (−9.8 to +2.4) | −5.3% (−14.3 to +3.7) | +0.2% (−1.6 to +2.0) | −5.2% (−14.4 to +4.1) |
| 2023 Q4 | −3.0% (−8.6 to +2.6) | −7.8% (−17.5 to +2.0) | +0.3% (−1.3 to +1.9) | −2.4% (−11.3 to +6.4) |
| 2024 Q2 | −2.8% (−8.1 to +2.4) | −8.1% (−18.1 to +1.8) | +0.6% (−0.9 to +2.1) | 0.0% (−7.9 to +7.9) |
| 2024 Q4 | −3.1% (−8.2 to +2.1) | −8.3% (−18.8 to +2.2) | +0.7% (−0.6 to +2.0) | +0.8% (−6.7 to +8.4) |
| 2025 Q2 | −3.5% (−8.5 to +1.5) | −7.7% (−18.6 to +3.2) | +0.8% (−0.5 to +2.0) | +0.8% (−6.8 to +8.3) |
| 2025 Q4 | −3.6% (−8.5 to +1.3) | −7.6% (−18.9 to +3.6) | +0.7% (−0.5 to +1.9) | +1.4% (−6.2 to +9.0) |
| 2026 Q1 | −3.7% (−8.4 to +1.0) | −7.5% (−18.9 to +3.9) | +0.7% (−0.5 to +1.8) | +1.7% (−5.9 to +9.3) |
| 2026 Q4 | (no unit-group data after 2026 Q1) | −7.3% (−19.0 to +4.3) | | |

Every cell is **Inconclusive**. The 2026 Q1 row matches the published results, which confirms the replay uses the same model.

- The method would never have claimed an AI effect at any point since ChatGPT's release on 30 November 2022. It did not overclaim.
- H1, H4 and H5 settled within about a year and then barely moved. The intervals narrowed only slowly, because the noise is in the occupation cells, not in the number of quarters.
- S1 is the warning: after six months, JSA's expected "losers" looked 5% behind its "gainers"; a year later the gap had gone and then reversed. A reading from the first year after a break should not be published as a finding.

## 2. Placebo: fake AI arrival dates before AI existed

A placebo date (also called a fake break) is a made-up start date for AI, set in years with no generative AI. The same model is run on real data as if AI had arrived then. It should find nothing, so any gap it does find shows how far the figures move for other reasons. Nothing about the job ads or employment data is made up. Job ads use a four-year trend window ending two years before the fake break and three years after it (the IVI starts in 2006). Employment uses the H6 design (trend 2014–2016, data to 2019 Q4).

| Fake break | Outcome | Estimate (95% interval) | Verdict |
|---|---|---|---|
| 2012 Q4 | Job ads | +10.7% (+4.4 to +17.1) | Inconclusive, but the interval excludes zero |
| 2013 Q4 | Job ads | +0.1% (−9.6 to +9.8) | Inconclusive |
| 2014 Q4 | Job ads | −6.7% (−17.9 to +4.6) | Inconclusive |
| 2015 Q4 | Job ads | −13.3% (−23.1 to −3.5) | **Supported: a false alarm** |
| 2016 Q4 | Job ads | −9.6% (−30.2 to +11.0) | Inconclusive |
| 2017 Q4 | Employment | +2.1% (−0.9 to +5.0) | Inconclusive |
| 2018 Q2 | Employment | +2.1% (−1.1 to +5.2) | Inconclusive |
| 2018 Q4 (H6) | Employment | +2.7% (−0.8 to +6.2) | Inconclusive |
| 2019 Q2 | Employment | +2.1% (−1.3 to +5.4) | Inconclusive |

- Two of nine fake dates gave an interval that excludes zero, against about 0.5 expected by chance. One, job ads at 2015 Q4, would have been called **Supported**: a "fall" of 13% per SD with no AI anywhere, almost twice the real estimate since ChatGPT's release on 30 November 2022.
- Before AI, job-ad gaps between exposed and unexposed occupations swung from −13% to +11% within a few years. The real −7.3% sits inside that range. So **job ads cannot yet tell AI apart from the ordinary swings in hiring demand**.
- The employment placebos all lean the same way, about +2%: even without AI, more exposed occupations drifted a little above their own trend in 2017–2019. That is the same caveat as H6 in the published results. If that drift reversed later for reasons unrelated to AI, part of H1's −3.7% could be the reversal.
- Because the fake breaks overlap in their data, these nine runs are not independent tests; read them as a pattern, not a false-alarm rate.

## 3. Shuffled exposure

The real post-2022 data, but each occupation given the exposure score of another occupation in its major group, at random, 500 times.

| Outcome | Real estimate | 95% of shuffled estimates | Shuffles at least as large |
|---|---|---|---|
| Employment (H1) | −3.7% | −4.7% to +5.2% | 14% |
| Job ads (H4) | −7.3% | −10.0% to +10.0% | 14% |

Scores that mean nothing give an "effect" as large as the real one about one time in seven. That agrees with the bootstrap (H1 p = 0.13, H4 p = 0.19): the real estimates lean the expected way but are not unusual.

## What it says about the method

1. **It is honest.** At no point since ChatGPT's release on 30 November 2022 would it have claimed an AI effect, and its central estimates were stable from about a year in.
2. **It cannot yet see an effect of the size the research expects.** The noise found here matches the power check in PREREGISTRATION.md section 7: a 1 to 2% effect per SD would be missed most of the time.
3. **Job ads are the weak point.** Pre-AI swings in job ads are as large as the post-AI gap, and the bootstrap's 5% false-alarm rate does not hold for them on real pre-AI data (1 false Supported and 2 significant intervals in 5 fake dates).
4. **Early readings mislead.** S1 reversed sign within 18 months.

Adopted on 21 December 2026 as rules for every test from now on ([PREREGISTRATION.md section 11](PREREGISTRATION.md#11-rules-added-after-the-back-test-21-december-2026)): report every job-ad estimate against the placebo spread above as well as the bootstrap interval, and call it Supported only if it lies outside that spread; add the shuffled-exposure p-value beside the bootstrap one; and publish no verdict on less than two years of post-break data. They are not applied retrospectively, and they would change no current verdict. A short summary is on the site's Research page (`backtest` in `data/hypotheses.json`).

## Limits

- The data are today's revised releases, not the versions published at each date.
- The JSA exposure scores were published in 2025, so the replay shows what this method would have said with today's scores, not what anyone could have run in 2023.
- The pre-AI years used as placebos contain their own shocks, such as the end of the mining investment boom, which is the point: they show how large non-AI movements are.
- The longer unemployment-rate series for the job-ad placebos (from 2004) is the same ABS series as the main file (LF, M13.3.1599.20.AUS.M), downloaded 21 December 2026 into `data/history/abs_unemployment_rate_2004.csv`; it matches the main file to four decimal places where they overlap.
