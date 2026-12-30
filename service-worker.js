'use strict';

self.addEventListener('push', event => {
  let mode = '';
  if (event.data) {
    try {
      const data = event.data.json();
      if (typeof data.mode === 'string') mode = data.mode;
    } catch (error) {
      console.error('Invalid nudge payload:', error);
    }
  }
  const allowed = ['classic', 'bomb', 'lookahead', 'scrabble', 'mfd', 'tetris', 'topup', 'boggle', 'sloggle'];
  const destination = new URL('index.php', self.registration.scope);
  if (allowed.includes(mode)) destination.searchParams.set('mode', mode);
  destination.searchParams.set('nudge', '1');
  event.waitUntil(self.registration.showNotification('Word Square', {
    body: "Ey Up Your High Score isn't any more",
    icon: new URL('favicon.png', self.registration.scope).href,
    data: { url: destination.href },
    tag: 'word-square-high-score'
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(clients.openWindow(event.notification.data.url));
});
