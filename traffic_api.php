<?php
header("Content-Type: application/json");

$dataDir = __DIR__ . "/data";
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0750, true);
}

$statsFile = $dataDir . "/traffic_stats.json";
$ipsFile   = $dataDir . "/traffic_ips.json";
$stateFile = $dataDir . "/traffic_state.json";

$cacheTtl        = 60;
$refreshCooldown = 15;
$now             = time();

$isRefresh = isset($_GET["refresh"]);
$isForce   = isset($_GET["force"]);

$state = file_exists($stateFile) ? (json_decode(file_get_contents($stateFile), true) ?: []) : [];
$lastRefresh = (int)($state["last_refresh"] ?? 0);

// Return cached data if within TTL, or if manual refresh is within cooldown
if (file_exists($statsFile) && file_exists($ipsFile)) {
    $cacheValid = !$isRefresh && ($now - filemtime($statsFile) < $cacheTtl);
    $inCooldown = $isRefresh && !$isForce && ($now - $lastRefresh < $refreshCooldown);
    if ($cacheValid || $inCooldown) {
        $stats   = json_decode(file_get_contents($statsFile), true) ?: [];
        $ipsData = json_decode(file_get_contents($ipsFile), true) ?: [];
        echo json_encode([
            "updated_at" => $stats["updated_at"] ?? "N/A",
            "cached"     => true,
            "hosts"      => $stats["hosts"] ?? [],
            "ips"        => array_values($ipsData["ips"] ?? [])
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$configFile = __DIR__ . "/config.php";
$config     = file_exists($configFile) ? (require $configFile) : [];
$ownIps     = $config["own_ips"] ?? ["92.5.10.239", "127.0.0.1"];

function isCloudflareIp(string $ip): bool {
    return (bool)preg_match('/^(104\.(1[6-9]|2[0-9]|3[01])\.|172\.(6[4-9]|7[01])\.|141\.101\.|108\.162\.|162\.158\.|188\.114\.|190\.93\.|197\.234\.|198\.41\.|173\.245\.|103\.2[12]\.|103\.31\.)/', $ip);
}

function detectTags(string $ip, string $path, string $ua, array $cfIps, array $ownIps): array {
    $tags = [];
    $isOwn = in_array($ip, $ownIps, true);
    if ($isOwn) {
        $tags[] = "Server / VPN";
    }
    if (!empty($cfIps) || isCloudflareIp($ip)) {
        $tags[] = "Cloudflare";
    }
    if (preg_match('/(\.env|wp-login|xmlrpc|phpmyadmin|\.git|actuator|eval-stdin)/i', $path)) {
        $tags[] = "Scanner";
    }
    if (!$isOwn && preg_match('/(bot|crawler|spider|curl|python|libwww|scan|zgrab|masscan)/i', $ua)) {
        $tags[] = "Bot";
    }
    return $tags;
}

$existingStats = file_exists($statsFile) ? (json_decode(file_get_contents($statsFile), true) ?: []) : [];
$existingIps   = file_exists($ipsFile)   ? (json_decode(file_get_contents($ipsFile), true) ?: [])   : [];

$daily = $existingStats["daily"] ?? [];
$ips   = $existingIps["ips"]     ?? [];

$t24h = $now - 86400;
$t7d  = $now - 7 * 86400;
$t30d = $now - 30 * 86400;

$pattern = '/^(?:([a-zA-Z0-9.-]+)\s+)?(\d+\.\d+\.\d+\.\d+|[0-9a-fA-F:]+)\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"([^"]*)"\s+(\d{3})\s+\d+\s+"[^"]*"\s+"([^"]*)"(?:\s+"([^"]*)")?/';

$processLine = function (string $line) use (&$daily, &$ips, $pattern, $t24h, $t7d, $t30d): void {
    if (!preg_match($pattern, $line, $m)) return;

    $host = $m[1] !== "" ? strtolower($m[1]) : "legacy (bez \$host)";
    $ip   = $m[2];
    $ts   = strtotime($m[3]);
    if (!$ts) return;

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
};

// One-time archive load if state has not initialized archives yet
if (empty($state["archive_loaded"])) {
    $archives = array_merge(
        glob("/var/log/nginx/access.log*.gz") ?: [],
        file_exists("/var/log/nginx/access.log.1") ? ["/var/log/nginx/access.log.1"] : []
    );
    foreach ($archives as $file) {
        $isGz = str_ends_with($file, ".gz");
        $fh = $isGz ? @gzopen($file, "r") : @fopen($file, "r");
        if (!$fh) continue;
        while (!($isGz ? gzeof($fh) : feof($fh))) {
            $line = $isGz ? gzgets($fh) : fgets($fh);
            if ($line) $processLine($line);
        }
        $isGz ? gzclose($fh) : fclose($fh);
    }
    $state["archive_loaded"] = true;
}

// Incremental read of active access.log
$activeLog = "/var/log/nginx/access.log";
if (file_exists($activeLog)) {
    $stat   = @stat($activeLog);
    $inode  = $stat["ino"] ?? 0;
    $size   = $stat["size"] ?? 0;
    $offset = (int)($state["offset"] ?? 0);

    // Reset offset on log rotation or truncation
    if ($inode !== ($state["inode"] ?? 0) || $size < $offset) {
        $offset = 0;
    }

    $fh = @fopen($activeLog, "r");
    if ($fh) {
        if ($offset > 0) fseek($fh, $offset);
        while (($line = fgets($fh)) !== false) {
            $processLine($line);
        }
        $state["offset"] = ftell($fh);
        $state["inode"]  = $inode;
        fclose($fh);
    }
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
        $hits  = $info["hits"] ?? 0;
        $ipMap = $info["ips"] ?? [];

        $summary[$host]["lifetime"]["hits"] += $hits;
        $summary[$host]["lifetime"]["ips"]  += $ipMap;

        if ($day >= $d30) {
            $summary[$host]["30d"]["hits"] += $hits;
            $summary[$host]["30d"]["ips"]  += $ipMap;
        }
        if ($day >= $d7) {
            $summary[$host]["7d"]["hits"] += $hits;
            $summary[$host]["7d"]["ips"]  += $ipMap;
        }
        if ($day >= $d24) {
            $summary[$host]["24h"]["hits"] += $hits;
            $summary[$host]["24h"]["ips"]  += $ipMap;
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
    $ipRow["tags"] = detectTags($ipRow["ip"], $ipRow["last_path"], $ipRow["ua_short"], $ipRow["cf_ips"], $ownIps);
}
unset($ipRow);
uasort($ips, fn($a, $b) => $b["hits"] <=> $a["hits"]);

$updatedAt = date("Y-m-d H:i:s", $now);
$state["last_refresh"] = $now;

@file_put_contents($statsFile, json_encode([
    "updated_at" => $updatedAt,
    "hosts"      => $outputHosts,
    "daily"      => $daily
], JSON_UNESCAPED_UNICODE));
@chmod($statsFile, 0640);

@file_put_contents($ipsFile, json_encode([
    "updated_at" => $updatedAt,
    "ips"        => $ips
], JSON_UNESCAPED_UNICODE));
@chmod($ipsFile, 0640);

@file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE));
@chmod($stateFile, 0640);

echo json_encode([
    "updated_at" => $updatedAt,
    "cached"     => false,
    "hosts"      => $outputHosts,
    "ips"        => array_values($ips)
], JSON_UNESCAPED_UNICODE);
