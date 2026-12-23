"""Builds plugin/ai-workwatch/data/official-titles.json: every job title in the
ABS's index of ANZSCO titles, with the unit group JSA scores it under.

Inputs, all published by the ABS:
- ANZSCO 2022 index of principal titles, alternative titles and specialisations
  https://www.abs.gov.au/statistics/classifications/anzsco-australian-and-new-zealand-standard-classification-occupations/2022
- OSCA index of principal titles, alternative titles and specialisations
  https://www.abs.gov.au/statistics/classifications/osca-occupation-standard-classification-australia/2024-version-1-0/data-downloads
- plugin/ai-workwatch/data/osca.json (from analysis/osca_codes.py), which links OSCA to ANZSCO v1.3

JSA's scores use ANZSCO v1.3. The 2022 update regrouped farm, garden and
forestry work and dropped ICT Trainers, so those titles go back to the v1.3
group (OLD). A title the ABS lists only in OSCA is added when the OSCA
occupation comes from a single v1.3 group. A title that belongs to a group JSA
does not score has an empty code: the tool then says so, and guesses nothing.

Where the ABS separates one title by a note in brackets, such as "Painter" and
"Painter (Visual Arts)", the plain title decides, or the one marked "General".
With neither, the note narrows the job ("Director (Film, Television, Radio or
Stage)"), so the plain title is left out unless the ABS lists it several times:
always in one group ("Registered Nurse"), or in several, when the tool asks.
The bracketed form is kept as its own entry
when it leads somewhere else, or when our own list (role-titles.json, which wins
over this one) reads the plain title differently.

Run: python -I analysis/job_titles.py <anzsco index.xlsx> <osca index.xlsx>
"""
import json
import pathlib
import re
import sys

import openpyxl

ROOT = pathlib.Path(__file__).resolve().parent.parent
DATA = ROOT / "plugin" / "ai-workwatch" / "data"
OLD = {
    "1215": "1212", "1216": "1212", "1217": "1214", "3625": "3622", "3626": "3622", "3627": "3622",
    "8421": "8411", "8422": "8412", "8423": "8415", "8424": "8416", "8431": "8413", "8432": "8414",
    "8433": "8414", "8439": "8419",
}


# Notes that don't narrow the job.
PLAIN = re.compile(r"general|aus|nz|first class|special class|excluding .*", re.I)


def norm(s):
    """The same rule as AIWW_Titles::norm()."""
    s = s.lower().replace("&", " and ").replace("+", " and ").replace("/", " ")
    s = re.sub(r"\([^)]*\)", " ", s)
    return " ".join(re.sub(r"[^a-z0-9 ]+", " ", s).split())


def full(s):
    return norm(s.replace("(", " ").replace(")", " "))


def index(path, sheet):
    """(title, six-digit code) pairs."""
    out = []
    for r in openpyxl.load_workbook(path, read_only=True)[sheet].iter_rows(values_only=True):
        cells = [str(c).strip() for c in r if c is not None]
        if len(cells) >= 2 and re.fullmatch(r"\d{6}", cells[0]):
            out.append((cells[1], cells[0]))
    return out


def main(anzsco, osca):
    scored = {o["code"] for o in json.loads((ROOT / "data" / "occupations.json").read_text("utf-8"))["occupations"]}
    links = {}
    for group, codes in json.loads((DATA / "osca.json").read_text("utf-8"))["map"].items():
        for c in codes:
            links.setdefault(str(c), []).append(group)
    new = index(osca, "Table 1")
    v13 = {full(t): links.get(c, []) for t, c in new}

    def group(title, code):
        g = code[:4]
        if g in scored:
            return g
        via = v13.get(full(title), [])
        if len(via) == 1 and via[0] in scored:
            return via[0]
        return OLD.get(g, "")

    rows = [(t, group(t, c)) for t, c in index(anzsco, "Table 1")]
    have = {norm(t) for t, _ in rows} | {full(t) for t, _ in rows}
    rows += [(t, links[c][0]) for t, c in new
             if len(links.get(c, [])) == 1 and links[c][0] in scored and norm(t) not in have and full(t) not in have]

    ours = json.loads((DATA / "role-titles.json").read_text("utf-8"))
    ours = {**ours["titles"], **ours.get("ask", {})}
    plain, noted = {}, {}
    for t, g in rows:
        notes = re.findall(r"\(([^()]*)\)", t)
        (noted if notes and not all(PLAIN.fullmatch(x) for x in notes) else plain).setdefault(norm(t), []).append((t, g))
    titles = {}
    for k in sorted(set(plain) | set(noted)):
        if " nec" in " " + k or not k:
            continue
        groups = sorted({g for _, g in plain.get(k) or noted[k]})
        known = [g for g in groups if g]
        if k in plain or len(known) > 1 or len(noted[k]) > 2:
            titles[k] = known if len(known) > 1 else (known or [""])[0]
        for t, g in noted.get(k, []):
            if titles.get(k) != g or ours.get(k, g) != g:
                titles[full(t)] = g
    data = {
        "source": "Australian Bureau of Statistics: ANZSCO 2022 Australian Update and OSCA 2024 v1.0, indexes of principal titles, alternative titles and specialisations (CC BY 4.0). Built by analysis/job_titles.py.",
        "source_url": "https://www.abs.gov.au/statistics/classifications/anzsco-australian-and-new-zealand-standard-classification-occupations/2022",
        "notes": "titles: official job title to the ANZSCO v1.3 unit group JSA scores; a list where the ABS puts the same title in several groups; empty where JSA has no score.",
        "titles": dict(sorted(titles.items())),
    }
    (DATA / "official-titles.json").write_text(json.dumps(data, ensure_ascii=False, indent=0) + "\n", "utf-8")
    print(len(titles), "titles;", sum(isinstance(v, list) for v in titles.values()), "in several groups;",
          sum(v == "" for v in titles.values()), "without a JSA score")


if __name__ == "__main__":
    main(*sys.argv[1:3])
