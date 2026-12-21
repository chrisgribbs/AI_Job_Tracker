# Occupation classification files

Used by `analysis/osca.py` to carry JSA exposure scores from ANZSCO v1.3 to OSCA 2024 v1.0 unit groups (METHODOLOGY.md section 0, step 8, and section 5).

| File | What it is | Source |
| --- | --- | --- |
| `anzsco13_to_osca2024.csv` | ANZSCO v1.3 to OSCA 2024 v1.0 correspondence, 6-digit occupations; `partial` marks a partial match | ABS, OSCA 2024 v1.0, *OSCA correspondence tables v2.xlsx*, Table 1 (released 6 December 2024), converted with `analysis/osca.py import` and not otherwise changed |
| `osca2024_unit_groups.csv` | OSCA 2024 v1.0 unit groups, titles and skill levels | ABS, *OSCA structure.xlsx*, Table 4 |
| `osca2024_exposure.csv` | JSA automation and augmentation exposure for each OSCA unit group, its type (one-to-one, split, merged), sources, source range and weights | Built by `analysis/osca.py map` |

ABS material © Commonwealth of Australia, CC BY 4.0. Download page: https://www.abs.gov.au/statistics/classifications/osca-occupation-standard-classification-australia/2024-version-1-0/data-downloads

The `weights` column says how employment was shared between classifications. `provisional_equal_shares` assumes equal shares, because the ABS correspondence does not give proportions. Replace it with `tablebuilder_dual_coded` (`analysis/osca.py map --crosstab <csv>`) before running any test on OSCA data.
