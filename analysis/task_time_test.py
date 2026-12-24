"""Do O*NET task frequencies give better starting times than an equal split?

O*NET records how OFTEN a task is done, never how long it takes. Before any share of
working time goes into WorkWatch Pro, this compares three starting points with
published studies that measured or surveyed how people in seven occupations spend
their time.

  equal      every task the same (what the planner does now)
  frequency  implied yearly frequency, as the Australian Skills Classification did
  soft       the mean frequency category, 1 to 7

Fixed before the first run: task-to-category links below, and the rule that a scheme
replaces the equal split only if it cuts the average error by at least 20% and is
closer in at least 5 of the 7 occupations. The links were written by Claude, who had
already seen the frequencies, and no person has checked them.

Error is half the sum of absolute differences between estimated and published shares:
0 is a perfect match, 100 is none. Breaks, travel and anything with no matching O*NET
task are left out and the rest rescaled to 100.

Run: python -I analysis/task_time_test.py <O*NET 31.1 task_ratings.csv> <out.json>
"""
import collections
import csv
import json
import sys

YEARLY = [1, 4, 24, 104, 260, 780, 2080]  # Categories 1 to 7, assuming 260 eight-hour days.

STUDIES = {
    "Registered nurses": {
        "code": "29-1141.00", "source": "Westbrook and others 2011, Australian hospital, observed (mean of years 1 and 3)",
        "url": "https://pmc.ncbi.nlm.nih.gov/articles/PMC3238335/",
        "shares": {"direct": 22.6, "indirect": 14.55, "medication": 19.95, "documents": 8.5, "communication": 21.6, "ward": 3.25, "supervision": 2.75},
        "tasks": {"direct": [1840, 1845, 1847, 1849, 1850, 1855, 1856, 1857], "indirect": [1842, 1844, 1851, 1863, 1865], "medication": [20413, 1854, 1859],
                  "documents": [1841, 1839], "communication": [1843, 1852, 1860, 1864], "ward": [1861], "supervision": [1846, 1848, 1862]}},
    "Hospital doctors": {
        "code": "29-1216.00", "source": "Westbrook and others 2008, Australian hospital, observed",
        "url": "https://www.mja.com.au/journal/2008/188/9/all-days-work-observational-study-quantify-how-and-whom-doctors-hospital-wards",
        "shares": {"direct": 15, "indirect": 17, "medication": 7, "documents": 14, "communication": 33, "supervision": 7, "admin": 2},
        "tasks": {"direct": [7785, 7788, 7789, 7790, 7793, 7794, 7800], "indirect": [7786, 7792], "medication": [7787, 7796], "documents": [7791],
                  "communication": [7795, 7797, 7799], "supervision": [7798], "admin": [7801, 7803]}},
    "Aged care workers": {
        "code": "31-1131.00", "source": "Qian and others 2012, two Australian nursing homes, observed (mean of both)",
        "url": "https://pmc.ncbi.nlm.nih.gov/articles/PMC3470967/",
        "shares": {"direct": 30.8, "indirect": 17.55, "documents": 3.2},
        "tasks": {"direct": [19341, 19325, 19331, 19334, 19342, 19328, 19346, 19339, 19333, 19343, 19344, 19332, 19340, 19322, 19329, 19316, 19318],
                  "indirect": [19336, 19330, 19320, 19335, 19321, 19319, 19337, 19338, 19348], "documents": [19324, 19327]}},
    "Early childhood educators": {
        "code": "39-9011.00", "source": "Wong and others 2019, Australian centres, time-use diaries",
        "url": "https://e-space.mmu.ac.uk/625762/",
        "shares": {"teaching": 13.58, "with children": 17.45, "routine care": 25.73, "emotional": 3.87, "families": 5.25, "room": 16.84, "planning": 3.24, "admin": 3.11},
        "tasks": {"teaching": [2339, 2347], "with children": [18756, 2336, 2334, 18762], "routine care": [2346, 2338, 18758, 18760, 2344, 2349], "emotional": [2331],
                  "families": [18757, 2335], "room": [2333, 2342, 2348], "planning": [2337, 18759], "admin": [18761, 18764]}},
    "Software developers": {
        "code": "15-1252.00", "source": "Meyer and others 2017, four companies, computer monitoring",
        "url": "https://thomas-zimmermann.com/publications/files/meyer-tse-2018.pdf",
        "shares": {"code": 23.4, "communication": 24.4, "planning": 4.8, "documents": 6.6},
        "tasks": {"code": [21670, 21667, 21669], "communication": [21664, 21665, 21663, 21678, 21677, 21679], "planning": [21662, 21661, 21668, 21672], "documents": [21673]}},
    "Community pharmacists": {
        "code": "29-1051.00", "source": "Cavaye and others 2018, three Sydney pharmacies, observed",
        "url": "https://munin.uit.no/handle/10037/13665",
        "shares": {"management": 24.2, "counselling": 23.9, "dispensing": 23.9, "communication": 10.7, "compounding": 3.7, "indirect": 2.4, "education": 2.1},
        "tasks": {"management": [1812, 1820, 1811, 1822, 20406, 20405], "counselling": [1809, 1813, 1818, 1814, 20404], "dispensing": [1808, 1816, 1824],
                  "communication": [1815], "compounding": [1819, 1821], "indirect": [1810], "education": [1825, 1826]}},
    "Secondary teachers": {
        "code": "25-2031.00", "source": "OECD TALIS 2018, Australia, survey hours as reported by Education Today",
        "url": "https://www.educationtoday.com.au/news-detail/Teacher-Workload-in--4615",
        "shares": {"teaching": 19.9, "planning and marking": 15.9, "admin": 6.5},
        "tasks": {"teaching": [6650, 6640, 6639, 6649, 6654, 6652, 6659, 6665, 6647, 6648, 6670],
                  "planning and marking": [6643, 6642, 6641, 6644, 6657, 6646, 6661, 6662, 6653, 6658], "admin": [6645, 6663, 6664, 6669, 6668, 6666]}},
}


def scale(d):
    s = sum(d.values())
    return {k: 100 * v / s for k, v in d.items()}


def main(path, out):
    cats = collections.defaultdict(dict)
    with open(path, newline="") as f:
        for r in csv.DictReader(f):
            if r["Scale ID"] == "FT":
                cats[(r["O*NET-SOC Code"], int(r["Task ID"]))][int(r["Category"])] = float(r["Data Value"])

    def weight(key, scheme):
        c = cats[key]  # A missing task is a mistake in the links, so let it fail.
        if scheme == "equal":
            return 1
        return sum(v * (YEARLY[k - 1] if scheme == "frequency" else k) for k, v in c.items()) / sum(c.values())

    res, schemes = {}, ("equal", "frequency", "soft")
    for name, s in STUDIES.items():
        real = scale(s["shares"])
        res[name] = {"published": real, "source": s["source"], "url": s["url"]}
        for sc in schemes:
            est = scale({k: sum(weight((s["code"], t), sc) for t in ts) for k, ts in s["tasks"].items()})
            res[name][sc] = {"shares": est, "error": sum(abs(est[k] - real[k]) for k in real) / 2}
    mean = {sc: sum(r[sc]["error"] for r in res.values()) / len(res) for sc in schemes}
    verdict = {sc: {"cut": 1 - mean[sc] / mean["equal"], "closer": sum(r[sc]["error"] < r["equal"]["error"] for r in res.values())} for sc in schemes[1:]}
    for v in verdict.values():
        v["passes"] = v["cut"] >= 0.2 and v["closer"] >= 5
    json.dump({"mean_error": mean, "verdict": verdict, "occupations": res}, open(out, "w"), indent=1, default=lambda x: round(x, 4))
    for n, r in res.items():
        print(f"{n:28}" + "".join(f"{sc} {r[sc]['error']:5.1f}  " for sc in schemes))
    print(mean, verdict, sep="\n")


if __name__ == "__main__":
    main(sys.argv[1], sys.argv[2])
