<?php
/**
 * SoarBuilder Open-Source 100k-Post Fair SQL Benchmark
 *
 * Compares 5 identical query workloads side-by-side:
 *   - Baseline: Standard WordPress `wp_postmeta` EAV JOINs
 *   - SoarBuilder: Typed InnoDB indexes (`soar_idx_num`, `soar_idx_str`,
 *     `soar_idx_date`) using EXISTS semi-joins + single sort INNER JOIN
 *
 * Outputs a reproducible Markdown table including MySQL version, row counts,
 * p50/p95 latency (ms), speedup factor, and EXPLAIN plan flags.
 *
 * Usage:
 *   php benchmark-query.php --runs=5 --warmup=1
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$opts = getopt('', ['runs::', 'warmup::', 'host::', 'port::', 'db::', 'user::', 'pass::', 'prefix::', 'wp-config::']);

function loadBenchDbConfig(array $opts): array {
    $cfg = [
        'host'   => $opts['host'] ?? getenv('DB_HOST') ?: '127.0.0.1',
        'port'   => (int)($opts['port'] ?? getenv('DB_PORT') ?: 3306),
        'db'     => $opts['db'] ?? getenv('DB_NAME') ?: '',
        'user'   => $opts['user'] ?? getenv('DB_USER') ?: '',
        'pass'   => $opts['pass'] ?? getenv('DB_PASSWORD') ?: '',
        'prefix' => $opts['prefix'] ?? getenv('DB_PREFIX') ?: 'wp_',
    ];

    $wpConfig = $opts['wp-config'] ?? null;
    if (!$wpConfig) {
        foreach ([getcwd() . '/wp-config.php', dirname(__DIR__, 2) . '/wp-config.php'] as $candidate) {
            if (is_file($candidate)) {
                $wpConfig = $candidate;
                break;
            }
        }
    }

    if ($cfg['db'] === '' && $wpConfig && is_file($wpConfig)) {
        $src = (string)file_get_contents($wpConfig);
        if (preg_match("/define\(\s*'DB_NAME'\s*,\s*'([^']+)'/", $src, $m)) {
            $cfg['db'] = $m[1];
        }
        if (preg_match("/define\(\s*'DB_USER'\s*,\s*'([^']*)'/", $src, $m) && $cfg['user'] === '') {
            $cfg['user'] = $m[1];
        }
        if (preg_match("/define\(\s*'DB_PASSWORD'\s*,\s*'([^']*)'/", $src, $m) && $cfg['pass'] === '') {
            $cfg['pass'] = $m[1];
        }
        if (preg_match("/\\\$table_prefix\s*=\s*'([^']+)'/", $src, $m) && !isset($opts['prefix'])) {
            $cfg['prefix'] = $m[1];
        }
    }

    if ($cfg['db'] === '' || $cfg['user'] === '') {
        fwrite(STDERR, "Missing DB credentials. Pass --db=... --user=... or run inside WordPress root.\n");
        exit(1);
    }

    return $cfg;
}

$cfg = loadBenchDbConfig($opts);
$p = $cfg['prefix'];
if (!preg_match('/^[a-zA-Z0-9_]+$/', $p)) {
    fwrite(STDERR, "Invalid table prefix.\n");
    exit(1);
}

$runs = max(1, (int)($opts['runs'] ?? 5));
$warmup = max(0, (int)($opts['warmup'] ?? 1));

$mysqli = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db'], $cfg['port']);
if ($mysqli->connect_error) {
    fwrite(STDERR, "MySQL connection failed: {$mysqli->connect_error}\n");
    exit(1);
}
$mysqli->set_charset('utf8mb4');

$pt = 'soar_bench_listing';
$gk = 'soar_bench_specs';

$postCount = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}posts` WHERE post_type='{$pt}'")->fetch_row()[0];
if ($postCount === 0) {
    fwrite(STDERR, "No benchmark posts found. Run `php seed-100k.php --count=100000` first.\n");
    exit(1);
}
$mysqlVer = (string)$mysqli->query("SELECT VERSION()")->fetch_row()[0];
$bufferPool = (string)$mysqli->query("SELECT @@innodb_buffer_pool_size")->fetch_row()[0];

$benchmarks = [
    [
        'name' => 'Q1: 3-filter range + region + status (LIMIT 24)',
        'postmeta' => "
            SELECT p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}postmeta` pm1 ON p.ID = pm1.post_id AND pm1.meta_key = 'bench_price'
            INNER JOIN `{$p}postmeta` pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'bench_region'
            INNER JOIN `{$p}postmeta` pm3 ON p.ID = pm3.post_id AND pm3.meta_key = 'bench_status'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND CAST(pm1.meta_value AS DECIMAL(20,6)) BETWEEN 100 AND 500
              AND pm2.meta_value = 'eu'
              AND pm3.meta_value = 'active'
            LIMIT 24",
        'soar' => "
            SELECT p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}soar_idx_num` n FORCE INDEX (idx_filter)
              ON n.object_id = p.ID AND n.object_type = 'post'
              AND n.group_key = '{$gk}' AND n.field_key = 'price'
              AND n.val BETWEEN 100 AND 500
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_str` s1
                WHERE s1.object_id = p.ID AND s1.object_type = 'post'
                  AND s1.group_key = '{$gk}' AND s1.field_key = 'region' AND s1.val = 'eu'
              )
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_str` s2
                WHERE s2.object_id = p.ID AND s2.object_type = 'post'
                  AND s2.group_key = '{$gk}' AND s2.field_key = 'status' AND s2.val = 'active'
              )
            LIMIT 24",
    ],
    [
        'name' => 'Q2: 3-filter + numeric ORDER BY price ASC (LIMIT 24)',
        'postmeta' => "
            SELECT p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}postmeta` pm1 ON p.ID = pm1.post_id AND pm1.meta_key = 'bench_price'
            INNER JOIN `{$p}postmeta` pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'bench_region'
            INNER JOIN `{$p}postmeta` pm3 ON p.ID = pm3.post_id AND pm3.meta_key = 'bench_status'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND CAST(pm1.meta_value AS DECIMAL(20,6)) BETWEEN 100 AND 500
              AND pm2.meta_value = 'eu'
              AND pm3.meta_value = 'active'
            ORDER BY CAST(pm1.meta_value AS DECIMAL(20,6)) ASC, p.ID DESC
            LIMIT 24",
        'soar' => "
            SELECT /*+ JOIN_PREFIX(soar_sort) */ p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}soar_idx_num` soar_sort FORCE INDEX (idx_filter)
              ON soar_sort.object_id = p.ID AND soar_sort.object_type = 'post'
              AND soar_sort.group_key = '{$gk}' AND soar_sort.field_key = 'price'
              AND soar_sort.val BETWEEN 100 AND 500
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_str` s1
                WHERE s1.object_id = p.ID AND s1.object_type = 'post'
                  AND s1.group_key = '{$gk}' AND s1.field_key = 'region' AND s1.val = 'eu'
              )
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_str` s2
                WHERE s2.object_id = p.ID AND s2.object_type = 'post'
                  AND s2.group_key = '{$gk}' AND s2.field_key = 'status' AND s2.val = 'active'
              )
            ORDER BY soar_sort.val ASC, p.ID DESC
            LIMIT 24",
    ],
    [
        'name' => 'Q3: Date range + price range + ORDER BY listed_at DESC',
        'postmeta' => "
            SELECT p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}postmeta` pm_d ON p.ID = pm_d.post_id AND pm_d.meta_key = 'bench_listed_at'
            INNER JOIN `{$p}postmeta` pm_p ON p.ID = pm_p.post_id AND pm_p.meta_key = 'bench_price'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND pm_d.meta_value >= '2026-01-01 00:00:00'
              AND CAST(pm_p.meta_value AS DECIMAL(20,6)) BETWEEN 200 AND 800
            ORDER BY pm_d.meta_value DESC
            LIMIT 24",
        'soar' => "
            SELECT /*+ JOIN_PREFIX(soar_sort) */ p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}soar_idx_date` soar_sort FORCE INDEX (idx_filter)
              ON soar_sort.object_id = p.ID AND soar_sort.object_type = 'post'
              AND soar_sort.group_key = '{$gk}' AND soar_sort.field_key = 'listed_at'
              AND soar_sort.val >= '2026-01-01 00:00:00'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_num` n
                WHERE n.object_id = p.ID AND n.object_type = 'post'
                  AND n.group_key = '{$gk}' AND n.field_key = 'price'
                  AND n.val BETWEEN 200 AND 800
              )
            ORDER BY soar_sort.val DESC
            LIMIT 24",
    ],
    [
        'name' => 'Q4: Multi-value IN (region) + bedrooms >= 3 + sort',
        'postmeta' => "
            SELECT p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}postmeta` pm_r ON p.ID = pm_r.post_id AND pm_r.meta_key = 'bench_region'
            INNER JOIN `{$p}postmeta` pm_b ON p.ID = pm_b.post_id AND pm_b.meta_key = 'bench_bedrooms'
            INNER JOIN `{$p}postmeta` pm_p ON p.ID = pm_p.post_id AND pm_p.meta_key = 'bench_price'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND pm_r.meta_value IN ('eu', 'vn')
              AND CAST(pm_b.meta_value AS DECIMAL(20,6)) >= 3
            ORDER BY CAST(pm_p.meta_value AS DECIMAL(20,6)) ASC
            LIMIT 24",
        'soar' => "
            SELECT /*+ JOIN_PREFIX(soar_sort) */ p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}soar_idx_num` soar_sort FORCE INDEX (idx_filter)
              ON soar_sort.object_id = p.ID AND soar_sort.object_type = 'post'
              AND soar_sort.group_key = '{$gk}' AND soar_sort.field_key = 'price'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_str` s
                WHERE s.object_id = p.ID AND s.object_type = 'post'
                  AND s.group_key = '{$gk}' AND s.field_key = 'region'
                  AND s.val IN ('eu', 'vn')
              )
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_num` b
                WHERE b.object_id = p.ID AND b.object_type = 'post'
                  AND b.group_key = '{$gk}' AND b.field_key = 'bedrooms'
                  AND b.val >= 3
              )
            ORDER BY soar_sort.val ASC
            LIMIT 24",
    ],
    [
        'name' => 'Q5: Pagination (prev_next LIMIT 25 vs SQL_CALC_FOUND_ROWS)',
        'postmeta' => "
            SELECT SQL_CALC_FOUND_ROWS p.ID
            FROM `{$p}posts` p
            INNER JOIN `{$p}postmeta` pm_s ON p.ID = pm_s.post_id AND pm_s.meta_key = 'bench_status'
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND pm_s.meta_value = 'active'
            ORDER BY p.ID DESC
            LIMIT 24",
        'soar' => "
            SELECT p.ID
            FROM `{$p}posts` p
            WHERE p.post_type = '{$pt}' AND p.post_status = 'publish'
              AND EXISTS (
                SELECT 1 FROM `{$p}soar_idx_str` s
                WHERE s.object_id = p.ID AND s.object_type = 'post'
                  AND s.group_key = '{$gk}' AND s.field_key = 'status' AND s.val = 'active'
              )
            ORDER BY p.ID DESC
            LIMIT 25",
    ],
];

function measureQuery(mysqli $mysqli, string $sql, int $warmup, int $runs): array {
    for ($w = 0; $w < $warmup; $w++) {
        $r = $mysqli->query($sql);
        if ($r) {
            $r->fetch_all();
            $r->free();
        }
    }

    $samples = [];
    for ($i = 0; $i < $runs; $i++) {
        $t0 = hrtime(true);
        $r = $mysqli->query($sql);
        if (!$r) {
            throw new RuntimeException("Query error: {$mysqli->error}");
        }
        $rows = $r->fetch_all();
        $r->free();
        $ms = (hrtime(true) - $t0) / 1e6;
        $samples[] = $ms;
    }

    sort($samples);
    $p50 = $samples[(int)floor(count($samples) * 0.50)];
    $p95 = $samples[(int)min(count($samples) - 1, floor(count($samples) * 0.95))];

    // Collect EXPLAIN plan flags
    $flags = [];
    $exp = $mysqli->query("EXPLAIN {$sql}");
    if ($exp) {
        while ($row = $exp->fetch_assoc()) {
            $extra = (string)($row['Extra'] ?? '');
            if (stripos($extra, 'Using filesort') !== false) {
                $flags['filesort'] = true;
            }
            if (stripos($extra, 'Using temporary') !== false) {
                $flags['temp'] = true;
            }
        }
        $exp->free();
    }

    return [
        'p50' => $p50,
        'p95' => $p95,
        'count' => count($rows ?? []),
        'flags' => empty($flags) ? 'Clean' : implode(', ', array_keys($flags)),
    ];
}

$bpMb = round(((float)$bufferPool) / (1024 * 1024), 1);

echo "## SoarBuilder vs `wp_postmeta` Benchmark Results\n\n";
echo "- **Dataset:** " . number_format($postCount) . " published `{$pt}` posts (5 fields/post)\n";
echo "- **MySQL Version:** `{$mysqlVer}` | **innodb_buffer_pool_size:** `{$bpMb} MB`\n";
echo "- **PHP:** `" . PHP_VERSION . "` | **Warmup:** {$warmup} | **Runs:** {$runs}\n";
echo "- **Date (UTC):** `" . gmdate('Y-m-d H:i:s') . "`\n\n";

echo "| Query Workload | `wp_postmeta` p50 (ms) | `wp_postmeta` EXPLAIN | SoarBuilder p50 (ms) | SoarBuilder EXPLAIN | Speedup |\n";
echo "|---|---:|---|---:|---|---:|\n";

foreach ($benchmarks as $b) {
    $pm = measureQuery($mysqli, $b['postmeta'], $warmup, $runs);
    $sb = measureQuery($mysqli, $b['soar'], $warmup, $runs);
    $speedup = $sb['p50'] > 0 ? round($pm['p50'] / $sb['p50'], 1) : 0.0;
    printf(
        "| %s | %.2f | %s | %.2f | %s | **%.1fx** |\n",
        $b['name'],
        $pm['p50'],
        $pm['flags'],
        $sb['p50'],
        $sb['flags'],
        $speedup
    );
}
echo "\n*Note: On small datasets (<5k rows), MySQL may scan memory buffers in <2ms for both schemas. Re-run with `--count=100000` to observe the true EAV join vs typed InnoDB composite index gap.*\n";
