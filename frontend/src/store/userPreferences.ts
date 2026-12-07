import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import useApi from '../use/api.ts';
import type {
  UserPreferenceKey,
  UserPreferenceValues,
  UserPreferences,
} from '../types/models/UserPreferences';

type PreferenceValue = NonNullable<UserPreferenceValues[UserPreferenceKey]>;
const endpoint = '/api/me/preferences';

export const useUserPreferencesStore = defineStore('userPreferences', () => {
  const { api, errorText } = useApi();
  const values = ref<UserPreferenceValues>({});
  const ready = ref(false);
  const loadError = ref('');
  const saveErrors = ref<Partial<Record<UserPreferenceKey, string>>>({});
  const error = computed(() => loadError.value || Object.values(saveErrors.value)[0] || '');
  const pending = new Map<UserPreferenceKey, PreferenceValue>();
  const writes = new Map<UserPreferenceKey, symbol>();
  let userId: number | null = null;
  let reading: Set<UserPreferenceKey> | undefined;

  function bindUser(id: number | null) {
    if (userId === id) return;

    userId = id;
    reading = undefined;
    pending.clear();
    writes.clear();
    values.value = {};
    ready.value = false;
    loadError.value = '';
    saveErrors.value = {};

    if (id !== null) void refresh();
  }

  async function refresh() {
    if (userId === null || reading) return;

    const modified = new Set(pending.keys());

    reading = modified;

    try {
      const result = await api<UserPreferences>(endpoint);

      if (reading !== modified) return;

      // A setting edited during this request remains authoritative on this device.
      const edited = Object.fromEntries([...modified].map((key) => [key, values.value[key]]));

      values.value = { ...result.values, ...edited };
      loadError.value = '';
    } catch (cause) {
      if (reading === modified) loadError.value = errorText(cause);
    } finally {
      if (reading === modified) {
        reading = undefined;
        ready.value = true;
      }
    }
  }

  function set<K extends UserPreferenceKey>(key: K, value: NonNullable<UserPreferenceValues[K]>) {
    if (userId === null) return;

    values.value = { ...values.value, [key]: value };
    pending.set(key, value);
    reading?.add(key);
    delete saveErrors.value[key];
    void save(key);
  }

  async function save(key: UserPreferenceKey) {
    const value = pending.get(key);

    if (userId === null || writes.has(key) || value === undefined) return;

    // Send writes for a key in order so quick toggles finish with the latest value.
    const write = Symbol();

    writes.set(key, write);

    try {
      await api<void>(endpoint + '/' + encodeURIComponent(key), {
        method: 'PUT',
        body: JSON.stringify({ value }),
        keepalive: true,
      });

      if (writes.get(key) !== write) return;

      if (pending.get(key) === value) pending.delete(key);

      delete saveErrors.value[key];
    } catch (cause) {
      if (writes.get(key) === write && pending.get(key) === value) saveErrors.value[key] = errorText(cause);
    } finally {
      if (writes.get(key) === write) {
        writes.delete(key);
        const newer = pending.get(key);

        if (newer !== undefined && newer !== value) void save(key);
      }
    }
  }

  function retry() {
    void refresh();

    for (const key of pending.keys()) void save(key);
  }

  return { values, ready, error, bindUser, refresh, set, retry };
});
