import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import type { CalendarTaskSummary } from '../types/api/ContractCalendar';
import useApi from '../use/api';

export const useCalendarTasksStore = defineStore('calendarTasks', () => {
  const { api } = useApi();
  const summary = ref<CalendarTaskSummary>();
  const pendingCount = computed(() => summary.value?.pendingCount ?? 0);
  const overdueTasks = computed(() => summary.value?.overdueTasks ?? []);
  const accessibleLabel = computed(() =>
    pendingCount.value ? 'Календарь. Невыполненных задач ' + pendingCount.value : 'Календарь',
  );
  let request: AbortController | undefined;

  function reset() {
    request?.abort();
    summary.value = undefined;
  }

  async function refresh() {
    request?.abort();

    const current = new AbortController();

    request = current;

    try {
      const result = await api<CalendarTaskSummary>('/api/calendar/tasks', { signal: current.signal });

      if (!current.signal.aborted) summary.value = result;
    } catch {
      // Keep the last available summary until the next workspace refresh.
    }
  }

  return { pendingCount, overdueTasks, accessibleLabel, refresh, reset };
});
