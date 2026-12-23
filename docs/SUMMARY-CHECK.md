# Checking a sample of the review's summaries

An AI model read the 34 papers in [LITERATURE-REVIEW.md](LITERATURE-REVIEW.md) and wrote the entries. AI summaries can overstate what a study found (paper 34), so a person needs to check some of them against the papers. **No person has done this yet.**

## The sample

Eight of the 34 papers were drawn at random on 23 December 2026, so that nobody could choose the easy ones. To repeat the draw in Python: `random.seed(20261223); sorted(random.sample(range(1, 35), 8))`.

| # | Paper | Where to read it | Checked by, and date | Mistakes found | Serious? |
| --- | --- | --- | --- | --- | --- |
| 4 | Eloundou and others (2024) | [Author version](https://arxiv.org/abs/2303.10130v5) | | | |
| 5 | Septiandri and others (2024), which replaced Casas | [Author version](https://arxiv.org/abs/2312.04714v5) | | | |
| 6 | Autor, Levy and Murnane (2003) | [Full text](https://www.frbsf.org/alm-skillcontent-qje.pdf) | | | |
| 7 | Acemoglu (2025) | [Record](https://ideas.repec.org/a/oup/ecpoli/v40y2025i121p13-58..html) | | | |
| 18 | Rambachan and Roth (2023) | [Record](https://ideas.repec.org/a/oup/restud/v90y2023i5p2555-2591..html) | | | |
| 21 | Mason, Chen and Evans (2025) | [Full text](https://ajle.org/index.php/ajle_home/article/download/303/225/400) | | | |
| 31 | Berntsen and others (2026) | [Full text](https://www.pedocs.de/volltexte/2026/35357/pdf/IJRVET_2026_3_Berntsen_et_al_Vocational_Teachers_as_AI_Pioneers.pdf) | | | |
| 33 | Kim and others (2025) | [Author version](https://arxiv.org/html/2506.07962v1) | | | |

## What to do

1. Read the paper first, then the entry. For papers 1 to 20, use the corrections in "Part 1 read in full" where they differ from Part 1.
2. Check four things: every number; whether the finding is stated more strongly than the authors state it; whether an important limit is missing; and whether "For the project" follows from the paper.
3. Write down each mistake, even a small one. Call it serious if it would change what a reader concludes or what the project does.
4. Record papers with no mistakes too. Do not swap a paper for an easier one. If one cannot be opened, say so and leave the row in.

## What happens next

- Mistakes are corrected in a dated entry, and the count is published here.
- Two or more papers with a serious mistake mean the other 26 need checking by a person as well.
- Eight papers can show that there is a problem. They cannot show that the other 26 are right.
