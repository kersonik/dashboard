<?php
header("Content-Type: application/json");

$statsFile = __DIR__ . "/traffic_stats.json";
$cacheTtl = 60; // refresh max once per minute on request

if (!isset($_GET["refresh"]) && file_exists($statsFile) && (time() - filemtime($statsFile) < $cacheTtl)) {
    readfile($statsFile);
    exit;
}

$logFiles = array_merge(
    glob("/var/log/nginx/access.log*.gz") ?: [],
    array_filter(["/var/log/nginx/access.log.1", "/var/log/nginx/access.log"], "file_exists")
);

$now = time();
$t24h = $now - 86400;
$t7d  = $now - 7 * 86400;
$t30d = $now - 30 * 86400;

// Load existing lifetime totals if any
$existing = file_exists($statsFile) ? (json_decode(file_get_contents($statsFile), true) ?: []) : [];
$daily = $existing["daily"] ?? []; // [date => [host => [hits => int, ips => [hash => 1]]]]

$pattern = '/^(?:([a-zA-Z0-9.-]+)\s+)?(\d+\.\d+\.\d+\.\d+|[0-9a-fA-F:]+)\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"([^"]*)"\s+(\d{3})/';

foreach ($logFiles as $file) {
    $isGz = str_ends_with($file, ".gz");
    $fh = $isGz ? @gzopen($file, "r") : @fopen($file, "r");
    if (!$fh) continue;

    while (!($isGz ? gzeof($fh) : feof($fh))) {
        $line = $isGz ? gzgets($fh) : fgets($fh);
        if (!$line) continue;
        if (!preg_match($pattern, $line, $m)) continue;

        $host = $m[1] !== "" ? strtolower($m[1]) : "legacy (bez \$host)";
        $ip = $m[2];
        $ts = strtotime($m[3]);
        if (!$ts) continue;

        $day = date("Y-m-d", $ts);
        if (!isset($daily[$day][$host])) {
            $daily[$day][$host] = ["hits" => 0, "ips" => []];
        }
        $daily[$day][$host]["hits"]++;
        $daily[$day][$host]["ips"][substr(md5($ip), 0, 10)] = 1;
    }
    $isGz ? gzclose($fh) : fclose($fh);
}

// Recompute windows from daily + current logs
$summary = [];
$today = date("Y-m-d", $now);
$d7  = date("Y-m-d", $t7d);
$d30 = date("Y-m-d", $t30d);

foreach ($daily as $day => $hosts) {
    foreach ($hosts as $host => $info) {
        if (!isset($summary[$host])) {
            $summary[$host] = [
                "24h" => ["hits" => 0, "ips" => []],
                "7d"  => ["hits" => 0, "ips" => []],
                "30d" => ["hits" => 0, "ips" => []],
                "lifetime" => ["hits" => 0, "ips" => []],
            ];
        }
        $hits = $info["hits"] ?? 0;
        $ips  = $info["ips"] ?? [];

        $summary[$host]["lifetime"]["hits"] += $hits;
        $summary[$host]["lifetime"]["ips"] += $ips;

        if ($day >= $d30) {
            $summary[$host]["30d"]["hits"] += $hits;
            $summary[$host]["30d"]["ips"] += $ips;
        }
        if ($day >= $d7) {
            $summary[$host]["7d"]["hits"] += $hits;
            $summary[$host]["7d"]["ips"] += $ips;
        }
        if ($day >= date("Y-m-d", $t24h)) {
            $summary[$host]["24h"]["hits"] += $hits;
            $summary[$host]["24h"]["ips"] += $ips;
        }
    }
}

$outputHosts = [];
foreach ($summary as $host => $win) {
    $outputHosts[$host] = [
        "h24_hits" => $win["24h"]["hits"],
        "h24_uniq" => count($win["24h"]["ips"]),
        "d7_hits"  => $win["7d"]["hits"],
        "d7_uniq"  => count($win["7d"]["ips"]),
        "d30_hits" => $win["30d"]["hits"],
        "d30_uniq" => count($win["30d"]["ips"]),
        "life_hits" => $win["lifetime"]["hits"],
        "life_uniq" => count($win["lifetime"]["ips"]),
    ];
}

uasort($outputHosts, fn($a, $b) => $b["life_hits"] <=> $a["life_hits"]);

$payload = json_encode([
    "updated_at" => date("Y-m-d H:i:s", $now),
    "hosts" => $outputHosts,
    "daily" => $daily
], JSON_UNESCAPED_UNICODE);

@file_put_contents($statsFile, $payload);
echo json_encode([
    "updated_at" => date("Y-m-d H:i:s", $now),
    "hosts" => $outputHosts
], JSON_UNESCAPED_UNICODE);
