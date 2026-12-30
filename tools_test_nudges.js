'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');

class Element {
  constructor() {
    this.children = [];
    this.listeners = {};
    this.textContent = '';
  }
  append(...children) { this.children.push(...children); }
  setAttribute() {}
  addEventListener(name, callback) { this.listeners[name] = callback; }
  remove() { this.removed = true; }
  querySelector(selector) {
    return this.children.find(child => `.${child.className}`.split(' ').includes(selector)) || null;
  }
}

async function run() {
  const saved = new Map();
  const calls = [];
  let permission = 'denied';
  const subscription = {
    toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/fcm/send/test', keys: {} }),
    unsubscribe: async () => true
  };
  const registration = { pushManager: { getSubscription: async () => null, subscribe: async () => subscription } };
  const notifications = { requestPermission: async () => permission };
  const context = {
    window: { PushManager: {}, Notification: notifications },
    document: { createElement: () => new Element() },
    localStorage: {
      getItem: key => saved.get(key) || null,
      setItem: (key, value) => saved.set(key, value),
      removeItem: key => saved.delete(key)
    },
    crypto: webcrypto,
    isSecureContext: true,
    navigator: { serviceWorker: {
      register: async () => registration,
      ready: Promise.resolve(registration),
      getRegistration: async () => registration
    } },
    Notification: notifications,
    atob: value => Buffer.from(value, 'base64').toString('binary'),
    console: { error() {} },
    fetch: async (url, options) => {
      const body = JSON.parse(options.body);
      calls.push(body);
      const data = body.action === 'config' ? { available: true, public_key: 'BA' } :
        body.action === 'subscribe' ? { success: true, status: 'active' } : { success: true };
      return { ok: true, json: async () => data };
    }
  };
  vm.createContext(context);
  vm.runInContext(fs.readFileSync('js/nudges.js', 'utf8'), context);
  const nudges = context.window.WSNudges;
  const owner = nudges.token();
  assert.equal(owner.length, 64);
  assert.equal(saved.size, 0, 'A non-consenting player must not receive persistent nudge storage.');

  const container = new Element();
  nudges.show(container, 'boggle', 12, false);
  await new Promise(resolve => setImmediate(resolve));
  const panel = container.children[0];
  const [message, enable] = panel.children;
  await enable.listeners.click();
  assert.match(message.textContent, /not allowed/);
  assert.equal(calls.filter(call => call.action === 'subscribe').length, 0);

  permission = 'granted';
  await enable.listeners.click();
  assert.match(message.textContent, /Nudge enabled/);
  assert.equal(saved.get('word-square-nudge-token'), owner);
  const subscribe = calls.find(call => call.action === 'subscribe');
  assert.equal(subscribe.score_id, 12);
  assert.equal(subscribe.mode, 'boggle');
  assert.equal(subscribe.token, owner);
  const manage = container.children.find(child => child.className.includes('nudge-manage'));
  assert.ok(manage, 'Opted-in player can turn nudges off.');
  await manage.listeners.click();
  assert.equal(calls.at(-1).action, 'unsubscribe');
  assert.equal(saved.has('word-square-nudge-enabled'), false);

  const handlers = {};
  let notification;
  let opened;
  const workerContext = {
    URL,
    console,
    self: {
      addEventListener: (name, callback) => { handlers[name] = callback; },
      registration: {
        scope: 'https://example.test/game/',
        showNotification: async (title, options) => { notification = { title, options }; }
      }
    },
    clients: { openWindow: async url => { opened = url; } }
  };
  vm.createContext(workerContext);
  vm.runInContext(fs.readFileSync('service-worker.js', 'utf8'), workerContext);
  let pending;
  handlers.push({ data: { json: () => ({ mode: 'sloggle' }) }, waitUntil: promise => { pending = promise; } });
  await pending;
  assert.equal(notification.title, 'Word Square');
  assert.equal(notification.options.body, "Ey Up Your High Score isn't any more");
  assert.equal(notification.options.data.url, 'https://example.test/game/index.php?mode=sloggle&nudge=1');
  handlers.notificationclick({
    notification: { data: notification.options.data, close() {} },
    waitUntil: promise => { pending = promise; }
  });
  await pending;
  assert.equal(opened, notification.options.data.url);
  console.log('Nudge browser tests passed.');
}

run().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
