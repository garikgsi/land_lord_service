import { ref } from 'vue';
import { defineStore } from 'pinia';
import type { ServiceSettings } from '../types/models/ServiceSettings';
import useApi from '../use/api.ts';

export const useServiceSettingsStore = defineStore('serviceSettings', () => {
  const { api } = useApi();
  const meterReadingsEnabled = ref(true);
  const saving = ref(false);
  let revision = 0;

  async function refresh() {
    if (saving.value) return;

    const request = ++revision;
    const result = await api<ServiceSettings>('/api/settings');

    if (request === revision) meterReadingsEnabled.value = result.meterReadingsEnabled !== false;
  }

  async function save(enabled: boolean) {
    if (saving.value) return;

    saving.value = true;
    ++revision;

    try {
      const result = await api<ServiceSettings>('/api/settings', {
        method: 'PUT',
        body: JSON.stringify({ meterReadingsEnabled: enabled }),
      });

      meterReadingsEnabled.value = result.meterReadingsEnabled;
    } finally {
      saving.value = false;
    }
  }

  return { meterReadingsEnabled, saving, refresh, save };
});
