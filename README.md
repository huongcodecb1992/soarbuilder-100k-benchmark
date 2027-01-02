# SoarBuilder 100k-Post Open-Source SQL Benchmark

Reproducible side-by-side benchmark comparing standard WordPress `wp_postmeta` EAV joins against **SoarBuilder's** typed InnoDB index tables (`soar_idx_num`, `soar_idx_str`, `soar_idx_date`) at **100,000+ posts**.

- **Website:** [https://soarbuilder.com](https://soarbuilder.com)
- **Live Sandbox:** [https://demo.soarbuilder.com](https://demo.soarbuilder.com)
- **80-Second Video Walkthrough:** [https://youtu.be/dq7fd83yrjo](https://youtu.be/dq7fd83yrjo)

## Why This Exists

Most WordPress performance claims show single-number screenshots without letting engineers reproduce the test. These two standalone CLI scripts seed **identical structured data** into BOTH `wp_postmeta` and SoarBuilder's dedicated InnoDB tables (using a separate `soar_bench_listing` post type so your real content is never touched), run **5 identical query workloads**, and print MySQL `EXPLAIN` flags (`Using filesort`, `Using temporary`) alongside `p50` latency.

## Prerequisites

- WordPress 6.5+ with **SoarBuilder** activated (creates the `{prefix}soar_*` InnoDB tables).
- PHP 7.4+ CLI with `mysqli`.
- MySQL 8.0+ or MariaDB 10.6+.

## Run the Benchmark

```bash
# 1. Seed 100,000 identical listings into both wp_postmeta and SoarBuilder tables
php seed-100k.php --count=100000 --batch=1000 --wp-config=/path/to/wp-config.php

# 2. Run 5 fair side-by-side queries (1 warmup + 5 timed runs each)
php benchmark-query.php --runs=5 --warmup=1 --wp-config=/path/to/wp-config.php

# 3. Clean up all benchmark rows cleanly when finished
php seed-100k.php --cleanup --wp-config=/path/to/wp-config.php
```

> Tip: For a quick sanity check before seeding 100k rows, test with `--count=500 --batch=250`.

## Real Measured Results (100,000 Posts, Unedited)

- **CPU / RAM:** Intel Core Ultra 9 288V · 31.6 GB RAM (local Windows Laragon)
- **MySQL Version:** `8.4.3` | **`innodb_buffer_pool_size`:** `128 MB`
- **PHP:** `8.6.1` | **Warmup:** 1 | **Runs:** 5 | **Date (UTC):** `2026-12-31 03:31:37`
- **Dataset Size:** `100,000` published `soar_bench_listing` posts (`500,000` `wp_postmeta` rows vs **`0` SoarBuilder rows in `wp_postmeta`**).

| Query Workload | `wp_postmeta` p50 (ms) | `wp_postmeta` EXPLAIN | SoarBuilder p50 (ms) | SoarBuilder EXPLAIN | Speedup |
|---|---:|---|---:|---|---:|
| Q1: 3-filter range + region + status (`LIMIT 24`) | 12.76 | Clean | **2.52** | Clean | **5.1x** |
| Q2: 3-filter + numeric `ORDER BY price ASC` (`LIMIT 24`) | 606.26 | `filesort, temp` | **128.46** | `filesort, temp` | **4.7x** |
| Q3: Date range + price range + `ORDER BY listed_at DESC` | 294.93 | `filesort` | **1.43** | **Clean** | **205.9x** |
| Q4: Multi-value `IN (region)` + `bedrooms >= 3` + sort | 1,170.18 | `filesort, temp` | **2.14** | **Clean** | **547.4x** |
| Q5: Pagination (`prev_next LIMIT 25` vs `SQL_CALC_FOUND_ROWS`) | 232.69 | `filesort, temp` | **111.86** | `filesort, temp` | **2.1x** |

*Re-run the commands above on your own hardware/VPS to verify independently.*

## What the 5 Queries Measure

1. **Q1:** 3-filter range + region + status (`price BETWEEN 100 AND 500`, `region = 'eu'`, `status = 'active'`, `LIMIT 24`).
2. **Q2:** Same 3 filters + numeric `ORDER BY price ASC, p.ID DESC`.
3. **Q3:** Date range (`listed_at >= '2026-01-01'`) + numeric range (`price BETWEEN 200 AND 800`) + `ORDER BY listed_at DESC`.
4. **Q4:** Multi-value `IN ('eu', 'vn')` + numeric `bedrooms >= 3` + `ORDER BY price ASC`.
5. **Q5:** Pagination (`LIMIT 25` `prev_next` vs legacy `SQL_CALC_FOUND_ROWS`).
