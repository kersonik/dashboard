<?php
header("Content-Type: application/json");

$dataDir = __DIR__ . "/data";
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0750, true);
}

$statsFile = $dataDir . "/traffic_stats.json";
$ipsFile   = $dataDir . "/traffic_ips.json";
$cacheTtl  = 60;

if (!isset($_GET["refresh"]) && file_exists($statsFile) && file_exists($ipsFile) && (time() - filemtime($statsFile) < $cacheTtl)) {
    $stats = json_decode(file_get_contents($statsFile), true) ?: [];
    $ipsData = json_decode(file_get_contents($ipsFile), true) ?: [];
    echo json_encode([
        "updated_at" => $stats["updated_at"] ?? "N/A",
        "hosts"      => $stats["hosts"] ?? [],
        "ips"        => array_values($ipsData["ips"] ?? [])
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function isCloudflareIp(string $ip): bool {
    return (bool)preg_match('/^(104\.(1[6-9]|2[0-9]|3[01])\.|172\.(6[4-9]|7[01])\.|141\.101\.|108\.162\.|162\.158\.|188\.114\.|190\.93\.|197\.234\.|198\.41\.|173\.245\.|103\.2[12]\.|103\.31\.)/', $ip);
}

function detectTags(string $ip, string $path, string $ua, array $cfIps): array {
    $tags = [];
    if (!empty($cfIps) || isCloudflareIp($ip)) {
        $tags[] = "Cloudflare";
    }
    if (preg_match('/(\.env|wp-login|xmlrpc|phpmyadmin|\.git|actuator|eval-stdin)/i', $path)) {
        $tags[] = "Scanner";
    }
    if (preg_match('/(bot|crawler|spider|curl|python|libwww|scan|zgrab|masscan)/i', $ua)) {
        $tags[] = "Bot";
    }
    return $tags;
}

$logFiles = array_merge(
    glob("/var/log/nginx/access.log*.gz") ?: [],
    array_filter(["/var/log/nginx/access.log.1", "/var/log/nginx/access.log"], "file_exists")
);

$now  = time();
$t24h = $now - 86400;
$t7d  = $now - 7 * 86400;
$t30d = $now - 30 * 86400;

$existingStats = file_exists($statsFile) ? (json_decode(file_get_contents($statsFile), true) ?: []) : [];
$daily = $existingStats["daily"] ?? [];

$ips = [];
$pattern = '/^(?:([a-zA-Z0-9.-]+)\s+)?(\d+\.\d+\.\d+\.\d+|[0-9a-fA-F:]+)\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"([^"]*)"\s+(\d{3})\s+\d+\s+"[^"]*"\s+"([^"]*)"(?:\s+"([^"]*)")?/';

foreach ($logFiles as $file) {
    $isGz = str_ends_with($file, ".gz");
    $fh = $isGz ? @gzopen($file, "r") : @fopen($file, "r");
    if (!$fh) continue;

    while (!($isGz ? gzeof($fh) : feof($fh))) {
        $line = $isGz ? gzgets($fh) : fgets($fh);
        if (!$line) continue;
        if (!preg_match($pattern, $line, $m)) continue;

        $host = $m[1] !== "" ? strtolower($m[1]) : "legacy (bez \$host)";
        $ip   = $m[2];
        $ts   = strtotime($m[3]);
        if (!$ts) continue;

        $reqParts = explode(" ", $m[4]);
        $path = $reqParts[1] ?? "/";
        if (strlen($path) > 60) $path = substr($path, 0, 57) . "...";
        $ua = trim($m[6] ?? "");
        if (strlen($ua) > 45) $ua = substr($ua, 0, 42) . "...";
        $cfIp = trim($m[7] ?? "");
        if ($cfIp === "-" || $cfIp === "") $cfIp = "";

        $day = date("Y-m-d", $ts);
        if (!isset($daily[$day][$host])) {
            $daily[$day][$host] = ["hits" => 0, "ips" => []];
        }
        $daily[$day][$host]["hits"]++;
        $daily[$day][$host]["ips"][substr(md5($ip), 0, 10)] = 1;

        if (!isset($ips[$ip])) {
            $ips[$ip] = [
                "ip"        => $ip,
                "hits"      => 0,
                "h24"       => 0,
                "d7"        => 0,
                "d30"       => 0,
                "last_seen" => 0,
                "domains"   => [],
                "cf_ips"    => [],
                "last_path" => $path,
                "ua_short"  => $ua
            ];
        }
        $ips[$ip]["hits"]++;
        if ($ts >= $t24h) $ips[$ip]["h24"]++;
        if ($ts >= $t7d)  $ips[$ip]["d7"]++;
        if ($ts >= $t30d) $ips[$ip]["d30"]++;

        $ips[$ip]["domains"][$host] = ($ips[$ip]["domains"][$host] ?? 0) + 1;
        if ($cfIp !== "" && count($ips[$ip]["cf_ips"]) < 5 && !in_array($cfIp, $ips[$ip]["cf_ips"], true)) {
            $ips[$ip]["cf_ips"][] = $cfIp;
        }
        if ($ts >= $ips[$ip]["last_seen"]) {
            $ips[$ip]["last_seen"] = $ts;
            $ips[$ip]["last_path"] = $path;
            if ($ua !== "" && $ua !== "-") $ips[$ip]["ua_short"] = $ua;
        }
    }
    $isGz ? gzclose($fh) : fclose($fh);
}

$summary = [];
$d24 = date("Y-m-d", $t24h);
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
        $ipMap = $info["ips"] ?? [];

        $summary[$host]["lifetime"]["hits"] += $hits;
        $summary[$host]["lifetime"]["ips"] += $ipMap;

        if ($day >= $d30) {
            $summary[$host]["30d"]["hits"] += $hits;
            $summary[$host]["30d"]["ips"] += $ipMap;
        }
        if ($day >= $d7) {
            $summary[$host]["7d"]["hits"] += $hits;
            $summary[$host]["7d"]["ips"] += $ipMap;
        }
        if ($day >= $d24) {
            $summary[$host]["24h"]["hits"] += $hits;
            $summary[$host]["24h"]["ips"] += $ipMap;
        }
    }
}

$outputHosts = [];
foreach ($summary as $host => $win) {
    $outputHosts[$host] = [
        "h24_hits"  => $win["24h"]["hits"],
        "h24_uniq"  => count($win["24h"]["ips"]),
        "d7_hits"   => $win["7d"]["hits"],
        "d7_uniq"   => count($win["7d"]["ips"]),
        "d30_hits"  => $win["30d"]["hits"],
        "d30_uniq"  => count($win["30d"]["ips"]),
        "life_hits" => $win["lifetime"]["hits"],
        "life_uniq" => count($win["lifetime"]["ips"]),
    ];
}
uasort($outputHosts, fn($a, $b) => $b["life_hits"] <=> $a["life_hits"]);

foreach ($ips as &$ipRow) {
    $ipRow["last_seen_iso"] = date("Y-m-d H:i:s", $ipRow["last_seen"]);
    $ipRow["tags"] = detectTags($ipRow["ip"], $ipRow["last_path"], $ipRow["ua_short"], $ipRow["cf_ips"]);
}
unset($ipRow);
uasort($ips, fn($a, $b) => $b["hits"] <=> $a["hits"]);

$updatedAt = date("Y-m-d H:i:s", $now);

@file_put_contents($statsFile, json_encode([
    "updated_at" => $updatedAt,
    "hosts"      => $outputHosts,
    "daily"      => $daily
], JSON_UNESCAPED_UNICODE));

@file_put_contents($ipsFile, json_encode([
    "updated_at" => $updatedAt,
    "ips"        => $ips
], JSON_UNESCAPED_UNICODE));

echo json_encode([
    "updated_at" => $updatedAt,
    "hosts"      => $outputHosts,
    "ips"        => array_values($ips)
], JSON_UNESCAPED_UNICODE);
