const BURST_DURATION = 3000;

function triggerMiniWinnerBurst() {
  const centerX = window.innerWidth / 2;
  const centerY = window.innerHeight / 2;
  const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
  const maxDim = Math.max(window.innerWidth, window.innerHeight);
  const fragment = document.createDocumentFragment();
  for (let i = 0; i < 150; i++) {
    const p = document.createElement('div');
    p.className = 'particle mega-burst' + (Math.random() > 0.5 ? ' alt' : '');
    p.textContent = alphabet[Math.floor(Math.random() * alphabet.length)];
    p.style.left = centerX + 'px';
    p.style.top = centerY + 'px';
    const angle = Math.random() * Math.PI * 2;
    const distance = 100 + Math.random() * (maxDim * 0.6);
    p.style.setProperty('--tx', Math.cos(angle) * distance + 'px');
    p.style.setProperty('--ty', Math.sin(angle) * distance + 'px');
    p.style.setProperty('--rot', (Math.random() - 0.5) * 720 + 'deg');
    fragment.appendChild(p);
    setTimeout(() => p.remove(), BURST_DURATION);
  }
  document.body.appendChild(fragment);
}

const WINNER_MODE_NAMES = {
  classic: 'Classic',
  bomb: 'Bomb',
  scrabble: 'Scrabble',
  lookahead: 'Lookahead',
  topup: 'Top Up',
  tetris: 'Tetris',
  boggle: 'Boggle',
  sloggle: 'Sloggle'
};

/**
 * Fetch yesterday's top scores. Only initials and scores are returned, so the
 * table has no per-game detail to click through to.
 */
async function fetchYesterdaysScores() {
  const response = await fetch('validate.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'get_yesterdays_scores' })
  });
  if (!response.ok) throw new Error('Unable to load yesterday\'s scores.');
  const data = await response.json();
  return {
    mode: typeof data.mode === 'string' ? data.mode : '',
    scores: Array.isArray(data.scores) ? data.scores : []
  };
}

function renderYesterdaysScores(data) {
  const title = document.getElementById('winner-scores-title');
  const list = document.getElementById('winner-scores-list');
  if (!title || !list) return;

  const modeName = WINNER_MODE_NAMES[data.mode] || '';
  title.textContent = modeName ? 'YESTERDAY\'S ' + modeName.toUpperCase() + ' SCORES' : 'YESTERDAY\'S SCORES';
  list.replaceChildren();

  if (data.scores.length === 0) {
    const empty = document.createElement('li');
    empty.className = 'winner-scores-empty';
    empty.textContent = 'No scores.';
    list.appendChild(empty);
    return;
  }

  const markers = typeof window.WSFirstGo !== 'undefined' ? window.WSFirstGo.markersFor(data.scores) : [];

  data.scores.forEach((entry, index) => {
    const item = document.createElement('li');
    const initials = String(entry.initials || '---').substring(0, 3);
    const rank = document.createElement('span');
    rank.className = 'winner-scores-rank';
    rank.textContent = (index + 1) + '.';
    const name = document.createElement('span');
    name.className = 'winner-scores-name';
    name.textContent = initials;
    const marker = document.createElement('span');
    marker.className = 'winner-scores-marker';
    marker.textContent = markers[index] || '';
    const score = document.createElement('span');
    score.className = 'winner-scores-value';
    score.textContent = String(Number(entry.score) || 0);
    item.append(rank, name, marker, score);
    list.appendChild(item);
  });

  if (markers.some(marker => marker !== '')) {
    const legend = document.createElement('li');
    legend.className = 'winner-scores-empty winner-scores-legend';
    legend.textContent = window.WSFirstGo.legend;
    list.appendChild(legend);
  }
}

/**
 * Show yesterday's champion and wait. The player can open yesterday's high
 * score table, close it again, and press the arrow to go on to today's game.
 */
function showWinnerOverlay(initials, score) {
  const overlay = document.getElementById('winner-overlay');
  const initialsBox = document.getElementById('winner-initials');
  const scoreBox = document.getElementById('winner-score');
  const actions = document.getElementById('winner-actions');
  const scoresBtn = document.getElementById('winner-scores-btn');
  const playBtn = document.getElementById('winner-play-btn');
  const panel = document.getElementById('winner-scores-panel');
  const closeBtn = document.getElementById('winner-scores-close');
  const title = overlay ? overlay.querySelector('.winner-title') : null;

  if (!overlay || !initialsBox || !actions || !scoresBtn || !playBtn || !panel || !closeBtn || !title) return;

  initialsBox.textContent = initials;
  if (scoreBox) {
    scoreBox.textContent = Number.isFinite(Number(score)) && score !== null ? 'Score: ' + Number(score) : '';
  }

  const showMain = () => {
    panel.hidden = true;
    title.hidden = false;
    initialsBox.hidden = false;
    if (scoreBox) scoreBox.hidden = false;
    actions.hidden = false;
  };

  const showTable = () => {
    title.hidden = true;
    initialsBox.hidden = true;
    if (scoreBox) scoreBox.hidden = true;
    actions.hidden = true;
    panel.hidden = false;
  };

  scoresBtn.onclick = async () => {
    const list = document.getElementById('winner-scores-list');
    const heading = document.getElementById('winner-scores-title');
    if (heading) heading.textContent = 'YESTERDAY\'S SCORES';
    if (list) {
      const loading = document.createElement('li');
      loading.className = 'winner-scores-empty';
      loading.textContent = 'Loading...';
      list.replaceChildren(loading);
    }
    showTable();
    try {
      renderYesterdaysScores(await fetchYesterdaysScores());
    } catch (err) {
      console.error('Could not load yesterday\'s scores', err);
      if (list) {
        const failed = document.createElement('li');
        failed.className = 'winner-scores-empty';
        failed.textContent = 'Unable to load scores.';
        list.replaceChildren(failed);
      }
    }
  };

  closeBtn.onclick = showMain;

  playBtn.onclick = () => {
    overlay.classList.remove('active');
    setTimeout(() => { overlay.style.display = 'none'; }, 500);
  };

  showMain();
  overlay.style.display = 'flex';

  // Force a browser reflow to guarantee CSS transitions fire
  void overlay.offsetWidth;
  overlay.classList.add('active');
  triggerMiniWinnerBurst();
}

function updateInitialTiles(value) {
  const normalized = String(value).toUpperCase().replace(/[^A-Z]/g, '').substring(0, 3);
  const t1 = document.getElementById('init-tile-1');
  const t2 = document.getElementById('init-tile-2');
  const t3 = document.getElementById('init-tile-3');
  if (t1) t1.textContent = normalized[0] || '';
  if (t2) t2.textContent = normalized[1] || '';
  if (t3) t3.textContent = normalized[2] || '';
}

function focusInitialsInput() {
  const initialsInput = document.getElementById('hidden-initials');
  if (!initialsInput) return;
  initialsInput.focus();
  setTimeout(() => {
    if (initialsInput) initialsInput.focus();
  }, 50);
}

// Wrap the entire boot sequence to guarantee DOM and State are 100% loaded
document.addEventListener('DOMContentLoaded', async () => {
  
  // 1. Safely bind event listeners by fetching elements directly
  const localInitialsInput = document.getElementById('hidden-initials');
  const initialsWrapper = document.querySelector('.initials-wrapper');

  const setWrapperFocusState = (isFocused) => {
    if (!initialsWrapper) return;
    initialsWrapper.classList.toggle('focused', isFocused);
  };

  if (localInitialsInput) {
    localInitialsInput.addEventListener('input', (e) => {
      const val = e.target.value.toUpperCase().replace(/[^A-Z]/g, '').substring(0, 3);
      e.target.value = val;
      updateInitialTiles(val);
    });

    localInitialsInput.addEventListener('focus', () => setWrapperFocusState(true));
    localInitialsInput.addEventListener('blur', () => setWrapperFocusState(false));
    localInitialsInput.addEventListener('paste', (event) => {
      event.preventDefault();
      const pasted = (event.clipboardData || window.clipboardData).getData('text').toUpperCase().replace(/[^A-Z]/g, '').substring(0, 3);
      localInitialsInput.value = pasted;
      localInitialsInput.dispatchEvent(new Event('input', { bubbles: true }));
    });

    if (initialsWrapper) {
      initialsWrapper.setAttribute('tabindex', '0');
      initialsWrapper.setAttribute('role', 'textbox');
      initialsWrapper.setAttribute('aria-label', 'Enter your initials');
      initialsWrapper.addEventListener('click', focusInitialsInput);
      initialsWrapper.addEventListener('touchstart', focusInitialsInput);
      initialsWrapper.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          focusInitialsInput();
        }
      });
    }

    document.addEventListener('keydown', (event) => {
      const highscoreModal = document.getElementById('highscore-entry-modal');
      if (!highscoreModal || !highscoreModal.classList.contains('active')) return;
      if (!localInitialsInput) return;

      if (/^[a-zA-Z]$/.test(event.key)) {
        event.preventDefault();
        const nextValue = (localInitialsInput.value + event.key.toUpperCase()).substring(0, 3);
        localInitialsInput.value = nextValue;
        localInitialsInput.dispatchEvent(new Event('input', { bubbles: true }));
        focusInitialsInput();
      } else if (event.key === 'Backspace') {
        event.preventDefault();
        localInitialsInput.value = localInitialsInput.value.slice(0, -1);
        localInitialsInput.dispatchEvent(new Event('input', { bubbles: true }));
        focusInitialsInput();
      }
    });
  }

  const localNextBtn = document.getElementById('next-letter');
  if (localNextBtn) {
    localNextBtn.addEventListener('click', () => {
      if (localNextBtn.textContent === '?') {
        if (typeof pendingCellIndex !== 'undefined') pendingCellIndex = -1;
        if (typeof updateWildcardModal === 'function') updateWildcardModal();
        const alphaModal = document.getElementById('alphabet-modal');
        if (alphaModal) alphaModal.classList.add('active');
      }
    });
  }

  // 2. Initialize secondary UI grids
  if (typeof setupAlphabetGrid === 'function') {
    setupAlphabetGrid();
  }
  
  // Unconditional assignment for session ID
  sessionId = Math.random().toString(36).substring(2, 15) + Math.random().toString(36).substring(2, 15);
  
  // 3. Perform concurrent API fetches securely
  const fetchOpts = (actionName) => ({
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: actionName })
  });
  let dictData = { words: [] };
  let winnerData = { winner_initials: null };
  let hsData = { highscores: [] };

  try {
    const [dictRes, winnerRes, hsRes] = await Promise.all([
      fetch('validate.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'get_dict',
          mode: typeof getCurrentGameMode === 'function' ? getCurrentGameMode() : 'classic'
        })
      }),
      fetch('validate.php', fetchOpts('get_yesterdays_winner')),
      fetch('validate.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'get_highscores',
          mode: typeof getCurrentGameMode === 'function' ? getCurrentGameMode() : 'classic'
        })
      })
    ]);
    
    // DIAGNOSTIC FIX: Extract raw payload text on failure before UI deadlocks
    if (!dictRes.ok) {
        const txt = await dictRes.text();
        console.error("DIAGNOSTIC 400 get_dict:", txt);
        alert("API ERROR: get_dict returned " + dictRes.status + "\n" + txt);
    } else {
        dictData = await dictRes.json();
    }

    if (!winnerRes.ok) {
        const txt = await winnerRes.text();
        console.error("DIAGNOSTIC 400 get_yesterdays_winner:", txt);
        alert("API ERROR: get_yesterdays_winner returned " + winnerRes.status + "\n" + txt);
    } else {
        winnerData = await winnerRes.json();
    }

    if (!hsRes.ok) {
        const txt = await hsRes.text();
        console.error("DIAGNOSTIC 400 get_highscores:", txt);
        alert("API ERROR: get_highscores returned " + hsRes.status + "\n" + txt);
    } else {
        hsData = await hsRes.json();
    }

  } catch (err) {
    console.error("Fetch phase failed:", err);
    alert("Network Fetch Phase crashed completely. Check console.");
  }

  // 4. Safely populate the global dictionary for scoring logic
  if (dictData && dictData.words && dictData.words.length > 0) {
    if (typeof gameDictionary !== 'undefined') {
      gameDictionary.clear();
      dictData.words.forEach(w => gameDictionary.add(w));
      document.dispatchEvent(new CustomEvent('ws:dictionaryLoaded'));
    }
  } else {
    console.warn("Word Square Engine: Dictionary returned empty.");
  }

  // 5. Pre-fetch and render leaderboard values inside the UI before unveiling screens
  if (hsData && Array.isArray(hsData.highscores)) {
    dailyHighscores = hsData.highscores.map(entry => Number(entry.score)).filter(Number.isFinite);
  }
  if (typeof updateScoreTileColor === 'function') updateScoreTileColor();

  if (typeof loadLeaderboard === 'function') {
      await loadLeaderboard();
  }

    const openingTitleEl = document.getElementById('opening-title');
    if (openingTitleEl && typeof getLeaderboardTitleText === 'function') {
      openingTitleEl.innerText = getLeaderboardTitleText();
    }

  // 6. Initialize the main game state safely
  // Top Up shows a rules modal before calling initGame, so skip it here for that mode
  const isTopUpMode = window.GAME_CONFIG && window.GAME_CONFIG.isTopUpDay;
  if (!isTopUpMode) {
    try {
      if (typeof initGame === 'function') initGame();
    } catch (e) {
      console.error("initGame failed:", e);
    }
  }
  
  // SEQUENCE ENFORCEMENT: Only drop the loading mask here
  const loadingScreen = document.getElementById('loading-screen');
  if (loadingScreen) {
    loadingScreen.style.display = 'none';
  }

  if (winnerData && winnerData.winner_initials && new URLSearchParams(location.search).get('nudge') !== '1') {
    showWinnerOverlay(winnerData.winner_initials, winnerData.score);
  }

  // 7. Build the Opening Screen safely
  const openingScreen = document.getElementById('opening-screen');
  const openingGrid = document.getElementById('opening-grid');
  if (openingScreen && openingGrid) {
    window.WSNudges?.showManage(openingScreen);
    openingGrid.innerHTML = '';
    let highscores = (hsData && Array.isArray(hsData.highscores)) ? hsData.highscores : [];
    const openingMarkers = typeof window.WSFirstGo !== 'undefined' ? window.WSFirstGo.markersFor(highscores) : [];
    
    if (highscores.length > 0) {
      for (let r = 0; r < 8; r++) {
        const scoreData = highscores[r] || null;
        
        let rankCell = document.createElement('div');
        rankCell.className = 'grid-cell' + (scoreData ? ' filled rank' : '');
        if (r === 0 && scoreData) rankCell.classList.add('top-rank');
        rankCell.textContent = scoreData ? (r + 1).toString() : '';
        openingGrid.appendChild(rankCell);
        let initials = scoreData ? String(scoreData.initials || '---').substring(0,3).padEnd(3, ' ') : '   ';
        for (let i = 0; i < 3; i++) {
          let c = document.createElement('div');
          c.className = 'grid-cell' + (scoreData && initials[i] !== ' ' ? ' filled' : '');
          c.textContent = initials[i] !== ' ' ? initials[i] : '';
          openingGrid.appendChild(c);
        }
        
        let sep = document.createElement('div');
        sep.className = 'grid-cell';
        if (scoreData && openingMarkers[r]) {
          sep.classList.add('first-go-cell');
          sep.textContent = openingMarkers[r];
        }
        openingGrid.appendChild(sep);
        
        let scoreStr = scoreData && scoreData.score != null ? String(scoreData.score).padStart(3, ' ') : '   ';
        if (scoreStr.length > 3) {
          const scoreCell = document.createElement('div');
          scoreCell.className = 'grid-cell filled wide-score';
          scoreCell.textContent = scoreStr;
          openingGrid.appendChild(scoreCell);
          continue;
        }
        for (let i = 0; i < 3; i++) {
          let c = document.createElement('div');
          c.className = 'grid-cell' + (scoreData && scoreStr[i] !== ' ' ? ' filled' : '');
          c.textContent = scoreStr[i] !== ' ' ? scoreStr[i] : '';
          openingGrid.appendChild(c);
        }
      }
    } else {
      // 8. Render "NO SCORES YET" fallback grid
      const noScoresGrid = [
        " ", " ", " ", " ", " ", " ", " ", " ",
        " ", " ", " ", " ", "S", " ", " ", " ",
        " ", " ", " ", " ", "C", " ", " ", " ",
        " ", " ", " ", "N", "O", " ", " ", " ",
        " ", " ", " ", " ", "R", " ", " ", " ",
        " ", " ", " ", "Y", "E", "T", " ", " ",
        " ", " ", " ", " ", "S", " ", " ", " ",
        " ", " ", " ", " ", " ", " ", " ", " "
      ];
      for (let i = 0; i < 64; i++) {
        let c = document.createElement('div');
        c.className = 'grid-cell' + (noScoresGrid[i] !== " " ? ' filled' : '');
        c.textContent = noScoresGrid[i] !== " " ? noScoresGrid[i] : '';
        openingGrid.appendChild(c);
      }
    }
    
    openingScreen.style.display = 'flex';
    const playBtn = document.getElementById('play-btn-tiles');
    if (playBtn) {
      playBtn.addEventListener('click', () => {
        openingScreen.querySelectorAll('.grid-cell').forEach(cell => {
          cell.style.setProperty('--rot', (Math.random() > 0.5 ? 1 : -1) * (15 + Math.random() * 45) + 'deg');
          cell.style.animationDelay = (Math.random() * 0.2) + 's';
          cell.classList.add('falling-tile');
        });
        setTimeout(() => {
          openingScreen.style.opacity = '0';
          setTimeout(() => {
            openingScreen.style.display = 'none';
            document.dispatchEvent(new CustomEvent('ws:openingClosed'));
          }, 500);
        }, 900);
      });
    }
  }
});