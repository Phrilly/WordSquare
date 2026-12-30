<?php
declare(strict_types=1);

// Prevent the browser and CDN from caching the main page structure
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// Function to append the file's exact last-modified timestamp
function autoVer(string $url): string {
    if (file_exists(__DIR__ . '/' . $url)) {
        return $url . '?v=' . filemtime(__DIR__ . '/' . $url);
    }
    return $url . '?v=' . time(); // Fallback if file isn't found
}

// Shared Scrabble rules (seed + daily special-square layout). Side-effect free.
require_once __DIR__ . '/scrabble.php';

// The server owns the daily double-letter / double-word layout. It is published
// to the client so the board that is rendered is the board that gets scored.
$dailyScrabbleLayout = generateScrabbleSpecialSquares(scrabbleDailySeed());
$scrabbleDate = new DateTimeImmutable('now', new DateTimeZone('UTC'));

// Loopback-only debug switch: visiting with ?forceShortWords=1 previews the
// historic short-word Scrabble scoring before the five-letter restoration; ?forceShortWords=0
// turns it back off. The choice is remembered in a cookie so it also applies to
// the separate validate.php scoring request, which never sees the query string.
$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
$forceShortWordsRequest = $_GET['forceShortWords'] ?? null;
if (isScrabbleDebugLoopbackAddress($remoteAddr)
    && ($forceShortWordsRequest === '1' || $forceShortWordsRequest === '0')
    && !headers_sent()) {
    setcookie(SCRABBLE_SHORT_WORDS_DEBUG_COOKIE, $forceShortWordsRequest, [
        'expires' => $forceShortWordsRequest === '1' ? (time() + 604800) : (time() - 3600),
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[SCRABBLE_SHORT_WORDS_DEBUG_COOKIE] = $forceShortWordsRequest;
}

$scrabbleDebugOverrideActive = scrabbleShortWordsDebugOverrideActive(
    $remoteAddr,
    $_COOKIE[SCRABBLE_SHORT_WORDS_DEBUG_COOKIE] ?? null
);
$scrabbleShortWordsEnabled = resolveScrabbleShortWordsEnabled($scrabbleDebugOverrideActive, $scrabbleDate);

// VARIANT SCHEDULER: 7-Day Cycle Calculation
$epochTimestamp = strtotime('2026-05-21 00:00:00 UTC'); 
$daysSinceEpoch = (int) floor((time() - $epochTimestamp) / 86400);

// New weekday-based schedule takes effect from 2026-09-17 onward; earlier dates keep the original cycle.
$scheduleV2CutoverTimestamp = strtotime('2026-09-17 00:00:00 UTC');
// From 2026-10-26 Classic is retired, the week shifts up a day, Boggle moves to Wednesday and Sloggle takes Sunday.
$scheduleV3CutoverTimestamp = strtotime('2026-10-26 00:00:00 UTC');
$isSloggleDay = false;

if (time() >= $scheduleV3CutoverTimestamp) {
  $todayIsoWeekday = (int) gmdate('N', time()); // 1 = Monday ... 7 = Sunday
  $isLookaheadDay = ($todayIsoWeekday === 1); // Monday
  $isBombDay      = ($todayIsoWeekday === 2); // Tuesday
  $isBoggleDay    = ($todayIsoWeekday === 3); // Wednesday
  $isScrabbleDay  = ($todayIsoWeekday === 4); // Thursday
  $isTopUpDay     = ($todayIsoWeekday === 5); // Friday
  $isTetrisDay    = ($todayIsoWeekday === 6); // Saturday
  $isSloggleDay   = ($todayIsoWeekday === 7); // Sunday
  $isCommonDay    = false;                    // retired
} elseif (time() >= $scheduleV2CutoverTimestamp) {
  $todayIsoWeekday = (int) gmdate('N', time()); // 1 = Monday ... 7 = Sunday
  $isBombDay      = ($todayIsoWeekday === 3); // Wednesday
  $isScrabbleDay  = ($todayIsoWeekday === 4); // Thursday
  $isLookaheadDay = ($todayIsoWeekday === 2); // Tuesday
  $isCommonDay    = false;                    // retired
  $isTetrisDay    = ($todayIsoWeekday === 6); // Saturday
  $isBoggleDay    = ($todayIsoWeekday === 7); // Sunday
  $isTopUpDay     = ($todayIsoWeekday === 5); // Friday
  // Monday (1) has no flag set and falls through to Classic.
} else {
  // Legacy cycle logic, kept so historical days before the rollout are unaffected.
  $isBombDay      = ($daysSinceEpoch > 0 && $daysSinceEpoch % 7 === 0);       // Day 0
  $isScrabbleDay  = ($daysSinceEpoch > 0 && ($daysSinceEpoch - 1) % 7 === 0); // Day 1
  $isLookaheadDay = ($daysSinceEpoch > 0 && ($daysSinceEpoch - 2) % 7 === 0); // Day 2
  $isCommonDay    = false;                                                    // Day 3 retired
  $isTetrisDay    = ($daysSinceEpoch > 0 && ($daysSinceEpoch - 4) % 7 === 0); // Day 4
  $isBoggleDay    = ($daysSinceEpoch > 0 && ($daysSinceEpoch - 6) % 7 === 0); // Day 6 only
  $isTopUpDay     = ($daysSinceEpoch > 0 && ($daysSinceEpoch - 3) % 7 === 0); // Day 3
}

// DEV OVERRIDES: Strict Input Validation
$rawQuery = (string)($_SERVER['QUERY_STRING'] ?? '');
if ($rawQuery === '') {
  $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
  $requestQuery = parse_url($requestUri, PHP_URL_QUERY);
  $rawQuery = is_string($requestQuery) ? $requestQuery : '';
}
if ($rawQuery === '') {
  $referrer = (string)($_SERVER['HTTP_REFERER'] ?? '');
  $referrerQuery = parse_url($referrer, PHP_URL_QUERY);
  $rawQuery = is_string($referrerQuery) ? $referrerQuery : '';
}
parse_str($rawQuery, $queryParams);
$rawRequestedMode = $queryParams['mode'] ?? $queryParams[''] ?? '';
if (!is_string($rawRequestedMode)) {
  $getMode = $_GET['mode'] ?? $_GET[''] ?? '';
  $rawRequestedMode = is_string($getMode) ? $getMode : '';
}
$requestedMode = is_string($rawRequestedMode) ? trim($rawRequestedMode) : '';
if ($requestedMode === '' && $rawQuery === '=boggle') {
  $requestedMode = 'boggle';
}

if ($requestedMode !== '') {
  $mode = $requestedMode;
  if ($mode === 'classic') {
    $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = false;
  } elseif ($mode === 'bomb') {
      $isBombDay = true; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = false;
    } elseif ($mode === 'lookahead') {
      $isBombDay = false; $isLookaheadDay = true; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = false;
    } elseif ($mode === 'scrabble') {
      $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = true; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = false;
    } elseif ($mode === 'mfd' || $mode === 'common') {
      $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = true; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = false;
    } elseif ($mode === 'tetris') {
      $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = true; $isBoggleDay = false; $isTopUpDay = false;
    } elseif ($mode === 'boggle') {
      $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = true; $isTopUpDay = false;
    } elseif ($mode === 'topup') {
      $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = true;
    } elseif ($mode === 'sloggle') {
      $isBombDay = false; $isLookaheadDay = false; $isScrabbleDay = false; $isCommonDay = false; $isTetrisDay = false; $isBoggleDay = false; $isTopUpDay = false; $isSloggleDay = true;
    }
    if (in_array($mode, ['classic', 'bomb', 'lookahead', 'scrabble', 'mfd', 'common', 'tetris', 'boggle', 'topup'], true)) {
      $isSloggleDay = false;
    }
}

if ($isBoggleDay) {
    header('Location: boggle.php' . (($_GET['nudge'] ?? null) === '1' ? '?nudge=1' : ''), true, 302);
    exit;
}

if ($isSloggleDay) {
    header('Location: sloggle.php' . (($_GET['nudge'] ?? null) === '1' ? '?nudge=1' : ''), true, 302);
    exit;
}

$modeDisplayName = 'Classic';
if ($isBombDay) {
    $modeDisplayName = 'Bomb';
} elseif ($isScrabbleDay) {
    $modeDisplayName = 'Scrabble';
} elseif ($isLookaheadDay) {
    $modeDisplayName = 'Lookahead';
} elseif ($isCommonDay) {
    $modeDisplayName = 'My First Dictionary';
} elseif ($isTetrisDay) {
  $modeDisplayName = 'Tetris';
} elseif ($isTopUpDay) {
  $modeDisplayName = 'Top Up';
}

$leaderboardHeading = $isCommonDay ? "TODAY'S MFD HIGH SCORES" : ($isTopUpDay ? "TODAY'S TOP UP HIGH SCORES" : "TODAY'S HIGH SCORES");

// Single source of truth for the version shown in the footer and the help screen.
$appVersion = '1.5.3';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="manifest" href="manifest.webmanifest">
  <title>Word Square - <?= htmlspecialchars($modeDisplayName, ENT_QUOTES, 'UTF-8') ?></title>
  <link rel="icon" type="image/png" href="favicon.png">
  <link rel="apple-touch-icon" href="favicon.png">

  <link rel="stylesheet" href="<?= autoVer('css/base.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/layout.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/board.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/modals.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/leaderboard.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/effects.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/opening.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/responsive.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/tryit.css') ?>">
  <link rel="stylesheet" href="<?= autoVer('css/tetris.css') ?>">
  
  <?php if ($isBombDay): ?>
  <link rel="stylesheet" href="<?= autoVer('css/bomb.css') ?>">
  <?php endif; ?>

  <?php if ($isScrabbleDay): ?>
  <link rel="stylesheet" href="<?= autoVer('css/scrabble.css') ?>">
  <?php endif; ?>
  
  <script>
    // Pass PHP state to JS securely
    window.GAME_CONFIG = {
        isBombDay: <?= json_encode($isBombDay) ?>,
        isLookaheadDay: <?= json_encode($isLookaheadDay) ?>,
      isScrabbleDay: <?= json_encode($isScrabbleDay) ?>,
      scrabbleShortWordsEnabled: <?= json_encode($scrabbleShortWordsEnabled) ?>,
      isCommonDay: <?= json_encode($isCommonDay) ?>,
      isTetrisDay: <?= json_encode($isTetrisDay) ?>,
      isTopUpDay: <?= json_encode($isTopUpDay) ?>,
      modeDisplayName: <?= json_encode($modeDisplayName) ?>,
      appVersion: <?= json_encode($appVersion) ?>,
      scrabbleSpecialSquares: <?= json_encode($dailyScrabbleLayout) ?>
    };
  </script>

  <style>
    .back-arrow {
      position: absolute;
      top: 20px;
      left: 20px;
      font-size: 32px;
      color: #ffffff;
      cursor: pointer;
      font-weight: bold;
      z-index: 10;
      transition: color 0.2s, transform 0.2s;
      font-family: inherit;
    }
    .back-arrow:hover {
      color: var(--highlight, #fde047);
      transform: scale(1.1);
    }
    #best-board-modal #best-grid {
      width: min(80vw, 320px);
      height: min(80vw, 320px);
      margin: 20px auto;
      display: grid;
      grid-template-columns: repeat(5, 1fr);
      grid-template-rows: repeat(5, 1fr);
      gap: 5px;
    }
    #best-board-modal #best-grid .grid-cell {
      width: 100%;
      height: 100%;
      font-size: min(6vw, 24px);
      display: flex;
      justify-content: center;
      align-items: center;
    }
  </style>
</head>
<body>
  <div id="loading-screen">
    <div class="spinner"></div>
    <h2>Loading Game Engine...</h2>
  </div>

  <div id="winner-overlay" class="winner-overlay" style="display: none;">
    <div class="winner-card">
      <h1 class="winner-title">YESTERDAY'S CHAMPION</h1>
      <div class="winner-rule" aria-hidden="true"></div>
      <div id="winner-initials" class="winner-initials"></div>
      <p id="winner-score" class="winner-score"></p>
      <div id="winner-actions" class="winner-actions">
        <button id="winner-scores-btn" class="winner-btn" type="button">Yesterday's high scores</button>
        <button id="winner-play-btn" class="winner-btn winner-play-arrow" type="button" aria-label="Continue to today's game">&#10095;</button>
      </div>
      <div id="winner-scores-panel" class="winner-scores-panel" hidden>
        <h2 id="winner-scores-title" class="winner-scores-title"></h2>
        <ol id="winner-scores-list" class="winner-scores-list"></ol>
        <button id="winner-scores-close" class="winner-btn" type="button">Close</button>
      </div>
    </div>
  </div>

  <button class="arcade-btn mini-btn help-fab" id="open-help-btn" data-help-open="1" type="button" aria-label="Open help">HELP</button>

  <div id="opening-screen" class="opening-screen" style="display:none;">
    <h1 id="opening-title" style="color:var(--highlight); margin-bottom:20px; font-size:clamp(24px, 5vw, 36px); text-align:center;"><?= htmlspecialchars($leaderboardHeading, ENT_QUOTES, 'UTF-8') ?></h1>
    <?php if ($isScrabbleDay && scrabbleScoringChangeNoticeEnabled($scrabbleDate)): ?>
    <p class="scrabble-change-notice"><strong>SCRABBLE RULES REVISED</strong><br>Only 5-letter words score again. 3- and 4-letter words no longer score.</p>
    <?php elseif ($isScrabbleDay && $scrabbleDebugOverrideActive && $scrabbleShortWordsEnabled): ?>
    <p class="scrabble-change-notice"><strong>SCRABBLE SCORING (DEBUG PREVIEW)</strong><br>3- and 4-letter words also score. On the same tiles, only the longer word scores.</p>
    <?php endif; ?>
    <div class="grid-container opening-grid" id="opening-grid">
      </div>
    <?php if ($isTopUpDay): ?>
    <p class="topup-opening-rules">5-letter words score 20 pts but you must click them to collect — doing so clears them from the board.</p>
    <?php endif; ?>
    <div class="play-button-container" id="play-btn-tiles">
      <div class="grid-cell play-tile">P</div>
      <div class="grid-cell play-tile">L</div>
      <div class="grid-cell play-tile">A</div>
      <div class="grid-cell play-tile">Y</div>
    </div>
  </div>

  <div class="top-bar<?= $isTetrisDay ? ' tetris-mode' : '' ?>">
    <?php if ($isTetrisDay): ?>
    <div class="tetris-status-group">
      <div class="score-stack">
        <div id="score">0</div>
      </div>
      <div id="tetris-clock" class="tetris-clock" aria-live="polite" aria-atomic="true" aria-label="Time remaining">
        <span id="tetris-clock-value" class="tetris-clock-value">10.0s</span>
      </div>
    </div>
    <?php endif; ?>

    <div id="left-header" title="Click to open wildcard picker">
      <span id="header-label">Next:</span>

      <?php if ($isTetrisDay): ?>
      <div id="tetris-active-tile" class="tetris-active-tile" aria-live="polite" aria-label="Active tile"></div>
      <?php endif; ?>

      <!-- Classic / Lookahead Queue -->
      <div id="queue-container" class="queue-container">
        <span id="next-letter"></span>
        <span class="queued-letter" id="queue-1"></span>
        <span class="queued-letter" id="queue-2"></span>
      </div>

      <!-- Scrabble Tray -->
      <div id="scrabble-tray" class="scrabble-tray" style="display: none;">
        <div class="tray-cell" data-index="0"></div>
        <div class="tray-cell" data-index="1"></div>
        <div class="tray-cell" data-index="2"></div>
        <div class="tray-cell" data-index="3"></div>
        <div class="tray-cell" data-index="4"></div>
      </div>

    </div>
    <?php if (!$isTetrisDay): ?>
    <div class="score-stack">
      <div class="score-meta-row">
        <div id="mode-badge" class="mode-badge"><?= htmlspecialchars(strtoupper($modeDisplayName), ENT_QUOTES, 'UTF-8') ?></div>
        <button class="top-help-btn" id="open-help-btn-top" data-help-open="1" type="button" aria-label="Open help">?</button>
      </div>
      <div id="score">0</div>
    </div>
    <?php endif; ?>
  </div>

  <div id="tetris-drop-row" class="tetris-drop-row" aria-label="Drop row">
    <button class="drop-slot" type="button" data-col="0" aria-label="Drop into column 1"></button>
    <button class="drop-slot" type="button" data-col="1" aria-label="Drop into column 2"></button>
    <button class="drop-slot" type="button" data-col="2" aria-label="Drop into column 3"></button>
    <button class="drop-slot" type="button" data-col="3" aria-label="Drop into column 4"></button>
    <button class="drop-slot" type="button" data-col="4" aria-label="Drop into column 5"></button>
  </div>

  <div class="grid-container" id="grid">
    <?php if ($isTetrisDay): ?>
    <div class="overlay-modal" id="go-gate-modal" role="dialog" aria-modal="true" aria-label="Start round gate">
      <button id="go-start-btn" class="go-octagon-btn" type="button" aria-label="Start game">GO</button>
      <div class="go-gate-hint">Press GO to start this round.</div>
    </div>
    <?php endif; ?>

    <div class="alphabet-modal" id="alphabet-modal"></div>

    <div class="overlay-modal" id="highscore-entry-modal">
      <h2 style="margin-top:0; color:var(--highlight);">GAME OVER</h2>
      <div style="font-size:20px; margin-bottom:25px;">
        Final Score: <strong id="final-score-display" style="color:var(--highlight)">0</strong>
      </div>

      <div id="daily-save-section">
        <div class="initials-wrapper">
          <input type="text" id="hidden-initials" class="hidden-initials-input" maxlength="3" autocomplete="off">
          <div class="initial-tile" id="init-tile-1"></div>
          <div class="initial-tile" id="init-tile-2"></div>
          <div class="initial-tile" id="init-tile-3"></div>
        </div>
        <button class="arcade-btn" id="submit-score-btn">SAVE SCORE</button>
      </div>

      <div id="non-daily-section" hidden style="margin-top:15px;">
        <p style="color:#ffcccc; font-size:14px; margin-bottom:20px; max-width:250px;">
          Daily Challenge Mode was disabled.<br>Score will not be saved.
        </p>
        <button class="arcade-btn" id="skip-to-leaderboard-btn">VIEW LEADERBOARD</button>
      </div>
    </div>

    <div class="overlay-modal" id="leaderboard-modal">
      <h3 id="leaderboard-title" style="margin-top:0; color:var(--highlight);"><?= htmlspecialchars($leaderboardHeading, ENT_QUOTES, 'UTF-8') ?></h3>
      <ul class="leaderboard-list" id="leaderboard-list"></ul>
      <div class="audit-link-container" style="text-align: center; padding-top: 15px; margin-top: 15px; border-top: 1px solid rgba(255, 255, 255, 0.2); width: 100%;">
        <a href="audit.php" target="_blank" style="color: var(--highlight); opacity: 0.8; text-decoration: none; transition: opacity 0.2s;" onmouseenter="this.style.opacity='1'" onmouseleave="this.style.opacity='0.8'">View Today's Game Log</a>
      </div>
      <div class="overlay-actions">
        <button class="arcade-btn" id="play-again-btn">PLAY AGAIN</button>
      </div>
    </div>

    <div class="overlay-modal" id="topup-opening-modal" style="display: none;">
      <div class="topup-opening-content">
        <h2>TOP UP: CLEAR TO SURVIVE</h2>
        <p>
          Keep clearing space to stay in the game.
        </p>
        <p>
          <strong style="color: #ffd700;">5-LETTER WORDS:</strong> Click highlighted words for 20 points and remove their tiles.
        </p>
        <p>
          <strong style="color: #aaa;">3 &amp; 4-LETTER WORDS:</strong> Score 1 and 5 points automatically, but their tiles remain.
        </p>
        <p style="color: #aaa;">
          <strong>GAME OVER:</strong> The board is full and no highlighted 5-letter words remain.
        </p>
      </div>
      <div class="overlay-actions">
        <button class="arcade-btn" id="topup-start-btn" type="button">START GAME</button>
      </div>
    </div>

    <div class="overlay-modal" id="best-board-modal">
      <div id="back-to-leaderboard-btn" class="back-arrow" title="Back to Leaderboard">&#8592;</div>
      <h2 id="board-viewer-title" class="board-title top-score-mode" style="margin-top:0; padding: 0 40px;">🏆 #1 BOARD 🏆</h2>
      <div id="board-score-line" class="board-score-line top-score-mode">
        Score <strong id="best-board-score" class="glow-gold"></strong> by
        <strong id="best-board-initials" style="color:var(--highlight)"></strong>
      </div>
      <div class="grid-container" id="best-grid" style="pointer-events:none; opacity:1;"></div>
      <ul id="best-board-score-breakdown" class="score-breakdown-list" hidden></ul>
    </div>

    <div class="overlay-modal" id="help-modal" role="dialog" aria-modal="true" aria-labelledby="help-modal-title">
      <h2 id="help-modal-title" style="margin-top:0; color:var(--highlight);">HOW TO PLAY</h2>
      <div id="help-content" class="help-content"></div>
      <div class="overlay-actions">
        <button class="arcade-btn" id="close-help-btn" type="button">CLOSE</button>
      </div>
    </div>
  </div>

  <?php if ($isTetrisDay): ?>
  <div class="tetris-bomb-strip" aria-label="Bombs remaining">
    <div id="tetris-bomb-indicator" class="tetris-bomb-indicator" aria-label="Bombs remaining">
      <span class="tetris-bomb-icon" data-bomb-index="0" aria-hidden="true"></span>
      <span class="tetris-bomb-icon" data-bomb-index="1" aria-hidden="true"></span>
      <span class="tetris-bomb-icon" data-bomb-index="2" aria-hidden="true"></span>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!$isTetrisDay): ?>
  <div id="try-it-panel" class="try-it-panel" role="group" aria-label="Try words">
    <div class="try-it-top">
      <div class="try-it-header">TRY IT!</div>
      <button id="try-it-clear-btn" class="try-it-clear-btn" type="button" aria-label="Clear TRY IT letters">CLEAR</button>
    </div>

    <div class="try-row" id="try-forward-row">
      <div class="try-row-head">
        <span class="try-row-label">Forward</span>
        <span id="try-forward-status" class="try-row-status" aria-live="polite">Type 3-5 letters</span>
      </div>
      <div class="try-tiles" id="try-forward-tiles" aria-label="Forward word preview"></div>
    </div>

    <div class="try-row" id="try-reverse-row">
      <div class="try-row-head">
        <span class="try-row-label">Mirror (Reverse)</span>
        <span id="try-reverse-status" class="try-row-status" aria-live="polite">Type 3-5 letters</span>
      </div>
      <div class="try-tiles" id="try-reverse-tiles" aria-label="Reverse word preview"></div>
    </div>

    <div class="try-it-hint" id="try-it-hint">Tap here and type letters. Backspace deletes, Enter closes the keyboard.</div>

    <input id="try-it-input" class="try-it-input" type="text" inputmode="text" enterkeyhint="done" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" maxlength="5" aria-label="Type up to 5 letters to test dictionary words">
  </div>
  <?php endif; ?>

  <div class="version-tag">Version <?= htmlspecialchars($appVersion, ENT_QUOTES, 'UTF-8') ?></div>

  <script src="<?= autoVer('js/state.js') ?>" defer></script>
  <script src="<?= autoVer('js/first-go.js') ?>" defer></script>
  <script src="<?= autoVer('js/utils.js') ?>" defer></script>
  <script src="<?= autoVer('js/render.js') ?>" defer></script>
  <script src="<?= autoVer('js/gameplay.js') ?>" defer></script>
  
  <?php if ($isBombDay): ?>
  <script src="<?= autoVer('js/gameplay-bomb.js') ?>" defer></script>
  <?php endif; ?>

  <?php if ($isScrabbleDay): ?>
  <script src="<?= autoVer('js/gameplay-scrabble.js') ?>" defer></script>
  <?php endif; ?>

  <?php if ($isLookaheadDay): ?>
  <script src="<?= autoVer('js/gameplay-lookahead.js') ?>" defer></script>
  <?php endif; ?>

  <?php if ($isCommonDay): ?>
  <script src="<?= autoVer('js/gameplay-common.js') ?>" defer></script>
  <?php endif; ?>

  <?php if ($isTetrisDay): ?>
  <script src="<?= autoVer('js/gameplay-tetris.js') ?>" defer></script>
  <?php endif; ?>

  <?php if (!empty($isTopUpDay)): ?>
  <script src="<?= autoVer('js/gameplay-topup.js') ?>" defer></script>
  <?php endif; ?>
  
  <script src="<?= autoVer('js/nudges.js') ?>" defer></script>
  <script src="<?= autoVer('js/leaderboard.js') ?>" defer></script>
  <script src="<?= autoVer('js/ai.js') ?>" defer></script>
  <script src="<?= autoVer('js/startup.js') ?>" defer></script>
  <script src="<?= autoVer('js/try-it.js') ?>" defer></script>
  <script src="<?= autoVer('js/topup-opening.js') ?>" defer></script>
  <script src="<?= autoVer('js/events.js') ?>" defer></script>
</body>
</html>
