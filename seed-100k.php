<?php
/**
 * SoarBuilder Open-Source 100k-Post Benchmark Seeder
 *
 * Seeds identical structured listing data (`price`, `region`, `status`,
 * `bedrooms`, `listed_at`) into BOTH:
 *   1. Standard WordPress `wp_postmeta` (EAV baseline for side-by-side comparison)
 *   2. SoarBuilder InnoDB tables (`soar_field_data`, `soar_idx_num`,
 *      `soar_idx_str`, `soar_idx_date`)
 *
 * Uses a dedicated post_type (`soar_bench_listing`) so it never touches real
 * pages or posts. Always supports `--cleanup` to remove all seeded rows cleanly.
 *
 * Usage:
 *   php seed-100k.php --count=100000 --batch=1000
 *   php seed-100k.php --count=200 --batch=100          # fast smoke test
 *   php seed-100k.php --cleanup                        # remove all seeded rows
 *
 * Optional DB flags (defaults read from wp-config.php if found, or env vars):
 *   --host=127.0.0.1 --port=3306 --db=SoarBuilder --user=root --pass= --prefix=wp_
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$opts = getopt('', ['count::', 'batch::', 'cleanup', 'host::', 'port::', 'db::', 'user::', 'pass::', 'prefix::', 'wp-config::']);

function loadDbConfig(array $opts): array {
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

$cfg = loadDbConfig($opts);
$p = $cfg['prefix'];
if (!preg_match('/^[a-zA-Z0-9_]+$/', $p)) {
    fwrite(STDERR, "Invalid table prefix.\n");
    exit(1);
}

$mysqli = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db'], $cfg['port']);
if ($mysqli->connect_error) {
    fwrite(STDERR, "MySQL connection failed: {$mysqli->connect_error}\n");
    exit(1);
}
$mysqli->set_charset('utf8mb4');

const BENCH_POST_TYPE = 'soar_bench_listing';
const BENCH_GROUP_KEY = 'soar_bench_specs';

// Verify SoarBuilder tables exist.
foreach (["{$p}posts", "{$p}postmeta", "{$p}soar_field_data", "{$p}soar_idx_num", "{$p}soar_idx_str", "{$p}soar_idx_date"] as $tbl) {
    $res = $mysqli->query("SHOW TABLES LIKE '" . $mysqli->real_escape_string($tbl) . "'");
    if (!$res || $res->num_rows === 0) {
        fwrite(STDERR, "Required table missing: {$tbl}\n");
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// CLEANUP MODE
// ---------------------------------------------------------------------------
if (array_key_exists('cleanup', $opts)) {
    echo "Cleaning up all '" . BENCH_POST_TYPE . "' benchmark rows...\n";
    $delMeta = $mysqli->prepare("DELETE pm FROM `{$p}postmeta` pm INNER JOIN `{$p}posts` p ON p.ID = pm.post_id WHERE p.post_type = ?");
    $pt = BENCH_POST_TYPE;
    $delMeta->bind_param('s', $pt);
    $delMeta->execute();
    $metaDeleted = $delMeta->affected_rows;
    $delMeta->close();

    $gk = BENCH_GROUP_KEY;
    $soarDeleted = 0;
    foreach (["{$p}soar_idx_num", "{$p}soar_idx_str", "{$p}soar_idx_date", "{$p}soar_field_data"] as $tbl) {
        $stmt = $mysqli->prepare("DELETE FROM `{$tbl}` WHERE object_type = 'post' AND group_key = ?");
        $stmt->bind_param('s', $gk);
        $stmt->execute();
        $soarDeleted += $stmt->affected_rows;
        $stmt->close();
    }

    $delPosts = $mysqli->prepare("DELETE FROM `{$p}posts` WHERE post_type = ?");
    $delPosts->bind_param('s', $pt);
    $delPosts->execute();
    $postsDeleted = $delPosts->affected_rows;
    $delPosts->close();

    echo "Cleanup complete: posts={$postsDeleted}, wp_postmeta_rows={$metaDeleted}, soar_rows={$soarDeleted}\n";
    exit(0);
}

// ---------------------------------------------------------------------------
// SEED MODE
// ---------------------------------------------------------------------------
$count = max(1, (int)($opts['count'] ?? 100000));
$batch = max(10, min(5000, (int)($opts['batch'] ?? 1000)));

$regions = ['eu', 'us', 'apac', 'vn', 'latam'];
$statuses = ['active', 'pending', 'sold', 'archived'];

// Deterministic PRNG so anyone running this benchmark gets identical data distributions.
mt_srand(20261231);

$start = microtime(true);
$now = gmdate('Y-m-d H:i:s');
$baseTs = strtotime('2025-01-01 00:00:00 UTC');

$insPost = $mysqli->prepare(
    "INSERT INTO `{$p}posts`
    (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count)
    VALUES (1, ?, ?, '', ?, '', 'publish', 'closed', 'closed', '', ?, '', '', ?, ?, '', 0, '', 0, ?, '', 0)"
);
$insMeta = $mysqli->prepare("INSERT INTO `{$p}postmeta` (post_id, meta_key, meta_value) VALUES (?, ?, ?)");
$insFd = $mysqli->prepare(
    "INSERT INTO `{$p}soar_field_data` (object_type, object_id, parent_id, context, group_key, schema_version, payload, data_hash, updated_at)
     VALUES ('post', ?, 0, 'live', ?, 1, ?, ?, ?)"
);
$insNum = $mysqli->prepare(
    "INSERT INTO `{$p}soar_idx_num` (object_type, object_id, group_key, field_key, seq, val)
     VALUES ('post', ?, ?, ?, 0, ?)"
);
$insStr = $mysqli->prepare(
    "INSERT INTO `{$p}soar_idx_str` (object_type, object_id, group_key, field_key, seq, val)
     VALUES ('post', ?, ?, ?, 0, ?)"
);
$insDate = $mysqli->prepare(
    "INSERT INTO `{$p}soar_idx_date` (object_type, object_id, group_key, field_key, seq, val)
     VALUES ('post', ?, ?, ?, 0, ?)"
);

$pt = BENCH_POST_TYPE;
$gk = BENCH_GROUP_KEY;

echo "Seeding {$count} listings (batch={$batch}, post_type={$pt}, group_key={$gk})...\n";

$seeded = 0;
while ($seeded < $count) {
    $limit = min($batch, $count - $seeded);
    $mysqli->begin_transaction();
    try {
        for ($i = 0; $i < $limit; $i++) {
            $n = $seeded + $i + 1;
            $price = (float)mt_rand(50, 2000) + (mt_rand(0, 99) / 100.0);
            $priceStr = number_format($price, 2, '.', '');
            $bedrooms = mt_rand(1, 6);
            $bedStr = (string)$bedrooms;
            $region = $regions[mt_rand(0, count($regions) - 1)];
            $status = $statuses[mt_rand(0, count($statuses) - 1)];
            $listedAt = gmdate('Y-m-d H:i:s', $baseTs + mt_rand(0, 86400 * 540));

            $title = "Benchmark Listing #{$n}";
            $slug = "soar-bench-{$n}";
            $insPost->bind_param('sssssss', $now, $now, $title, $slug, $now, $now, $pt);
            $insPost->execute();
            $postId = (int)$mysqli->insert_id;

            // 1. Baseline wp_postmeta rows (5 EAV rows per post)
            $metaPairs = [
                ['bench_price', $priceStr],
                ['bench_bedrooms', $bedStr],
                ['bench_region', $region],
                ['bench_status', $status],
                ['bench_listed_at', $listedAt],
            ];
            foreach ($metaPairs as [$mk, $mv]) {
                $insMeta->bind_param('iss', $postId, $mk, $mv);
                $insMeta->execute();
            }

            // 2. SoarBuilder InnoDB tables (ZERO wp_postmeta rows)
            $payload = json_encode([
                'price'     => $price,
                'bedrooms'  => $bedrooms,
                'region'    => $region,
                'status'    => $status,
                'listed_at' => $listedAt,
            ], JSON_UNESCAPED_SLASHES);
            $hash = md5((string)$payload);
            $insFd->bind_param('issss', $postId, $gk, $payload, $hash, $now);
            $insFd->execute();

            $fk = 'price';
            $insNum->bind_param('issd', $postId, $gk, $fk, $price);
            $insNum->execute();
            $fk = 'bedrooms';
            $bedFloat = (float)$bedrooms;
            $insNum->bind_param('issd', $postId, $gk, $fk, $bedFloat);
            $insNum->execute();

            $fk = 'region';
            $insStr->bind_param('isss', $postId, $gk, $fk, $region);
            $insStr->execute();
            $fk = 'status';
            $insStr->bind_param('isss', $postId, $gk, $fk, $status);
            $insStr->execute();

            $fk = 'listed_at';
            $insDate->bind_param('isss', $postId, $gk, $fk, $listedAt);
            $insDate->execute();
        }
        $mysqli->commit();
    } catch (Throwable $e) {
        $mysqli->rollback();
        fwrite(STDERR, "Batch failed at {$seeded}: {$e->getMessage()}\n");
        exit(1);
    }

    $seeded += $limit;
    if ($seeded % max(1, $batch * 5) === 0 || $seeded === $count) {
        $elapsed = round(microtime(true) - $start, 2);
        echo "  -> Seeded {$seeded}/{$count} ({$elapsed}s)\n";
    }
}

$metaTotal = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}postmeta` pm INNER JOIN `{$p}posts` p ON p.ID = pm.post_id WHERE p.post_type = '" . BENCH_POST_TYPE . "'")->fetch_row()[0];
$soarMetaLeak = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}postmeta` WHERE meta_key LIKE 'soar_%'")->fetch_row()[0];
$fdTotal = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}soar_field_data` WHERE object_type='post' AND group_key='" . BENCH_GROUP_KEY . "'")->fetch_row()[0];
$idxNumTotal = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}soar_idx_num` WHERE object_type='post' AND group_key='" . BENCH_GROUP_KEY . "'")->fetch_row()[0];
$idxStrTotal = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}soar_idx_str` WHERE object_type='post' AND group_key='" . BENCH_GROUP_KEY . "'")->fetch_row()[0];
$idxDateTotal = (int)$mysqli->query("SELECT COUNT(*) FROM `{$p}soar_idx_date` WHERE object_type='post' AND group_key='" . BENCH_GROUP_KEY . "'")->fetch_row()[0];

echo "\n=== SEED VERIFICATION ===\n";
echo "Posts seeded (`" . BENCH_POST_TYPE . "`): {$seeded}\n";
echo "Baseline `wp_postmeta` rows (5 fields/post): {$metaTotal}\n";
echo "SoarBuilder rows written to `wp_postmeta`: {$soarMetaLeak}\n";
echo "SoarBuilder `soar_field_data` rows: {$fdTotal}\n";
echo "SoarBuilder `soar_idx_num` rows: {$idxNumTotal}\n";
echo "SoarBuilder `soar_idx_str` rows: {$idxStrTotal}\n";
echo "SoarBuilder `soar_idx_date` rows: {$idxDateTotal}\n";
