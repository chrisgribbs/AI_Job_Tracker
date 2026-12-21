# AI WorkWatch codebook

Version 2.3 (December 2026). This is the rulebook every coder follows: the editor who verifies an event, the blind second coder, and the AI draft. If two trained coders reading the same source would disagree, the rule below is not clear enough. Fix the rule, record the change in [METHODOLOGY.md](METHODOLOGY.md), and bump the method version.

## 1. What counts as one event

- **One event = one decision by one organisation**, however many outlets report it. Syndicated and follow-up stories are extra sources for the same event, not new events.
- A later announcement that **revises** the figures of the same programme is the same event: edit it, giving a reason. History is kept.
- A **new phase** of a programme with its own decision, date and number is a new event. Link the earlier one in the summary.
- If unsure, treat it as the same event and leave a note. Double counting is the worse error.

## 2. Category

Pick the first that applies.

| Category | Use when |
|---|---|
| `jobs_eliminated` | Roles have been cut (redundancies made, positions removed). |
| `reductions_announced` | Cuts are announced but have not happened yet. Also set *Occurred or planned* to `planned`. |
| `jobs_created` | New roles have been created or committed with a number. |
| `recruitment_expansion` | Hiring is increased, without a fixed number of new jobs. |
| `recruitment_slowdown` | Hiring is paused or reduced, with no cuts to current staff. |
| `transformation` | Named roles or teams are redesigned or staff redeployed, with no net loss stated. |
| `work_redesign` | An employer announces an organisation-wide program to redesign work or reskill staff for AI (for example a reskilling fund, or Chief AI Officer roles given to existing staff), with no number of jobs created or cut. Logged because employers name AI here far more often than in redundancy announcements; never counted. |
| `adoption_unquantified` | AI is adopted and workforce impact is mentioned, but no change is quantified. |
| `restructuring_mixed` | Cuts or changes with several causes, where someone mentions AI but it is not clearly one of the reasons. |
| `reductions_not_ai` | A redundancy round where no one links the cuts to AI. Logged for comparison (section 2a); never counted. Set attribution and AI role to `unconfirmed`. |
| `unrelated` | Not about Australian employment. Reject it. |

## 2a. Comparison rounds

To report what share of redundancy rounds cite AI, the tracker logs every reported Australian redundancy round, not only AI-linked ones.

- **Include** any round of job cuts by a named employer with Australian staff, reported by an allowed source (section 9), from 1 January 2025. Include it whether or not a number is given.
- **One round = one decision**, as in section 1. A later phase with its own decision is a new round.
- **Code** it as `reductions_not_ai` if no one links it to AI. If anyone does (the employer, a union or a reporter), use the usual categories and attribution instead.
- Store an Australian figure only if the source gives one. A group or global figure goes in `global_jobs`.
- Search for comparison rounds in the same way and in the same sources as AI-linked events, so the share is not skewed by looking harder for one kind.

## 3. Who links the change to AI (`attribution`)

This is the most important field. The headline counts only the first two values.

| Value | Rule | Example wording |
|---|---|---|
| `employer_stated` | The organisation itself (media release, ASX filing, spokesperson, executive, internal memo quoted directly) says AI or automation is **the** reason. | "These roles are no longer needed because AI now handles these enquiries." |
| `employer_mentioned` | The organisation names AI **among** other reasons. | "Cost pressures, weaker demand and our investment in AI mean…" |
| `reported_inference` | Only a journalist, union, analyst or former employee makes the link. The employer does not. | "The cuts come as the bank rolls out AI tools." |
| `unconfirmed` | Nobody makes the link clearly. | |

Rules:

- **Proximity is not attribution.** A story that mentions AI near a layoff, without the employer making the link, is `reported_inference` at most.
- **A union's or employee's claim** is `reported_inference`, even when it is credible. Record it; do not count it.
- **The evidence quote** for an employer attribution must be the employer's own words, copied exactly, and **must itself name AI, artificial intelligence or automation**. A quote about cost, technology in general or "the way we work" does not qualify, even if the article is about AI. (CI rejects an employer-attributed reduction whose quote names none of these.)
- **A reporter's paraphrase is not the employer's words.** "The company said the cuts were needed to keep pace with AI", with no direct quote, is `reported_inference`, unless the employer's own release or a direct quote names AI. Upgrade the event when you find one.
- **General remarks do not count.** A statement about AI in the industry or "around the world" is not an attribution of these cuts, unless the same statement ties them together.
- Researchers call it "AI washing" when cuts made for cost or demand reasons are blamed on AI. We cannot test a company's motives. We record who said what, and list every other stated reason.

## 4. AI role (`ai_role`)

How large a part AI plays, **in the attribution source's own words**.

- `primary`: the source says AI is the main reason.
- `contributing`: AI is one of the stated reasons.
- `unconfirmed`: anything else. Forced automatically when attribution is `unconfirmed`.

## 5. Other reasons (`other_reasons`)

List every other reason the source states, in short plain words: cost reduction, weaker demand, restructuring, offshoring, merger, regulation, end of contract. Leave empty only if no other reason is given. The public counter shows how many counted events also gave other reasons.

## 6. Numbers

- **Australian jobs only.** `au_jobs_min` and `au_jobs_max` hold Australian figures that the source states explicitly. A global or company-wide figure goes in `global_jobs`, and is never shared out to Australia by headcount or any other ratio.
- **Ranges** ("between 300 and 400"): min 300, max 400. The counter uses the minimum.
- **"Up to 400"**: min empty, max 400, precision `upper_bound`. "Up to" is a ceiling, not a count, so the event is listed ("up to 400 Australian jobs") but never counted. The follow-up check records what actually happened. *(Changed 21 December 2026; it was min 400, max 400, `approximate`, which let a ceiling into the counted total.)*
- **"Hundreds", "dozens"** with no figure: no number, precision `unknown`.
- **FTE versus headcount**: record the figure as given, and say which in the summary.
- **"More than 1,000"** or "at least 1,000": min 1000, max empty, precision `lower_bound`. The counter may use the floor.
- **Company-wide or multi-country cuts** with no stated Australian share: `global_jobs` holds the figure, the Australian numbers stay empty, and `scope` is `global`. Such an event is listed and never counted, and the Australian share is never estimated from headcount.
- **Never estimate.** If no number is reported, the number stays empty and the event is listed but not counted.

## 7. Dates

- `announcement_date`: **required.** When the organisation first announced it, not when the article was published (unless they are the same day). If no source states the announcement date, use the publication date of the earliest report and say so in the summary ("first reported on …").
- `effective_date`: when the cuts took effect or will take effect, if stated.
- Never use the date we found the report.

- Every event must also have a `source_url` that opens the source. Events without one are not imported and cannot be approved.

## 8. Occurred or planned

- `occurred` only if the source says the cuts or hires **have happened**.
- Everything else is `planned`. Verified planned cuts get a follow-up date six months later. At follow-up, record `proceeded`, `reduced`, `reversed` or `no_information`. If it went ahead, also change the event to `occurred`, using the actual date and figure.

## 9. Source reliability

| Value | Use for |
|---|---|
| `official` | Government, regulator, Fair Work Commission, parliamentary record. |
| `primary` | The organisation's own release, ASX announcement, or on-record statement. |
| `secondary` | Established news outlet reporting the event. |
| `unverified` | Blogs, social media, anonymous claims. Never verify an event on this alone. |

Prefer the most primary source available, and add others in the summary.

**Syndicated copy.** A wire story (Reuters, AAP, AP, Bloomberg) republished by another site counts as the wire service. Name both, for example "Reuters (via TimesLIVE)", and check that the byline or credit shows the wire.

**Specialist trade press.** Information Age (ACS), SmartCompany, Startup Daily, Capital Brief, Mediaweek, B&T, The Nightly and The West Australian may be used as `secondary` when they quote the employer directly, because many smaller cuts are reported nowhere else. Their own framing (headlines, paraphrase) is never an employer attribution.

**Trusted news outlets** (for `secondary`): ABC, AFR, Sydney Morning Herald, The Age, Brisbane Times, WAtoday, Canberra Times, The Australian, Reuters, AAP, AP, Bloomberg, Financial Times, BBC, Guardian Australia, SBS, iTnews, InnovationAus, The Conversation. Reports from other outlets are not used as the source of an event; find the original announcement, one of these outlets, or the specialist trade press below instead. This list matches WorkWatch AI's default "Trusted news outlets" setting, which controls what the AI drafter reads; trade-press events are added by an editor.

**ASX announcements:** the ASX website terms prohibit automated or systematic monitoring and commercial use of Market Announcements without ASX's written consent. Do not scrape or monitor ASX pages. Use the company's own newsroom or investor-relations page, which publishes the same announcement, and rate it `primary`.

A union's release is `primary` for what the union says, but its claim that an employer is cutting jobs because of AI is still `reported_inference` (section 3) unless the employer says so.

## 10. Verification checklist (editor)

Before approving:

1. Open the source and confirm the evidence quote is there, word for word.
2. Confirm the attribution comes from the organisation itself if you choose `employer_stated` or `employer_mentioned`.
3. Confirm the number is Australian.
4. Check the duplicate warning on the event screen.
5. Record every other stated reason.

## 11. Blind second coding

A random share of verified events (default 15%) and every event with 100 or more Australian jobs is coded again by a different person, who sees only the organisation and the source link. Agreement is measured with Krippendorff's alpha on category, attribution and number. The usual standard is alpha ≥ 0.800 for reliable conclusions and ≥ 0.667 for tentative ones (Hayes & Krippendorff, 2007). When coders disagree, they discuss it, correct the event if it is wrong, and clarify this codebook if the rule caused the disagreement.

Alpha is published only once 20 events have been double-coded, with a bootstrap 95% interval. Before that, the methodology page says "not yet measured" and gives the count.

## 12. Recall audit (quarterly)

1. Open each tracker listed in `data/recall_audit.json` and note every Australian event it lists for the quarter.
2. For each one, find it in this tracker. Mark it `in_tracker` (with its `event_key`), `excluded` (looked at and left out under this codebook, with the reason) or `missing`.
3. Add every missing event that meets the codebook, coded from its own sources, not from the other tracker's coding.
4. Update `audit_date`. The methodology page shows recall (in tracker over in tracker plus missing) and lists the misses.
