<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/nudges.php';
require_once __DIR__ . '/config.php';
if (!nudgesEnabled($nudgeVapid ?? null)) {
    fwrite(STDERR, "Nudges are not configured.\n");
    exit(1);
}
try {
    $pdo = new PDO("mysql:host={$host};dbname={$dbname};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    nudgeSendPending($pdo, $nudgeVapid, 100);
    $pdo->exec('DELETE FROM nudge_subscriptions WHERE score_day < UTC_DATE()');
    $pdo->exec('DELETE FROM nudge_score_owners WHERE score_day < UTC_DATE()');
} catch (Throwable $e) {
    fwrite(STDERR, "Nudge worker failed: " . $e::class . "\n");
    exit(1);
}
