"""Builds plugin/ai-workwatch/data/role-skills.json: skills and software for each
ANZSCO v1.3 unit group, from the O*NET 31.1 Database (US Department of Labor,
CC BY 4.0, https://www.onetcenter.org/database.html).

onet_links.csv links each group to one or more O*NET jobs. Claude chose the links;
no person has checked them. fit is "close", "part" (the group mixes jobs, or O*NET has
only a near match) or "none" (too mixed to link). Where a group has several jobs their
ratings are averaged with equal weight.

core      the five skills with the highest importance rating (1 to 5)
standout  up to three more, rated at least 3 ("important") and at least 0.3 above the
          average linked group, so what sets the job apart is not lost behind skills
          every job needs
software  up to six products O*NET marks as in demand in US job ads for the linked jobs

Run: python -I analysis/role_skills.py <dir with O*NET CSV files> <official-titles.json> <out.json> <check.json>
"""
import collections
import csv
import itertools
import json
import os
import statistics
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
# Plain names and meanings, reworded from O*NET's own definitions.
SKILLS = {
    "2.A.1.a": ("Reading and understanding", "Understanding written work documents"),
    "2.A.1.b": ("Listening", "Giving full attention, and asking the right questions"),
    "2.A.1.c": ("Writing", "Writing clearly for the person who will read it"),
    "2.A.1.d": ("Speaking", "Explaining things clearly to other people"),
    "2.A.1.e": ("Maths", "Using maths to solve problems"),
    "2.A.1.f": ("Science", "Using scientific rules and methods to solve problems"),
    "2.A.2.a": ("Critical thinking", "Weighing up the strengths and weaknesses of ideas and options"),
    "2.A.2.b": ("Learning as you go", "Working out what new information means for the job"),
    "2.A.2.c": ("Choosing ways to teach or learn", "Picking the right method for learning or teaching something new"),
    "2.A.2.d": ("Checking performance", "Checking how you, other people or the organisation are going, and fixing problems"),
    "2.B.1.a": ("Reading people", "Noticing how others react and understanding why"),
    "2.B.1.b": ("Working in with others", "Adjusting what you do to fit what others are doing"),
    "2.B.1.c": ("Persuading", "Bringing others around to a different view"),
    "2.B.1.d": ("Negotiating", "Settling differences between people"),
    "2.B.1.e": ("Teaching others", "Showing other people how to do something"),
    "2.B.1.f": ("Helping people", "Looking for ways to help"),
    "2.B.2.i": ("Solving complex problems", "Working through hard problems and choosing a solution"),
    "2.B.3.a": ("Working out requirements", "Working out what people need from a product or design"),
    "2.B.3.b": ("Designing technology", "Making or adapting equipment and technology to suit users"),
    "2.B.3.c": ("Choosing equipment", "Working out which tools and equipment a job needs"),
    "2.B.3.d": ("Installing", "Installing equipment, machines, wiring or programs"),
    "2.B.3.e": ("Programming", "Writing computer programs"),
    "2.B.3.g": ("Watching gauges and equipment", "Making sure a machine is working properly"),
    "2.B.3.h": ("Operating equipment", "Controlling equipment or systems"),
    "2.B.3.j": ("Maintaining equipment", "Doing routine maintenance and knowing when it is due"),
    "2.B.3.k": ("Finding faults", "Working out what is causing a fault"),
    "2.B.3.l": ("Repairing", "Fixing machines or systems"),
    "2.B.3.m": ("Checking quality", "Testing and inspecting products, services or processes"),
    "2.B.4.e": ("Judgement and decisions", "Weighing up costs and benefits to choose what to do"),
    "2.B.4.g": ("Understanding systems", "Working out how a system should work and what changes would do"),
    "2.B.4.h": ("Improving systems", "Measuring how a system performs and how to improve it"),
    "2.B.5.a": ("Managing time", "Managing your own time and other people's"),
    "2.B.5.b": ("Managing money", "Working out how money will be spent, and accounting for it"),
    "2.B.5.c": ("Managing equipment and supplies", "Getting what the work needs and seeing it is used well"),
    "2.B.5.d": ("Managing people", "Motivating and developing people, and choosing the right person for the job"),
}
IDS = list(SKILLS)


def full(c):
    return c if "." in c else c + ".00"


def rows(d, name):
    with open(os.path.join(d, name), newline="") as f:
        yield from csv.DictReader(f)


def pick(imp, avg):
    order = sorted(imp, key=lambda k: (-imp[k], k))
    core = order[:5]
    more = sorted((k for k in order[5:] if imp[k] >= 3 and imp[k] - avg[k] >= 0.3), key=lambda k: (avg[k] - imp[k], k))[:3]
    return core, more


def main(src, titles, out, check):
    links = list(csv.DictReader(open(os.path.join(HERE, "onet_links.csv"))))
    imp = collections.defaultdict(dict)
    for name in ("essential_skills.csv", "transferable_skills.csv"):
        for r in rows(src, name):
            if r["Scale ID"] == "IM":
                imp[r["O*NET-SOC Code"]][r["Element ID"]] = float(r["Data Value"])
    title = {r["O*NET-SOC Code"]: r["Title"] for r in rows(src, "occupation_data.csv")}
    soft = collections.defaultdict(dict)
    for r in rows(src, "software_skills.csv"):
        if r["In Demand"] == "Y":
            soft[r["O*NET-SOC Code"]][r["Workplace Example"].removesuffix(" software")] = r["Hot Technology"] == "Y"
    used = collections.Counter(s for v in soft.values() for s in v)

    prof = {}
    for r in links:
        socs = [full(c) for c in r["onet_soc"].split()]
        if (r["fit"] == "none") != (not socs):
            raise SystemExit("fit and links disagree for " + r["anzsco"])
        if socs:  # A job without all 35 ratings is a mistake in the links, so let it fail.
            prof[r["anzsco"]] = {k: statistics.fmean(imp[c][k] for c in socs) for k in IDS}
    avg = {k: statistics.fmean(p[k] for p in prof.values()) for k in IDS}

    occ = {}
    for r in links:
        socs = [full(c) for c in r["onet_soc"].split()]
        if not socs:
            continue
        core, more = pick(prof[r["anzsco"]], avg)
        have = collections.Counter(s for c in socs for s in soft[c])
        # Shared by most of the linked jobs first, then the more specialised product.
        sw = sorted(have, key=lambda s: (-have[s], used[s], s))[:6]
        rated = sum(prof[r["anzsco"]][k] >= 3 for k in core)
        occ[r["anzsco"]] = [r["fit"], [title[c] for c in socs], [IDS.index(k) for k in core], [IDS.index(k) for k in more], sw, rated]
    json.dump({
        "source": "O*NET 31.1 Database, U.S. Department of Labor, Employment and Training Administration (USDOL/ETA)",
        "source_url": "https://www.onetcenter.org/database.html",
        "licence": "CC BY 4.0", "licence_url": "https://creativecommons.org/licenses/by/4.0/",
        "notes": "Built by analysis/role_skills.py, which averages O*NET's ratings across the linked jobs, picks the skills to show and rewords their names. USDOL/ETA has not approved, endorsed or tested these changes. O*NET is a trademark of USDOL/ETA. occ: ANZSCO v1.3 unit group to [fit, linked O*NET jobs, core skills, standout skills, software, how many core skills O*NET rates important (3 of 5 or more)]; skills are positions in the skills list.",
        "skills": [list(SKILLS[k]) for k in IDS], "occ": occ}, open(out, "w"), ensure_ascii=False, separators=(",", ":"))

    # How much rests on the choice of link: use instead the O*NET job whose list of
    # titles shares most of the ABS's official titles for the group.
    def key(s):
        return " ".join(sorted(s.lower().replace("(", " ").replace(")", " ").replace("/", " ").split()))
    named = collections.defaultdict(set)
    for r in rows(src, "job_titles.csv"):
        if len(imp[r["O*NET-SOC Code"]]) == len(IDS):
            named[key(r["Job Title"])].add(r["O*NET-SOC Code"])
            named[key(r["Title"])].add(r["O*NET-SOC Code"])
    votes = collections.defaultdict(collections.Counter)
    for t, g in json.load(open(titles))["titles"].items():
        if isinstance(g, str) and g:
            for c in named.get(key(t), ()):
                votes[g][c] += 1 / len(named[key(t)])
    core = {g: set(pick(p, avg)[0]) for g, p in prof.items()}
    tested, same, overlap, other = 0, 0, [], []
    for g in prof:
        if votes[g]:
            tested += 1
            best = max(votes[g].values())
            top = [c for c, n in votes[g].items() if n == best]
            mine = {c for r in links if r["anzsco"] == g for c in map(full, r["onet_soc"].split())}
            n = len(core[g] & set(pick(imp[sorted(top)[0]], avg)[0]))
            overlap.append(n)
            if mine & set(top):
                same += 1
            else:
                other.append(n)
    res = {
        "groups": len(links), "fit": dict(collections.Counter(r["fit"] for r in links)),
        "with_a_title_in_common": tested, "link_includes_title_match": same,
        "core_skills_shared_with_title_match": statistics.fmean(overlap),
        "core_skills_shared_where_links_differ": statistics.fmean(other),
        "core_skills_shared_by_two_random_groups": statistics.fmean(len(a & b) for a, b in itertools.combinations(core.values(), 2)),
        "fewer_than_two_core_skills_rated_important": sum(o[5] < 2 for o in occ.values()),
        "no_software": sum(not o[4] for o in occ.values()), "no_standout": sum(not o[3] for o in occ.values()),
    }
    json.dump(res, open(check, "w"), indent=1)
    print(json.dumps(res, indent=1))


if __name__ == "__main__":
    main(*sys.argv[1:5])
