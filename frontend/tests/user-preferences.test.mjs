import test from 'node:test';
import assert from 'node:assert/strict';
import { createPinia } from 'pinia';
import { setImmediate } from 'node:timers/promises';
import { useUserPreferencesStore } from '../src/store/userPreferences.ts';

function createRequestQueue(t) {
  const requests = [];

  t.mock.method(globalThis, 'fetch', (path, options) => new Promise((resolve) => {
    requests.push({ path, options, resolve });
  }));

  return requests;
}

const noContent = () => new Response(null, { status: 204 });

test('loads saved preferences and sends only the latest queued value for each setting', async (t) => {
  const requests = createRequestQueue(t);
  const preferences = useUserPreferencesStore(createPinia());

  preferences.bindUser(1);
  assert.equal(preferences.ready, false);
  requests[0].resolve(Response.json({ values: { 'dashboard.contracts': false, theme: 'dark' } }));
  await setImmediate();
  assert.equal(preferences.ready, true);
  assert.equal(preferences.values['dashboard.contracts'], false);

  preferences.set('dashboard.contracts', true);
  preferences.set('dashboard.contracts', false);
  assert.equal(preferences.values['dashboard.contracts'], false);
  assert.equal(requests.length, 2);
  assert.equal(requests[1].path, '/api/me/preferences/dashboard.contracts');
  assert.deepEqual(JSON.parse(requests[1].options.body), { value: true });
  requests[1].resolve(noContent());
  await setImmediate();
  assert.deepEqual(JSON.parse(requests[2].options.body), { value: false });
  requests[2].resolve(noContent());
  await setImmediate();
  assert.equal(preferences.values.theme, 'dark');
});

test('an older refresh and a response from a previous account cannot replace local settings', async (t) => {
  const requests = createRequestQueue(t);
  const preferences = useUserPreferencesStore(createPinia());

  preferences.bindUser(1);
  preferences.set('dashboard.accrual-report', false);
  requests[1].resolve(noContent());
  await setImmediate();
  requests[0].resolve(Response.json({ values: { 'dashboard.accrual-report': true, theme: 'dark' } }));
  await setImmediate();
  assert.deepEqual(preferences.values, { 'dashboard.accrual-report': false, theme: 'dark' });

  void preferences.refresh();
  preferences.bindUser(2);
  requests[3].resolve(Response.json({ values: { theme: 'light' } }));
  requests[2].resolve(Response.json({ values: { theme: 'dark', 'dashboard.contracts': false } }));
  await setImmediate();
  assert.deepEqual(preferences.values, { theme: 'light' });
});

test('keeps the local choice when a write fails and retries it', async (t) => {
  const requests = createRequestQueue(t);
  const preferences = useUserPreferencesStore(createPinia());

  preferences.bindUser(1);
  requests[0].resolve(Response.json({ values: {} }));
  await setImmediate();
  preferences.set('theme', 'dark');
  requests[1].resolve(Response.json({ message: 'Нет связи' }, { status: 503 }));
  await setImmediate();
  assert.equal(preferences.error, 'Нет связи');
  assert.equal(preferences.values.theme, 'dark');

  preferences.retry();
  requests[2].resolve(Response.json({ values: {} }));
  requests[3].resolve(noContent());
  await setImmediate();
  assert.equal(preferences.values.theme, 'dark');
  assert.equal(preferences.error, '');
});
