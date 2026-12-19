# AI WorkWatch codebook

Version 2.0 (December 2026). This is the rulebook every coder follows: the editor who verifies an event, the blind second coder, and the AI draft. If two trained coders reading the same source would disagree, the rule below is not clear enough. Fix the rule, record the change in [METHODOLOGY.md](METHODOLOGY.md), and bump the method version.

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
| `transformation` | Roles are redesigned or staff redeployed, with no net loss stated. |
| `adoption_unquantified` | AI is adopted and workforce impact is mentioned, but no change is quantified. |
| `restructuring_mixed` | Cuts or changes with several causes where AI is not clearly one of them. |
| `unrelated` | Not about Australian employment. Reject it. |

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
- **The evidence quote** for an employer attribution must be the employer's own words, copied exactly.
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
- **"Up to 400"**: min 400, max 400, precision `approximate`. Because "up to" is a ceiling, the follow-up check corrects the figure to what actually happened.
- **"Hundreds", "dozens"** with no figure: no number, precision `unknown`.
- **FTE versus headcount**: record the figure as given, and say which in the summary.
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

**Trusted news outlets** (for `secondary`): ABC, AFR, Sydney Morning Herald, The Age, Brisbane Times, WAtoday, Canberra Times, The Australian, Reuters, AAP, AP, Bloomberg, Financial Times, BBC, Guardian Australia, SBS, iTnews, InnovationAus, The Conversation. Reports from other outlets are not used as the source of an event; find the original announcement or one of these outlets instead. This list matches the plugin's default "Trusted news outlets" setting.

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
