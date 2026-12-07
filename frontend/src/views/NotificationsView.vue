<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useServiceSettingsStore } from '../store/serviceSettings';
import { IconCheck } from '@tabler/icons-vue';
import DataTable from '../components/ui/DataTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import useApi from '../use/api';
import { useNotificationsStore } from '../store/notifications';
import type { Notification, NotificationRow } from '../types/models/Notification';
import type { RegistryList } from '../types/api/Registry';
import type { TableAction, TableColumn } from '../types/components/ui/DataTable';

const { api, errorText } = useApi();
const notifications = useNotificationsStore();
const settings = useServiceSettingsStore();
const items = ref<Notification[]>([]);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => void load(1));
const total = ref(0);
const query = ref('');
const status = ref('all');
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const columns: TableColumn<NotificationRow>[] = [
  { key: 'title', label: 'Сообщение' },
  { key: 'dateLabel', label: 'Получено' },
  { key: 'dueLabel', label: 'Дата исполнения' },
  { key: 'readAt', label: 'Статус' },
];
const rows = computed<NotificationRow[]>(() =>
  items.value.map((item) => ({
    ...item,
    dateLabel: new Date(item.createdAt).toLocaleString('ru-RU'),
    dueLabel: item.dueDate ? new Date(item.dueDate + 'T00:00:00').toLocaleDateString('ru-RU') : '—',
    statusLabel: item.readAt ? 'Выполнено' : 'Ожидает выполнения',
    unread: !item.readAt,
  })),
);
const allCompletedDisabled = computed(() => saving.value || notifications.unreadCount === 0);
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function rowRoute(row: NotificationRow) {
  return '/notifications/' + row.id;
}

async function load(nextPage = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Notification>>(
      '/api/notifications?' +
        new URLSearchParams({ ...sortQuery.value, page: String(nextPage), query: query.value, status: status.value }),
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    items.value = result.items;
    page.value = result.page;
    total.value = result.total;
    await notifications.refresh();
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function search() {
  clearTimeout(timer);
  timer = setTimeout(() => load(1), 300);
}

async function complete(id: number) {
  if (saving.value) return;

  saving.value = true;

  try {
    await notifications.markCompleted(id);
    await load();
  } catch (e) {
    error.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

async function completeAll() {
  if (allCompletedDisabled.value) return;

  saving.value = true;

  try {
    await notifications.markAllCompleted();
    await load(1);
  } catch (e) {
    error.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

// Reload the server-filtered list when reading reminders become hidden or visible.
watch(() => settings.meterReadingsEnabled, () => void load(1));
onMounted(() => load());
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});
const tableActions = computed<TableAction[]>(() => [{
  id: 'read-all',
  type: 'button',
  label: 'Отметить все выполненными',
  title: 'Отметить все уведомления выполненными',
  variant: 'primary',
  disabled: allCompletedDisabled.value,
  run: completeAll,
}]);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Уведомления
      </h1>
      <p>
        Сообщения о событиях, задачах и сроках.
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку списка уведомлений"
    @action="load()"
  />
  <section class="card">
    <DataTable
      :rows="rows"
      :columns="columns"
      :actions="tableActions"
      caption="Уведомления"
      :row-route="rowRoute"
      :loading="loading"
      :error="!!error"
      :total="total"
      :page="page"
      empty-text="Уведомлений пока нет."
      @page-change="load"
      @sort-change="changeSort"
    >
      <template #filters>
        <DataTableFilters>
          <div class="col-12 col-lg-3">
            <label
              for="notification-search"
              class="form-label"
            >
              Поиск
            </label>
            <input
              id="notification-search"
              v-model="query"
              type="search"
              title="Поиск"
              aria-label="Поиск уведомлений"
              class="form-control"
              placeholder="Заголовок или текст"
              @input="search"
            />
          </div>
          <div class="col-12 col-lg-3">
            <label
              for="notification-status"
              class="visually-hidden"
            >
              Состояние уведомлений
            </label>
            <select
              id="notification-status"
              v-model="status"
              class="form-select"
              @change="load(1)"
            >
              <option value="all">
                Все сообщения
              </option>
              <option value="unread">
                Невыполненные
              </option>
            </select>
          </div>
        </DataTableFilters>
      </template>
      <template #cell="{ row, column }">
        <div
          v-if="column.key === 'title'"
          :class="{ 'fw-semibold': row.unread }"
          class="notification-summary"
        >
          <span
            v-if="row.unread"
            class="status-dot bg-blue me-2"
            aria-label="Ожидает выполнения"
          >
          </span>
          {{ row.title }}
        </div>
        <template v-else-if="column.key === 'dateLabel'">
          {{ row.dateLabel }}
        </template>
        <template v-else-if="column.key === 'dueLabel'">
          {{ row.dueLabel }}
        </template>
        <template v-else-if="column.key === 'readAt'">
          <button
            v-if="row.unread"
            type="button"
            class="btn btn-outline-secondary btn-sm"
            :disabled="saving"
            title="Отметить выполненным"
            aria-label="Отметить выполненным"
            @click.stop="complete(row.id)"
          >
            <IconCheck :size="16" />
            <span class="ms-1">
              Отметить выполненным
            </span>
          </button>
          <span
            v-else
            class="text-secondary"
          >
            {{ row.statusLabel }}
          </span>
        </template>
      </template>
    </DataTable>
  </section>
</template>
