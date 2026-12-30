<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ini_set('display_errors', '0');
require_once __DIR__ . '/nudges.php';
if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(500);
    echo '{"error":"Nudge configuration is missing."}';
    exit;
}
require_once __DIR__ . '/config.php';

function nudgeResponse(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    nudgeResponse(['error' => 'POST required.'], 405);
}
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 8192) {
    nudgeResponse(['error' => 'Invalid request.'], 400);
}
$input = json_decode($raw, true);
if (!is_array($input) || !is_string($input['action'] ?? null)) {
    nudgeResponse(['error' => 'Invalid request.'], 400);
}
if ($input['action'] === 'config') {
    $enabled = nudgesEnabled($nudgeVapid ?? null);
    nudgeResponse($enabled ? ['available' => true, 'public_key' => $nudgeVapid['publicKey']] : ['available' => false]);
}
$hash = nudgeOwnerHash($input['token'] ?? null);
if ($hash === null) {
    nudgeResponse(['error' => 'Invalid browser token.'], 400);
}
try {
    $pdo = new PDO("mysql:host={$host};dbname={$dbname};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    if ($input['action'] === 'unsubscribe') {
        $stmt = $pdo->prepare('DELETE FROM nudge_subscriptions WHERE owner_hash = :owner');
        $stmt->execute([':owner' => $hash]);
        nudgeResponse(['success' => true]);
    }
    if (!nudgesEnabled($nudgeVapid ?? null)) {
        nudgeResponse(['error' => 'Nudges are unavailable.'], 503);
    }
    $mode = $input['mode'] ?? null;
    $scoreId = $input['score_id'] ?? null;
    if ($input['action'] !== 'subscribe' || !is_string($mode) || !nudgeValidMode($mode)
        || !is_int($scoreId) || $scoreId <= 0) {
        nudgeResponse(['error' => 'Invalid request.'], 400);
    }
    $subscription = nudgeValidateSubscription($input['subscription'] ?? null);
    $pdo->beginTransaction();
    $status = nudgeSubscribe($pdo, $mode, $scoreId, $hash, $subscription);
    $pdo->commit();
    if ($status === 'pending') {
        try {
            nudgeSendPending($pdo, $nudgeVapid, 1);
        } catch (Throwable $e) {
            error_log('Nudge delivery failed: ' . $e::class);
        }
    }
    nudgeResponse(['success' => true, 'status' => $status]);
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    nudgeResponse(['error' => $e->getMessage()], 400);
} catch (PDOException | RuntimeException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Nudge API failed: ' . $e->getMessage());
    nudgeResponse(['error' => 'Unable to set up the nudge. Please try again.'], 500);
}
