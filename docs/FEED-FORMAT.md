# Claude feed format

The plugin reads the files below from this repo's `main` branch. Code every event to [CODEBOOK.md](CODEBOOK.md). A missing file is skipped; it is not an error.

## data/events.json

```json
{
  "version": 1,
  "generated": "2026-12-19T08:00:00+10:00",
  "events": [
    {
      "event_key": "examplebank-2026-11-ai-contact-centre",
      "organisation": "Example Bank",
      "title": "Contact-centre roles cut after AI assistant rollout",
      "summary": "One or two plain sentences, supported by the source.",
      "category": "jobs_eliminated",
      "announcement_date": "2026-11-03",
      "effective_date": "2026-12-01",
      "au_jobs_min": 120,
      "au_jobs_max": 120,
      "global_jobs": null,
      "number_precision": "exact",
      "ai_role": "primary",
      "attribution": "employer_stated",
      "other_reasons": ["cost reduction"],
      "change_status": "occurred",
      "scope": "national",
      "industry": "Banking",
      "occupations": ["Contact centre workers"],
      "source_url": "https://…",
      "source_name": "Publisher",
      "source_reliability": "primary",
      "evidence": "Exact quote from the source supporting the number and the AI link.",
      "review_status": "pending"
    }
  ]
}
```

The example above shows the shape only. It is not a real event.

| Field | Values |
|---|---|
| `event_key` | Stable unique id. Keep it the same when revising an event. |
| `category` | `jobs_eliminated`, `reductions_announced`, `jobs_created`, `recruitment_expansion`, `recruitment_slowdown`, `transformation`, `work_redesign`, `adoption_unquantified`, `restructuring_mixed`, `reductions_not_ai` (comparison round, never counted), `unrelated` |
| `number_precision` | `exact`, `approximate`, `upper_bound` ("up to N": `au_jobs_max` only, never counted), `lower_bound` ("more than N": `au_jobs_min` only), `unknown` (with `unknown`, numbers are discarded) |
| `ai_role` | `primary`, `contributing`, `unconfirmed` (only the first two count) |
| `attribution` | Who links it to AI: `employer_stated`, `employer_mentioned` (only these two count), `reported_inference` (journalist, union or analyst only; shown separately), `unconfirmed` |
| `other_reasons` | Every other reason the source states, as a list of short phrases |
| `followup_outcome` | Optional, for planned cuts: `proceeded`, `reduced`, `reversed`, `no_information` |
| `change_status` | `occurred`, `planned` |
| `scope` | `national`, `NSW`, `VIC`, `QLD`, `WA`, `SA`, `TAS`, `ACT`, `NT`, `global` (company-wide or several countries, Australian share not stated; Australian numbers are discarded), or empty |
| `source_reliability` | `official`, `primary`, `secondary`, `unverified` |
| `review_status` | Ignored unless "Trust feed status" is on in Settings |

Required: `event_key`, `organisation`, `title`, `summary`, `announcement_date` and `source_url`. Events without a `source_url` are skipped on import; events without the others are imported but cannot be approved until completed.

Rules: one entry per real-world event (not per article); never estimate a missing number; Australian figures only in `au_jobs_*` (a global figure goes in `global_jobs` and is never shared out); `evidence` must be the source's exact words; when figures are revised, edit the same `event_key` (WordPress keeps the old version and sends it back to review). A correction an editor makes in WordPress is kept until the feed itself changes that event.

## data/signals.json

Strength of the AI link and the AI-washing check, coded to [CODEBOOK.md](CODEBOOK.md) sections 3a and 3b. **When you add or revise a redundancy round in `events.json` that raises AI, add or update its entry here in the same commit.** It is a separate file so that a grade can be corrected without sending an approved event back to review.

```json
{
  "version": 1,
  "updated": "2026-12-24",
  "signals": {
    "examplebank-2026-11-cuts": { "signal": "reported", "linked_by": ["union"], "technology": "ai", "employer_response": "not_confirmed", "note": "Who said what, in one or two sentences." },
    "exampleco-2026-10-cuts": { "washing_signs": ["no_ai_use_described", "work_moved"], "note": "…" }
  }
}
```

Keys are `event_key` values. Use `signal` and its codes when the employer has not linked the cuts to AI, and `washing_signs` when it has. `signal` is `reported`, `possible` or `disputed`; `stated` is set by code and ignored here. `disputed` always goes with `employer_response` `denied`. Unknown codes are dropped. An event with no entry gets the weaker grade its attribution allows. `php tests/signals.php` checks the file.

## data/occupations.json

```json
{
  "source": "Jobs and Skills Australia, Generative AI capacity study",
  "source_url": "https://www.jobsandskills.gov.au/…",
  "updated": "2026-12-19",
  "notes": "",
  "occupations": [
    {
      "slug": "accountants",
      "name": "Accountants",
      "classification": "ANZSCO 2022",
      "code": "2211",
      "group": "Accounting and finance",
      "aliases": ["CPA", "Chartered accountant"],
      "employment": null,
      "employment_period": "",
      "automation_exposure": "",
      "augmentation_exposure": "",
      "notes": ""
    }
  ]
}
```

Exposure values are shown exactly as published. `employment: null` is displayed as "Not available".

## data/briefings.json

```json
{
  "briefings": [
    { "date": "2026-12-19", "title": "…", "body": "Paragraphs (basic HTML allowed).", "sources": ["https://…"] }
  ]
}
```

Newest first. The plugin keeps the latest 60.

## data/research.json

Studies for the "What the research says" panel. Summarise each finding as the study states it, and include its limits.

```json
{
  "updated": "2026-12-19",
  "intro": "One or two sentences on what the research finds overall.",
  "studies": [
    {
      "title": "…", "authors": "…", "published": "November 2026", "country": "Australia",
      "type": "descriptive",
      "data": "…", "method": "…", "finding": "…", "limitations": "…",
      "compare": "How the finding sits with the tracker's own data and tests.",
      "url": "https://…"
    }
  ]
}
```

`type`: `causal` (comparison-group study), `descriptive` (monitoring report), `scenario` (scenario modelling, not a forecast), `exposure` (exposure measure), `adoption` (AI use data), `attribution` (layoff announcements), `foresight` (leader interviews and foresight, such as the Skills Horizon reports; no employment data). `compare` (optional) says in one or two sentences whether the tracker's events and pre-registered tests agree with the finding, naming the hypothesis (H1 to H6) where one applies; it is shown as "How this compares with our data". Entries without a `url` are skipped.

## data/context.json

Official figures shown beside the counter for scale. Update after each ABS release.

```json
{
  "figures": [
    { "id": "employed", "label": "…", "value": 14731100, "period": "November 2026",
      "source": "ABS Labour Force, Australia", "source_url": "https://www.abs.gov.au/…", "note": "" },
    { "id": "retrenched_year", "label": "…", "value": 257900, "period": "the year to February 2026",
      "source": "ABS Job Mobility", "source_url": "https://www.abs.gov.au/…", "note": "" }
  ]
}
```

Recognised ids: `employed`, `retrenched_year`. Entries without a numeric `value` and a `source_url` are skipped.

## data/guidance.json

Career guidance for the Careers section: `intro`, `disclaimer`, `facts` (each `text`, `source`, `date`, `url`), `audiences` (each `id`, `label`, `title`, `summary`, `steps` of `title`, `text`, `links` of `label` and `url`), `questions`, `cautions` and `help` (each `name`, `who`, `what`, `url`). A link may be an https URL or `#section` for a section of the tracker, such as `#occupations`. Facts and help entries without a source link are dropped.

Rules: general information only, never advice about a person's own situation; every figure must come from a linked source, preferably official (Jobs and Skills Australia, ABS, RBA, Your Career); say what a measure does not show (exposure is not job loss; projections exclude AI).

## data/creation.json

Evidence for the New jobs section: `intro`, `why_hard` (list of strings), `signals` (each `label`, `value`, `period`, `text`, `source`, `url`) and `roles` (each `title`, `kind` of `measured`, `announced` or `projected`, `what`, `source`, `url`). Entries without a source link are dropped.

Employer announcements of AI-related hiring do not go here. Add them to `data/events.json` as `jobs_created`, `recruitment_expansion` or `transformation`, coded to the codebook like cuts. The New jobs section lists the verified ones, and counts created jobs only when the employer links them to AI and states an Australian number.

## data/hypotheses.json

Pre-registered hypotheses and forecast questions for the exposure gradient monitor and the multi-model comparison (METHODOLOGY.md sections 5 and 6).

| Field | Meaning |
|---|---|
| `version`, `updated`, `status` | Version of the question set; `status` is `draft` until the specification is registered, then `registered`. |
| `intro`, `method`, `verdict_rules` | Plain-language description shown on the Research page and sent to every model. |
| `findings[]` | The main findings in everyday words: `id`, `title`, `plain[]` (what was found), `meaning` (what it means for a reader) and `detail[]` (the technical figures, shown folded beneath with a glossary). Plugins before 0.47.0 read `leading` instead. |
| `hypotheses[]` | `id` (H1…), `statement`, `test`, `smallest_effect`, and `result`: `null` until the statistical test is run, then `{ "verdict": "supported" \| "rejected" \| "inconclusive", "estimate": "…", "plain": "…", "date": "YYYY-MM-DD" }`. `plain` is the result in everyday words, shown before the technical `estimate`. Results come from code, never from a model. |
| `forecasts[]` | `id` (F1…), `question`, ABS `dataflow` and `key`, `target_period` (`YYYY-MM`), `unit`, and `baseline` with `lo80`, `hi80`, `lo95`, `hi95`, `method` and `computed`. A forecast without a complete 80% baseline range is dropped. |

When a hypothesis result or a forecast's ABS figure arrives, each model's earlier answer is scored in code (Brier score; hit and interval score).

## data/history/

Historical occupation series for trend identification. `manifest.json` lists `datasets` (each with `id`, `dataset` (`employment`, `hours` or `ads`), `file`, `title`, `unit`, `source_url`, `source_file`, `first_period`, `last_period`, `frequency`, `status` (`final` when no further releases are expected) and `status_note`) and `expected` datasets the site owner uploads (with `source_url` and a `file_hint`). Each CSV is long format with the header `code,period,value`: ANZSCO 4-digit code, `YYYY-MM`, value. A CSV is imported again only when its contents change. Committed now: ABS EQ08 employment and hours (quarterly, final) and the JSA Internet Vacancy Index job ads (`jsa_ivi_ads.csv`, monthly 3-month moving average, national rows, converted from the official ANZSCO 4-digit workbook with `AIWW_Trends::parse_ivi_xlsx`).

## data/recall_audit.json

Quarterly check of this tracker against other Australian trackers ([CODEBOOK.md](CODEBOOK.md) section 12). The methodology page shows recall and lists the misses.

```json
{
  "audit_date": "2026-12-20",
  "method": "One or two sentences.",
  "compared_with": [ { "name": "…", "url": "https://…", "checked": "2026-12-20" } ],
  "items": [
    { "organisation": "…", "period": "Nov 2026", "status": "in_tracker", "event_key": "…" },
    { "organisation": "…", "period": "Jul 2026", "status": "missing", "note": "Why it is not in yet." }
  ]
}
```

`status`: `in_tracker`, `excluded` (left out under the codebook; give the reason in `note`) or `missing`. Recall is `in_tracker` over `in_tracker` plus `missing`.
