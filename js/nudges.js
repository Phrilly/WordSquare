'use strict';

window.WSNudges = (() => {
  const tokenKey = 'word-square-nudge-token';
  const enabledKey = 'word-square-nudge-enabled';
  let scoreToken = null;

  function token() {
    try {
      let value = localStorage.getItem(tokenKey) || scoreToken;
      if (!value) {
        const bytes = new Uint8Array(32);
        crypto.getRandomValues(bytes);
        value = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        scoreToken = value;
      }
      return value;
    } catch (error) {
      console.error('Unable to prepare nudge identification:', error);
      return null;
    }
  }

  async function request(body) {
    const response = await fetch('nudge-api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || 'Nudges are unavailable.');
    return data;
  }

  function publicKeyBytes(value) {
    const decoded = atob(value.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(value.length / 4) * 4, '='));
    return Uint8Array.from(decoded, char => char.charCodeAt(0));
  }

  function show(container, mode, scoreId, alreadyActive) {
    if (!container || !Number.isInteger(scoreId)) return;
    const panel = document.createElement('section');
    panel.className = 'nudge-panel';
    const message = document.createElement('p');
    message.setAttribute('role', 'status');
    const enable = document.createElement('button');
    enable.className = 'arcade-btn';
    enable.type = 'button';
    enable.textContent = 'NUDGE ME';
    const dismiss = document.createElement('button');
    dismiss.className = 'arcade-btn';
    dismiss.type = 'button';
    dismiss.textContent = 'NO THANKS';
    dismiss.addEventListener('click', () => panel.remove());
    panel.append(message);
    container.append(panel);

    if (alreadyActive) {
      message.textContent = 'Your high score nudge is still enabled for today.';
      return;
    }
    if (!isSecureContext || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
      message.textContent = 'Notifications are unavailable here. On iPhone or iPad, add Word Square to your Home Screen and open it there.';
      panel.append(dismiss);
      return;
    }
    message.textContent = 'Want a nudge if someone beats your high score? We’ll try to send one notification today.';
    enable.disabled = true;
    panel.append(enable, dismiss);
    let config;
    request({ action: 'config' }).then(data => {
      if (!data.available || typeof data.public_key !== 'string') throw new Error('Nudges are unavailable.');
      config = data;
      enable.disabled = false;
    }).catch(error => {
      console.error('Nudge configuration failed:', error);
      message.textContent = 'Nudges are unavailable right now.';
      enable.remove();
    });
    enable.addEventListener('click', async () => {
      enable.disabled = true;
      dismiss.disabled = true;
      try {
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') throw new Error('Notifications were not allowed. No nudge has been set up.');
        await navigator.serviceWorker.register('service-worker.js');
        const registration = await navigator.serviceWorker.ready;
        let subscription = await registration.pushManager.getSubscription();
        if (!subscription) {
          subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: publicKeyBytes(config.public_key)
          });
        }
        const ownerToken = token();
        if (!ownerToken) throw new Error('This browser cannot save the nudge.');
        localStorage.setItem(tokenKey, ownerToken);
        localStorage.setItem(enabledKey, '1');
        const result = await request({ action: 'subscribe', mode, score_id: scoreId, token: ownerToken, subscription: subscription.toJSON() });
        message.textContent = result.status === 'pending'
          ? 'Your score has already been beaten. We’ll try to send your nudge.'
          : 'Nudge enabled for today. Delivery is not guaranteed.';
        enable.remove();
        dismiss.textContent = 'CLOSE';
        showManage(container);
      } catch (error) {
        console.error('Nudge setup failed:', error);
        message.textContent = error instanceof Error ? error.message : 'Unable to set up the nudge.';
        showManage(container);
        enable.disabled = false;
      } finally {
        dismiss.disabled = false;
      }
    });
  }

  function showManage(container) {
    try {
      if (!container) return;
      const existing = container.querySelector('.nudge-manage');
      if (localStorage.getItem(enabledKey) !== '1') {
        existing?.remove();
        return;
      }
      if (existing) return;
    } catch (error) {
      console.error('Unable to read nudge settings:', error);
      return;
    }
    const button = document.createElement('button');
    button.className = 'arcade-btn nudge-manage';
    button.type = 'button';
    button.textContent = 'TURN OFF NUDGES';
    button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        const ownerToken = localStorage.getItem(tokenKey);
        if (!ownerToken) throw new Error('Nudge settings are unavailable.');
        await request({ action: 'unsubscribe', token: ownerToken });
        const registration = await navigator.serviceWorker.getRegistration('service-worker.js');
        const subscription = registration ? await registration.pushManager.getSubscription() : null;
        if (subscription && !await subscription.unsubscribe()) throw new Error('Unable to remove browser subscription.');
        localStorage.removeItem(enabledKey);
        localStorage.removeItem(tokenKey);
        scoreToken = null;
        button.textContent = 'NUDGES OFF';
      } catch (error) {
        console.error('Nudge removal failed:', error);
        button.textContent = 'COULD NOT TURN OFF NUDGES';
        button.disabled = false;
      }
    });
    container.append(button);
  }

  return { token, show, showManage };
})();
