<?php
declare(strict_types=1);

function autoVer(string $url): string
{
    $path = __DIR__ . '/' . $url;
    return $url . '?v=' . (file_exists($path) ? filemtime($path) : time());
}

// sloggle.php sets $boggleVariant before including this file; direct visits are plain Boggle.
$isSloggle = isset($boggleVariant) && $boggleVariant === 'sloggle';
$variantId = $isSloggle ? 'sloggle' : 'boggle';
$variantName = $isSloggle ? 'Sloggle' : 'Boggle';
$roundMinutes = $isSloggle ? 5 : 3;
$roundWords = $isSloggle ? 'five-minute' : 'three-minute';
$variantConfig = [
    'variant' => $variantId,
    'name' => $variantName,
    'seconds' => $roundMinutes * 60,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="apple-touch-icon" href="favicon.png">
  <title>Word Square - <?= $isSloggle ? 'Sloggle (Slow Boggle)' : 'Boggle' ?></title>
  <link rel="stylesheet" href="<?= htmlspecialchars(autoVer('css/base.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(autoVer('css/board.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(autoVer('css/leaderboard.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(autoVer('css/modals.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(autoVer('css/effects.css'), ENT_QUOTES, 'UTF-8') ?>">
  <link rel="stylesheet" href="<?= htmlspecialchars(autoVer('css/boggle.css'), ENT_QUOTES, 'UTF-8') ?>">
</head>
<body class="boggle-page<?= $isSloggle ? ' sloggle-page' : '' ?>">
  <main class="boggle-app">
<?php if ($isSloggle): ?>
    <div class="sloggle-banner" role="note">
      <span class="sloggle-banner-name">SLOGGLE</span>
      <span class="sloggle-banner-sub">SLOW BOGGLE &middot; 5 MINUTES PER ROUND</span>
    </div>
<?php endif; ?>
    <header class="boggle-header">
      <div>
        <div class="boggle-label"><?= htmlspecialchars(strtoupper($variantName), ENT_QUOTES, 'UTF-8') ?></div>
        <div id="boggle-round"><span>ROUND</span><span id="round-val">1</span><span>OF</span><span>3</span></div>
      </div>
      <div>
        <div class="boggle-label">CUMULATIVE</div>
        <output id="boggle-score">0</output>
      </div>
      <button id="boggle-timer" type="button" aria-label="Open detailed high scores" title="Open detailed high scores">
        <span class="boggle-label">TIME</span>
        <span class="boggle-timer-value">
          <span id="timer-min" class="mini-tile header-tile"><?= $roundMinutes ?></span>
          <span class="timer-separator" aria-hidden="true">:</span>
          <span id="timer-sec1" class="mini-tile header-tile">0</span>
          <span id="timer-sec2" class="mini-tile header-tile">0</span>
        </span>
      </button>
      <button id="boggle-help-button" class="arcade-btn mini-btn boggle-help-button" type="button" aria-label="Open <?= htmlspecialchars($variantName, ENT_QUOTES, 'UTF-8') ?> help" title="Help">?</button>
    </header>
    <div class="boggle-max-bar is-idle" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="Score progress towards the maximum for boards played so far">
      <div class="boggle-max-bar-track">
        <div id="boggle-max-bar-fill" class="boggle-max-bar-fill"></div>
      </div>
      <span id="boggle-max-badge" class="boggle-max-badge" aria-hidden="true"></span>
    </div>
    <section class="boggle-preview" aria-label="Current word">
      <div class="boggle-preview-row">
        <div id="boggle-preview-tiles" class="boggle-preview-tiles"></div>
        <div class="boggle-controls">
          <button id="boggle-backspace" class="arcade-btn mini-btn boggle-icon-button" type="button" aria-label="Remove last tile" title="Remove last tile">&#9003;</button>
          <button id="boggle-clear" class="arcade-btn mini-btn mini-btn-warn boggle-icon-button" type="button" aria-label="Clear word" title="Clear word">&#215;</button>
        </div>
      </div>
      <p id="boggle-status" role="status" aria-live="polite">Loading British English dictionary...</p>
      <p class="boggle-swipe-hint">Swipe right on the board to clear.</p>
    </section>
    <section id="boggle-grid" class="grid-container boggle-grid" aria-label="Boggle letter board">
      <section id="boggle-summary" class="boggle-summary" hidden aria-live="polite"></section>
      <section id="boggle-help-modal" class="boggle-help-modal" hidden aria-modal="true" aria-label="Boggle rules">
        <h2>HOW TO PLAY</h2>
        <ul>
          <li><strong>Help Version:</strong> v1.2</li>
          <li><strong>Dictionary:</strong> dict_en_v17</li>
          <li>General English dictionary. Proper nouns, offensive entries, and non-game words are filtered out.</li>
          <li>UK spellings are normalised: COLOUR, ORGANISE, THEATRE.</li>
          <li>Play three <?= $roundWords ?> rounds on 5x5 boards.</li>
          <li>Join touching tiles horizontally, vertically, or diagonally. Do not reuse a tile.</li>
          <li>Words need at least four letters: 4 = 1, 5 = 2, 6 = 3, 7 = 5, 8+ = 11 points.</li>
          <li>Desktop: click the first tile, glide through the path, then click the final tile.</li>
          <li>Mobile: tap the final selected tile again to submit.</li>
          <li>The first tile is green while a desktop path is active; the final clicked tile is gold.</li>
          <li>Backspace removes one tile. Swipe right across the board on mobile, press Escape on desktop, or use X to clear the full selection.</li>
          <li>Invalid words show red outlines. Already-found words show yellow outlines. Tap a highlighted tile to clear the rejected path; on mobile, tapping an unhighlighted tile starts a new word.</li>
<?php if ($isSloggle): ?>
          <li>Sloggle is Slow Boggle: the same rules as Boggle with five minutes per round. It has its own boards and its own high scores.</li>
<?php endif; ?>
          <li>Every player receives the same three daily boards.</li>
        </ul>
        <button id="boggle-close-help" class="arcade-btn" type="button">CLOSE</button>
      </section>
      <section id="boggle-shame-modal" class="boggle-help-modal boggle-shame-modal" hidden aria-modal="true" aria-live="assertive" aria-label="Combination-guessing warning">
        <p id="boggle-shame-text"></p>
        <button id="boggle-shame-ok" class="arcade-btn" type="button" hidden>OK</button>
      </section>
    </section>
    <section class="boggle-found" aria-labelledby="boggle-found-title">
      <h2 id="boggle-found-title">WORDS FOUND</h2>
      <ul id="boggle-found-list"></ul>
    </section>
  </main>
  <script>window.BOGGLE_CONFIG = <?= json_encode($variantConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
  <script src="<?= htmlspecialchars(autoVer('js/first-go.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script src="<?= htmlspecialchars(autoVer('js/nudges.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
  <script src="<?= htmlspecialchars(autoVer('js/boggle.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
</body>
</html>
