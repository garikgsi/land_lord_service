import { computed, onScopeDispose, ref } from 'vue';
import { defineStore } from 'pinia';
import useApi, { usesBrowserSession } from '../use/api.ts';
import { androidSession } from '../use/androidSession.ts';
import useEvent from '../use/event.ts';
import { useRolesStore } from './roles.ts';
import { useServiceSettingsStore } from './serviceSettings.ts';
import { useNotificationsStore } from './notifications.ts';
import type { User } from '../types/models/User';
import type { AuthSession, StoredSession } from '../types/api/Auth';

export const useAuthStore = defineStore('auth', () => {
  const { api, setToken } = useApi();
  const settings = useServiceSettingsStore();
  const events = useEvent();
  const storageKey = 'landlordservice.session';
  const signOutKey = 'landlordservice.signed-out';
  const browser = usesBrowserSession();
  const browserOptions = browser ? { headers: { 'X-Browser-Session': '1' } } : {};
  const user = ref<User | null>(null);
  const isAdmin = computed(
    () =>
      user.value?.roles.some((role) => ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'].includes(role)) ?? false,
  );
  const isSuperAdmin = computed(() => user.value?.roles.includes('ROLE_SUPER_ADMIN') ?? false);
  const canManageRentalRegistry = computed(
    () => isAdmin.value || (user.value?.roles.includes('ROLE_LAWYER') ?? false),
  );
  const canManageNotificationTypes = computed(
    () => isAdmin.value || (user.value?.roles.includes('ROLE_DIRECTOR') ?? false),
  );
  const canViewLegalDashboard = computed(
    () => canManageRentalRegistry.value || (user.value?.roles.includes('ROLE_DIRECTOR') ?? false),
  );
  const canManageMeters = computed(() => isAdmin.value);
  const canEditMeterReadings = computed(
    () =>
      settings.meterReadingsEnabled &&
      (isAdmin.value || (user.value?.roles.includes('ROLE_TECHNICIAN') ?? false)),
  );

  const canInstallMeters = computed(
    () => isAdmin.value || (user.value?.roles.includes('ROLE_TECHNICIAN') ?? false),
  );

  // Keep credentials out of Pinia state and the development tools.
  let token: string | null = null;
  let initialization: Promise<void> | undefined;
  let sessionVersion = 0;

  function clear() {
    sessionVersion++;
    token = null;
    user.value = null;

    if (androidSession) void androidSession.clear().catch(() => undefined);
    else sessionStorage.removeItem(storageKey);

    setToken(null);
    useRolesStore().reset();
    useNotificationsStore().reset();
  }

  function updateSignOutMarker(signedOut: boolean) {
    if (!browser) return;

    try {
      if (signedOut) localStorage.setItem(signOutKey, String(Date.now()));
      else localStorage.removeItem(signOutKey);
    } catch {
      // Server-side revocation still applies when the browser blocks local storage.
    }
  }

  function signedOutInBrowser() {
    try {
      return browser && localStorage.getItem(signOutKey) !== null;
    } catch {
      return false;
    }
  }

  function handleStorage(event: StorageEvent) {
    if (event.key === signOutKey && event.newValue !== null) clear();
  }

  events.on('session-expired', clear);

  if (browser) window.addEventListener('storage', handleStorage);

  onScopeDispose(() => {
    events.off('session-expired', clear);

    if (browser) window.removeEventListener('storage', handleStorage);
  });

  function saveSession(session: AuthSession) {
    sessionVersion++;
    token = session.accessToken;
    user.value = session.user;
    setToken(token);
    const value = JSON.stringify({ accessToken: token, expiresAt: session.expiresAt });

    if (androidSession) void androidSession.save({ value }).catch(() => undefined);
    else sessionStorage.setItem(storageKey, value);
  }

  async function initialize() {
    initialization ??= (async () => {
      if (signedOutInBrowser()) {
        clear();

        return;
      }

      let saved: StoredSession | null = null;

      try {
        const value = androidSession
          ? (await androidSession.read()).value
          : sessionStorage.getItem(storageKey);

        saved = JSON.parse(value ?? 'null');
      } catch {
        clear();
      }

      const version = sessionVersion;

      try {
        if (saved && typeof saved.accessToken === 'string' && Date.parse(saved.expiresAt) > Date.now()) {
          token = saved.accessToken;
          setToken(token);
          const current = await api<User>('/api/auth/me', browserOptions);

          if (version === sessionVersion) user.value = current;
        } else if (browser) {
          const session = await api<AuthSession>('/api/auth/session', browserOptions, false);

          if (version === sessionVersion) saveSession(session);
        } else {
          clear();
        }
      } catch {
        if (version === sessionVersion) clear();
      }
    })();
    await initialization;
  }

  async function login(email: string, password: string) {
    const session = await api<AuthSession>(
      '/api/auth/login',
      {
        ...browserOptions,
        method: 'POST',
        body: JSON.stringify({ email: email.trim().toLowerCase(), password }),
      },
      false,
    );

    updateSignOutMarker(false);
    saveSession(session);
  }

  async function changePassword(currentPassword: string, newPassword: string, confirmPassword: string) {
    const version = sessionVersion;

    await api('/api/auth/change-password', {
      ...browserOptions,
      method: 'POST',
      body: JSON.stringify({ currentPassword, newPassword, confirmPassword }),
    });

    if (version !== sessionVersion) return false;

    updateSignOutMarker(true);
    clear();

    return true;
  }

  async function logout() {
    try {
      if (token) await api('/api/auth/logout', { ...browserOptions, method: 'POST' });
    } finally {
      updateSignOutMarker(true);
      clear();
    }
  }

  return {
    user,
    isAdmin,
    isSuperAdmin,
    canManageRentalRegistry,
    canManageMeters,
    canManageNotificationTypes,
    canViewLegalDashboard,
    canEditMeterReadings,
    canInstallMeters,
    initialize,
    login,
    changePassword,
    logout,
    clear,
  };
});
