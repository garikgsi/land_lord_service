import test, { beforeEach, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { createPinia, disposePinia } from 'pinia';
import { useAuthStore } from '../src/store/auth.ts';
import useApi from '../src/use/api.ts';
import useEvent from '../src/use/event.ts';

const storageKey = 'landlordservice.session';
const signOutKey = 'landlordservice.signed-out';
const user = {
  id: 1,
  email: 'admin@example.com',
  firstName: 'Анна',
  lastName: null,
  roles: ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'],
  phone: null,
  position: null,
  avatarUrl: null,
  blocked: false,
  active: true,
  createdAt: '2026-11-19',
};
const session = { accessToken: 'test-session', expiresAt: '2099-01-01T00:00:00Z', user };
const originalStorage = Object.getOwnPropertyDescriptor(globalThis, 'sessionStorage');
const originalLocalStorage = Object.getOwnPropertyDescriptor(globalThis, 'localStorage');
const originalWindow = Object.getOwnPropertyDescriptor(globalThis, 'window');
let pinia, auth;

beforeEach(() => {
  const data = new Map();

  Object.defineProperty(globalThis, 'sessionStorage', {
    configurable: true,
    value: {
      getItem: (key) => data.get(key) ?? null,
      setItem: (key, value) => data.set(key, value),
      removeItem: (key) => data.delete(key),
    },
  });
  pinia = createPinia();
  auth = useAuthStore(pinia);
});
afterEach(() => {
  disposePinia(pinia);
  useApi().setToken(null);
  mock.restoreAll();

  if (originalStorage) Object.defineProperty(globalThis, 'sessionStorage', originalStorage);
  else delete globalThis.sessionStorage;

  if (originalLocalStorage) Object.defineProperty(globalThis, 'localStorage', originalLocalStorage);
  else delete globalThis.localStorage;

  if (originalWindow) Object.defineProperty(globalThis, 'window', originalWindow);
  else delete globalThis.window;
});

function openBrowserTab() {
  const data = new Map();
  const window = new EventTarget();

  Object.defineProperty(globalThis, 'window', { configurable: true, value: window });
  Object.defineProperty(globalThis, 'localStorage', {
    configurable: true,
    value: {
      getItem: (key) => data.get(key) ?? null,
      setItem: (key, value) => data.set(key, value),
      removeItem: (key) => data.delete(key),
    },
  });
  disposePinia(pinia);
  pinia = createPinia();
  auth = useAuthStore(pinia);
}

test('login shares user and roles through Pinia without exposing the bearer in its state', async () => {
  let payload, bearer;

  mock.method(globalThis, 'fetch', async (url, init) => {
    if (url === '/api/auth/login') {
      payload = JSON.parse(init.body);

      return Response.json(session);
    }

    bearer = init.headers.get('Authorization');

    return Response.json({});
  });
  await auth.login(' ADMIN@EXAMPLE.COM ', 'test-password');
  await useApi().api('/api/private');
  assert.deepEqual(
    [
      useAuthStore(pinia) === auth,
      auth.user.email,
      auth.isAdmin,
      auth.isSuperAdmin,
      payload.email,
      bearer,
      'accessToken' in auth.$state,
    ],
    [true, user.email, true, true, user.email, 'Bearer test-session', false],
  );
});

test('session restoration checks the server once even with concurrent router guards', async () => {
  sessionStorage.setItem(storageKey, JSON.stringify(session));
  let count = 0;

  mock.method(globalThis, 'fetch', async () => {
    count++;

    return Response.json(user);
  });
  await Promise.all([auth.initialize(), auth.initialize()]);
  assert.deepEqual([count, auth.user.email, auth.isSuperAdmin], [1, user.email, true]);
});

test('a fresh web tab resumes via the browser session with no bearer in shared storage', async () => {
  openBrowserTab();
  mock.method(globalThis, 'fetch', async (url, init) => {
    if (url === '/api/auth/session') {
      assert.equal(init.headers.get('X-Browser-Session'), '1');
      assert.equal(init.headers.has('Authorization'), false);

      return Response.json(session);
    }

    assert.equal(url, '/api/private');
    assert.equal(init.headers.get('Authorization'), 'Bearer test-session');

    return Response.json({});
  });
  await auth.initialize();
  assert.equal(auth.user?.email, user.email);
  assert.equal(localStorage.getItem(storageKey), null);
  await useApi().api('/api/private');
});

test('offline browser logout prevents a stale cookie from reopening the session in another tab', async () => {
  openBrowserTab();
  mock.method(globalThis, 'fetch', async (url, init) => {
    if (url === '/api/auth/login') {
      assert.equal(init.headers.get('X-Browser-Session'), '1');

      return Response.json(session);
    }

    assert.equal(url, '/api/auth/logout');
    throw new TypeError('offline');
  });
  await auth.login(user.email, 'test-password');
  await auth.logout().catch(() => {});
  assert.ok(localStorage.getItem(signOutKey));
  disposePinia(pinia);
  pinia = createPinia();
  auth = useAuthStore(pinia);
  const fetchCall = mock.method(globalThis, 'fetch', async () => Response.json(session));

  await auth.initialize();
  assert.equal(fetchCall.mock.callCount(), 0);
  assert.equal(auth.user, null);
});

test('signing out in another tab clears the open tab and its bearer', async () => {
  openBrowserTab();
  mock.method(globalThis, 'fetch', async (url, init) => {
    if (url === '/api/auth/login') return Response.json(session);

    assert.equal(init.headers.has('Authorization'), false);

    return Response.json({});
  });
  await auth.login(user.email, 'test-password');

  const signal = new Event('storage');

  Object.defineProperties(signal, {
    key: { value: signOutKey },
    newValue: { value: 'logged-out' },
  });
  window.dispatchEvent(signal);

  assert.equal(auth.user, null);
  assert.equal(sessionStorage.getItem(storageKey), null);
  await useApi().api('/api/private');
});

test('invalid expiration is rejected before any authenticated request', async () => {
  sessionStorage.setItem(storageKey, JSON.stringify({ accessToken: 'old', expiresAt: 'invalid' }));
  let requests = 0;

  mock.method(globalThis, 'fetch', async () => {
    requests++;

    return Response.json(user);
  });
  await auth.initialize();
  assert.deepEqual([requests, auth.user, sessionStorage.getItem(storageKey)], [0, null, null]);
});

test('401 clears the Pinia profile, derived rights and persisted session', async () => {
  mock.method(globalThis, 'fetch', async (url) =>
    url === '/api/auth/login'
      ? Response.json(session)
      : Response.json({ message: 'Expired' }, { status: 401 }),
  );
  await auth.login(user.email, 'test-password');
  await useApi()
    .api('/api/private')
    .catch(() => {});
  assert.deepEqual(
    [auth.user, auth.isAdmin, auth.isSuperAdmin, sessionStorage.getItem(storageKey)],
    [null, false, false, null],
  );
});

test('logout clears the local session even when the server is unavailable', async () => {
  mock.method(globalThis, 'fetch', async (url) => {
    if (url === '/api/auth/login') return Response.json(session);

    throw new TypeError('offline');
  });
  await auth.login(user.email, 'test-password');
  await auth.logout().catch(() => {});
  assert.deepEqual([auth.user, sessionStorage.getItem(storageKey)], [null, null]);
});

test('a late restoration response cannot restore the account after session expiration', async () => {
  sessionStorage.setItem(storageKey, JSON.stringify(session));
  let resolve;

  mock.method(
    globalThis,
    'fetch',
    () =>
      new Promise((done) => {
        resolve = done;
      }),
  );
  const restoring = auth.initialize();

  useEvent().emit('session-expired');
  resolve(Response.json(user));
  await restoring;
  assert.deepEqual([auth.user, sessionStorage.getItem(storageKey)], [null, null]);
});

test('disposing a store removes its subscription to application events', async () => {
  mock.method(globalThis, 'fetch', async () => Response.json(session));
  await auth.login(user.email, 'test-password');
  auth.$dispose();
  useEvent().emit('session-expired');
  assert.equal(auth.user.email, user.email);
});

test('technician can enter readings and install meters without editing metadata or catalogues', () => {
  const roles = [
    ['ROLE_TECHNICIAN'],
    ['ROLE_ACCOUNTANT', 'ROLE_TECHNICIAN'],
    ['ROLE_ADMIN'],
    ['ROLE_SUPER_ADMIN'],
    ['ROLE_ADMIN', 'ROLE_TECHNICIAN'],
    ['ROLE_LAWYER'],
    [],
  ];
  const permissions = roles.map((value) => {
    auth.user = { id: 1, email: 'user@test.example', roles: value };

    return [auth.canManageMeters, auth.canEditMeterReadings, auth.canInstallMeters];
  });

  assert.deepEqual(permissions, [
    [false, true, true],
    [false, true, true],
    [true, true, true],
    [true, true, true],
    [true, true, true],
    [false, false, false],
    [false, false, false],
  ]);
});

test('dashboard includes lawyer director and admins while settings exclude lawyer-only users', () => {
  const permissions = [
    ['ROLE_ADMIN'],
    ['ROLE_SUPER_ADMIN'],
    ['ROLE_DIRECTOR'],
    ['ROLE_LAWYER'],
    ['ROLE_TECHNICIAN'],
    ['ROLE_ACCOUNTANT'],
    ['ROLE_LAWYER', 'ROLE_DIRECTOR'],
  ].map((roles) => {
    auth.user = { id: 1, email: 'test@example.com', roles };

    return [auth.canViewLegalDashboard, auth.canManageNotificationTypes];
  });

  assert.deepEqual(permissions, [
    [true, true],
    [true, true],
    [true, true],
    [true, false],
    [false, false],
    [false, false],
    [true, true],
  ]);
});
