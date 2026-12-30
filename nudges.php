<?php
declare(strict_types=1);

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** @param mixed $config */
function nudgesEnabled(mixed $config): bool
{
    if (!is_array($config) || !is_string($config['subject'] ?? null)
        || !is_string($config['publicKey'] ?? null) || !is_string($config['privateKey'] ?? null)
        || !is_file(__DIR__ . '/vendor/autoload.php')) {
        return false;
    }
    $subject = $config['subject'];
    $subjectValid = (str_starts_with($subject, 'mailto:') && filter_var(substr($subject, 7), FILTER_VALIDATE_EMAIL) !== false)
        || (str_starts_with($subject, 'https://') && filter_var($subject, FILTER_VALIDATE_URL) !== false);
    if (!$subjectValid) {
        return false;
    }
    foreach (['publicKey' => 65, 'privateKey' => 32] as $key => $length) {
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $config[$key])) {
            return false;
        }
        $decoded = base64_decode(strtr($config[$key], '-_', '+/'), true);
        if ($decoded === false || strlen($decoded) !== $length || ($key === 'publicKey' && $decoded[0] !== "\x04")) {
            return false;
        }
    }
    return true;
}

function nudgesReady(PDO $pdo, mixed $config): bool
{
    if (!nudgesEnabled($config)) {
        if ($config !== null) {
            error_log('Nudges unavailable: configuration or dependencies are incomplete.');
        }
        return false;
    }
    try {
        $pdo->query('SELECT mode FROM nudge_locks WHERE 1 = 0');
        $pdo->query('SELECT mode, score_day, score_id, owner_hash FROM nudge_score_owners WHERE 1 = 0');
        $pdo->query('SELECT mode, score_day, score_id, owner_hash, endpoint, p256dh, auth, status, next_attempt_at FROM nudge_subscriptions WHERE 1 = 0');
        return true;
    } catch (PDOException $e) {
        error_log('Nudges unavailable; score saving continues: ' . $e->getMessage());
        return false;
    }
}

function nudgeOwnerHash(mixed $token): ?string
{
    if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
        return null;
    }
    return hash('sha256', $token);
}

function nudgeValidMode(string $mode): bool
{
    return in_array($mode, ['classic', 'bomb', 'lookahead', 'scrabble', 'mfd', 'tetris', 'topup', 'boggle', 'sloggle'], true);
}

function nudgeLock(PDO $pdo, string $mode): void
{
    if (!$pdo->inTransaction() || !nudgeValidMode($mode)) {
        throw new LogicException('Invalid nudge lock.');
    }
    $stmt = $pdo->prepare('INSERT INTO nudge_locks (mode) VALUES (:mode) ON DUPLICATE KEY UPDATE mode = VALUES(mode)');
    $stmt->execute([':mode' => $mode]);
}

/** @return array{id: int, score: int, score_day: string}|null */
function nudgeScore(PDO $pdo, string $mode, int $id): ?array
{
    $queries = [
        'boggle' => 'SELECT id, score, DATE(created_at) AS score_day FROM boggle_highscores WHERE id = :id',
        'sloggle' => 'SELECT id, score, DATE(created_at) AS score_day FROM sloggle_highscores WHERE id = :id',
        'main' => 'SELECT id, score, DATE(created_at) AS score_day FROM highscores WHERE id = :id AND mode = :mode',
    ];
    $key = in_array($mode, ['boggle', 'sloggle'], true) ? $mode : 'main';
    $stmt = $pdo->prepare($queries[$key]);
    $params = [':id' => $id];
    if ($key === 'main') {
        $params[':mode'] = $mode;
    }
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : [
        'id' => (int)$row['id'], 'score' => (int)$row['score'], 'score_day' => (string)$row['score_day'],
    ];
}

/** @return array{id: int, score: int}|null */
function nudgeLeader(PDO $pdo, string $mode, string $day, int $excludeId = 0): ?array
{
    $queries = [
        'boggle' => 'SELECT id, score FROM boggle_highscores WHERE created_at >= :start AND created_at < :end AND id <> :excluded ORDER BY score DESC, created_at ASC, id ASC LIMIT 1',
        'sloggle' => 'SELECT id, score FROM sloggle_highscores WHERE created_at >= :start AND created_at < :end AND id <> :excluded ORDER BY score DESC, created_at ASC, id ASC LIMIT 1',
        'main' => 'SELECT id, score FROM highscores WHERE mode = :mode AND created_at >= :start AND created_at < :end AND id <> :excluded ORDER BY score DESC, created_at ASC, id ASC LIMIT 1',
    ];
    $start = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone('UTC'));
    $key = in_array($mode, ['boggle', 'sloggle'], true) ? $mode : 'main';
    $params = [
        ':start' => $start->format('Y-m-d H:i:s'), ':end' => $start->modify('+1 day')->format('Y-m-d H:i:s'),
        ':excluded' => $excludeId,
    ];
    if ($key === 'main') {
        $params[':mode'] = $mode;
    }
    $stmt = $pdo->prepare($queries[$key]);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ['id' => (int)$row['id'], 'score' => (int)$row['score']];
}

/**
 * Record a new leader and update any subscription for the leader it displaced.
 * The caller must hold the mode lock until the score and these updates commit.
 *
 * @return array{is_top: bool, score_id: int, active: bool}
 */
function nudgeRecordScore(PDO $pdo, string $mode, int $scoreId, ?string $ownerHash): array
{
    $score = nudgeScore($pdo, $mode, $scoreId);
    if ($score === null) {
        throw new RuntimeException('Saved score not found.');
    }
    $leader = nudgeLeader($pdo, $mode, $score['score_day']);
    $isTop = $leader !== null && $leader['id'] === $scoreId;
    $active = false;
    if (!$isTop) {
        return ['is_top' => false, 'score_id' => $scoreId, 'active' => false];
    }

    if ($ownerHash !== null) {
        $stmt = $pdo->prepare('INSERT INTO nudge_score_owners (mode, score_day, score_id, owner_hash) VALUES (:mode, :day, :id, :owner)');
        $stmt->execute([':mode' => $mode, ':day' => $score['score_day'], ':id' => $scoreId, ':owner' => $ownerHash]);
    }

    $previous = nudgeLeader($pdo, $mode, $score['score_day'], $scoreId);
    if ($previous !== null && $score['score'] > $previous['score']) {
        $stmt = $pdo->prepare("SELECT id, owner_hash FROM nudge_subscriptions WHERE mode = :mode AND score_day = :day AND score_id = :id AND status = 'active' FOR UPDATE");
        $stmt->execute([':mode' => $mode, ':day' => $score['score_day'], ':id' => $previous['id']]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $subscription) {
            $sameOwner = $ownerHash !== null && hash_equals((string)$subscription['owner_hash'], $ownerHash);
            $update = $pdo->prepare('UPDATE nudge_subscriptions SET score_id = :score, status = :status WHERE id = :id');
            $update->execute([
                ':score' => $sameOwner ? $scoreId : $previous['id'],
                ':status' => $sameOwner ? 'active' : 'pending',
                ':id' => $subscription['id'],
            ]);
            $active = $active || $sameOwner;
        }
    }
    return ['is_top' => true, 'score_id' => $scoreId, 'active' => $active];
}

/** @param mixed $subscription @return array{endpoint: string, p256dh: string, auth: string} */
function nudgeValidateSubscription(mixed $subscription): array
{
    if (!is_array($subscription) || !is_string($subscription['endpoint'] ?? null)
        || !is_array($subscription['keys'] ?? null)
        || !is_string($subscription['keys']['p256dh'] ?? null)
        || !is_string($subscription['keys']['auth'] ?? null)) {
        throw new InvalidArgumentException('Invalid push subscription.');
    }
    $endpoint = $subscription['endpoint'];
    $parts = parse_url($endpoint);
    $host = strtolower((string)($parts['host'] ?? ''));
    $allowed = in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true)
        || str_ends_with($host, '.push.apple.com')
        || str_ends_with($host, '.notify.windows.com');
    if (strlen($endpoint) > 2048 || !$allowed || ($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || (isset($parts['port']) && $parts['port'] !== 443)) {
        throw new InvalidArgumentException('Unsupported push endpoint.');
    }
    foreach (['p256dh' => 65, 'auth' => 16] as $key => $length) {
        $encoded = $subscription['keys'][$key];
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded)) {
            throw new InvalidArgumentException('Invalid push key.');
        }
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($decoded === false || strlen($decoded) !== $length || ($key === 'p256dh' && $decoded[0] !== "\x04")) {
            throw new InvalidArgumentException('Invalid push key.');
        }
    }
    return ['endpoint' => $endpoint, 'p256dh' => $subscription['keys']['p256dh'], 'auth' => $subscription['keys']['auth']];
}

/**
 * @param array{endpoint: string, p256dh: string, auth: string} $subscription
 * @return string active or pending
 */
function nudgeSubscribe(PDO $pdo, string $mode, int $scoreId, string $ownerHash, array $subscription): string
{
    nudgeLock($pdo, $mode);
    $score = nudgeScore($pdo, $mode, $scoreId);
    $today = gmdate('Y-m-d');
    if ($score === null || $score['score_day'] !== $today) {
        throw new InvalidArgumentException('This score is no longer eligible for a nudge.');
    }
    $stmt = $pdo->prepare('SELECT owner_hash FROM nudge_score_owners WHERE mode = :mode AND score_day = :day AND score_id = :id');
    $stmt->execute([':mode' => $mode, ':day' => $today, ':id' => $scoreId]);
    $savedOwner = $stmt->fetchColumn();
    if (!is_string($savedOwner) || !hash_equals($savedOwner, $ownerHash)) {
        throw new InvalidArgumentException('This score does not belong to this browser.');
    }
    $leader = nudgeLeader($pdo, $mode, $today);
    if ($leader === null) {
        throw new RuntimeException('Leaderboard unavailable.');
    }
    $status = 'active';
    if ($leader['id'] !== $scoreId && $leader['score'] > $score['score']) {
        $stmt->execute([':mode' => $mode, ':day' => $today, ':id' => $leader['id']]);
        $leaderOwner = $stmt->fetchColumn();
        if (is_string($leaderOwner) && hash_equals($leaderOwner, $ownerHash)) {
            $scoreId = $leader['id'];
        } else {
            $status = 'pending';
        }
    }
    $stmt = $pdo->prepare('INSERT INTO nudge_subscriptions (mode, score_day, score_id, owner_hash, endpoint, p256dh, auth, status)
        VALUES (:mode, :day, :id, :owner, :endpoint, :p256dh, :auth, :status)
        ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), status = VALUES(status), next_attempt_at = NULL');
    $stmt->execute([
        ':mode' => $mode, ':day' => $today, ':id' => $scoreId, ':owner' => $ownerHash,
        ':endpoint' => $subscription['endpoint'],
        ':p256dh' => $subscription['p256dh'], ':auth' => $subscription['auth'], ':status' => $status,
    ]);
    return $status;
}

/** @param array{subject: string, publicKey: string, privateKey: string} $config */
function nudgeSendPending(PDO $pdo, array $config, int $limit = 10, ?WebPush $webPush = null): void
{
    require_once __DIR__ . '/vendor/autoload.php';
    for ($i = 0; $i < $limit; $i++) {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->query("SELECT * FROM nudge_subscriptions WHERE status = 'pending' AND score_day = UTC_DATE() AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()) ORDER BY id LIMIT 1 FOR UPDATE");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                $pdo->commit();
                return;
            }
            try {
                $subscription = nudgeValidateSubscription([
                    'endpoint' => $row['endpoint'], 'keys' => ['p256dh' => $row['p256dh'], 'auth' => $row['auth']],
                ]);
            } catch (InvalidArgumentException $e) {
                error_log('Discarding an invalid nudge subscription.');
                $delete = $pdo->prepare('DELETE FROM nudge_subscriptions WHERE id = :id');
                $delete->execute([':id' => $row['id']]);
                $pdo->commit();
                continue;
            }
            $ttl = max(0, strtotime('tomorrow UTC') - time());
            $payload = json_encode(['mode' => $row['mode']], JSON_THROW_ON_ERROR);
            try {
                if ($webPush === null) {
                    $webPush = new WebPush(['VAPID' => $config], [], 5, ['allow_redirects' => false]);
                }
                $report = $webPush->sendOneNotification(Subscription::create([
                    'endpoint' => $subscription['endpoint'], 'keys' => ['p256dh' => $subscription['p256dh'], 'auth' => $subscription['auth']],
                ]), $payload, ['TTL' => $ttl, 'urgency' => 'normal']);
            } catch (Exception $e) {
                error_log('Nudge push failed; retry later: ' . $e::class);
                $update = $pdo->prepare('UPDATE nudge_subscriptions SET next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id');
                $update->execute([':id' => $row['id']]);
                $pdo->commit();
                continue;
            }
            if (!$report->isSuccess() && !$report->isSubscriptionExpired()) {
                $response = $report->getResponse();
                error_log('Nudge push service rejected delivery; retry later. Status: ' . ($response === null ? 'unavailable' : (string)$response->getStatusCode()));
                $update = $pdo->prepare('UPDATE nudge_subscriptions SET next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id');
                $update->execute([':id' => $row['id']]);
                $pdo->commit();
                continue;
            }
            $update = $pdo->prepare('DELETE FROM nudge_subscriptions WHERE id = :id');
            $update->execute([':id' => $row['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
