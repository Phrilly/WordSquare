<?php
declare(strict_types=1);

require_once __DIR__ . '/nudges.php';
require_once __DIR__ . '/vendor/autoload.php';

$dsn = getenv('NUDGE_TEST_DSN');
if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('Set NUDGE_TEST_DSN to an isolated MySQL test database.');
}
$pdo = new PDO($dsn, getenv('NUDGE_TEST_USER') ?: 'root', getenv('NUDGE_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("SET time_zone = '+00:00'");
$schema = file_get_contents(__DIR__ . '/database/highscore-nudges.sql');
if ($schema === false) {
    throw new RuntimeException('Unable to read nudge schema.');
}
foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
    $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $statement));
}
foreach (['highscores', 'boggle_highscores', 'sloggle_highscores'] as $table) {
    $sql = match ($table) {
        'highscores' => 'CREATE TEMPORARY TABLE highscores (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, mode VARCHAR(20), score INT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
        'boggle_highscores' => 'CREATE TEMPORARY TABLE boggle_highscores (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, score INT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
        'sloggle_highscores' => 'CREATE TEMPORARY TABLE sloggle_highscores (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, score INT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    };
    $pdo->exec($sql);
}

function assertNudge(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{is_top: bool, score_id: int, active: bool} */
function saveTestScore(PDO $pdo, string $mode, int $points, ?string $owner): array
{
    $pdo->beginTransaction();
    nudgeLock($pdo, $mode);
    $queries = [
        'bomb' => 'INSERT INTO highscores (mode, score) VALUES (\'bomb\', :score)',
        'boggle' => 'INSERT INTO boggle_highscores (score) VALUES (:score)',
        'sloggle' => 'INSERT INTO sloggle_highscores (score) VALUES (:score)',
    ];
    $stmt = $pdo->prepare($queries[$mode]);
    $stmt->execute([':score' => $points]);
    $result = nudgeRecordScore($pdo, $mode, (int)$pdo->lastInsertId(), $owner);
    $pdo->commit();
    return $result;
}

$firstOwner = nudgeOwnerHash(str_repeat('a', 64));
$secondOwner = nudgeOwnerHash(str_repeat('b', 64));
assertNudge($firstOwner !== null && $secondOwner !== null, 'Valid owner tokens rejected.');
$keys = [
    'p256dh' => rtrim(strtr(base64_encode("\x04" . str_repeat('a', 64)), '+/', '-_'), '='),
    'auth' => rtrim(strtr(base64_encode(str_repeat('b', 16)), '+/', '-_'), '='),
];
$subscription = nudgeValidateSubscription(['endpoint' => 'https://fcm.googleapis.com/fcm/send/test', 'keys' => $keys]);
try {
    nudgeValidateSubscription(['endpoint' => 'https://fcm.googleapis.com@127.0.0.1/test', 'keys' => $keys]);
    throw new RuntimeException('Unsafe endpoint accepted.');
} catch (InvalidArgumentException $expected) {
}

foreach (['bomb', 'boggle', 'sloggle'] as $mode) {
    $first = saveTestScore($pdo, $mode, 100, $firstOwner);
    assertNudge($first['is_top'], 'First score should lead.');
    $pdo->beginTransaction();
    assertNudge(nudgeSubscribe($pdo, $mode, $first['score_id'], $firstOwner, $subscription) === 'active', 'Leader subscription failed.');
    $pdo->commit();
    $tie = saveTestScore($pdo, $mode, 100, $secondOwner);
    assertNudge(!$tie['is_top'], 'A tie must not take the lead.');
    $own = saveTestScore($pdo, $mode, 110, $firstOwner);
    assertNudge($own['is_top'] && $own['active'], 'Own improvement must keep the nudge active.');
    $other = saveTestScore($pdo, $mode, 120, $secondOwner);
    assertNudge($other['is_top'], 'Higher score must take the lead.');
    $stmt = $pdo->prepare('SELECT status, score_id FROM nudge_subscriptions WHERE mode = :mode AND owner_hash = :owner');
    $stmt->execute([':mode' => $mode, ':owner' => $firstOwner]);
    $row = $stmt->fetch();
    assertNudge($row['status'] === 'pending' && (int)$row['score_id'] === $own['score_id'], 'Overtaken leader must be queued once.');
    saveTestScore($pdo, $mode, 130, $secondOwner);
    $stmt->execute([':mode' => $mode, ':owner' => $firstOwner]);
    assertNudge($stmt->fetch()['status'] === 'pending', 'Later scores must not create another nudge.');
    try {
        $pdo->beginTransaction();
        nudgeSubscribe($pdo, $mode, $first['score_id'], $secondOwner, $subscription);
        throw new RuntimeException('Another browser claimed a score.');
    } catch (InvalidArgumentException $expected) {
        $pdo->rollBack();
    }
}

$raceLeader = saveTestScore($pdo, 'bomb', 150, $firstOwner);
saveTestScore($pdo, 'bomb', 160, $secondOwner);
$pdo->beginTransaction();
assertNudge(nudgeSubscribe($pdo, 'bomb', $raceLeader['score_id'], $firstOwner, $subscription) === 'pending', 'A lead lost during opt-in must be queued.');
$pdo->commit();

$vapid = Minishlink\WebPush\VAPID::createVapidKeys();
$keyPair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
if ($keyPair === false) {
    throw new RuntimeException('Unable to create a test push key.');
}
$details = openssl_pkey_get_details($keyPair);
if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
    throw new RuntimeException('Unable to read the test push key.');
}
$testPublicKey = rtrim(strtr(base64_encode("\x04" . $details['ec']['x'] . $details['ec']['y']), '+/', '-_'), '=');
$testAuth = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
$handler = new GuzzleHttp\Handler\MockHandler([new GuzzleHttp\Psr7\Response(503), new GuzzleHttp\Psr7\Response(201)]);
$history = [];
$stack = GuzzleHttp\HandlerStack::create($handler);
$stack->push(GuzzleHttp\Middleware::history($history));
$client = new GuzzleHttp\Client(['handler' => $stack]);
$push = new Minishlink\WebPush\WebPush(['VAPID' => [
    'subject' => 'https://example.test', 'publicKey' => $vapid['publicKey'], 'privateKey' => $vapid['privateKey'],
]]);
$clientProperty = new ReflectionProperty($push, 'client');
$clientProperty->setValue($push, $client);
$updateKeys = $pdo->prepare("UPDATE nudge_subscriptions SET p256dh = :key, auth = :auth WHERE status = 'pending'");
$updateKeys->execute([':key' => $testPublicKey, ':auth' => $testAuth]);
$before = (int)$pdo->query("SELECT COUNT(*) FROM nudge_subscriptions WHERE status = 'pending'")->fetchColumn();
nudgeSendPending($pdo, ['subject' => 'https://example.test', 'publicKey' => $vapid['publicKey'], 'privateKey' => $vapid['privateKey']], 2, $push);
$after = (int)$pdo->query("SELECT COUNT(*) FROM nudge_subscriptions WHERE status = 'pending'")->fetchColumn();
assertNudge($after === $before - 1, 'Successful delivery must remove exactly one subscription.');
assertNudge((int)$pdo->query("SELECT COUNT(*) FROM nudge_subscriptions WHERE next_attempt_at IS NOT NULL")->fetchColumn() === 1, 'Temporary failure must be retried later.');
assertNudge(count($history) === 2, 'The sender must continue after a temporary failure.');
assertNudge((int)$history[1]['request']->getHeaderLine('TTL') > 0, 'Push must include its expiry.');
echo "Nudge transition tests passed.\n";
