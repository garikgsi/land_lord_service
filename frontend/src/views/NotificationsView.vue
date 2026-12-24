<script setup lang="ts">
import { formatDate, formatDateTime } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useServiceSettingsStore } from '../store/serviceSettings';
import { IconCheck } from '@tabler/icons-vue';
import Badge from '../components/ui/Badge.vue';
import DataTable from '../components/ui/DataTable.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import useApi from '../use/api';
import { useNotificationsStore } from '../store/notifications';
import type { Notification, NotificationRow } from '../types/models/Notification';
import type { RegistryList } from '../types/api/Registry';
import type { TableAction, TableColumn, TableRowAction } from '../types/components/ui/DataTable';

const { api, errorText } = useApi();
const notifications = useNotificationsStore();
const settings = useServiceSettingsStore();
const items = ref<Notification[]>([]);
const page = ref(1);
const preferenceName = 'notifications';
const { listQuery } = useServerTablePreferences(preferenceName, () => void load(1), { paginated: true });
const total = ref(0);
const query = ref('');
const status = ref('all');
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const columns: TableColumn<NotificationRow>[] = [
  { key: 'title', label: 'Сообщение' },
  { key: 'dateLabel', label: 'Получено' },
  { key: 'dueLabel', label: 'Дата события' },
  { key: 'readAt', label: 'Статус' },
];
const rows = computed<NotificationRow[]>(() =>
  items.value.map((item) => ({
    ...item,
    dateLabel: formatDateTime(item.createdAt),
    dueLabel: formatDate(item.dueDate),
    statusLabel: item.readAt ? 'Прочитано' : 'Не прочитано',
    statusColor: item.readAt ? 'green' : 'blue',
    unread: !item.readAt,
  })),
);
const allReadDisabled = computed(() => saving.value || notifications.unreadCount === 0);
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
        new URLSearchParams({ ...listQuery.value, page: String(nextPage), query: query.value, status: status.value }),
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

async function readNotification(id: number) {
  if (saving.value) return;

  saving.value = true;

  try {
    await notifications.markRead(id);
    await load();
  } catch (e) {
    error.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

async function readAll() {
  if (allReadDisabled.value) return;

  saving.value = true;

  try {
    await notifications.markAllRead();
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

function notificationMenu(row: NotificationRow): TableRowAction[] {
  if (!row.unread) return [];

  return [{
    value: 'complete',
    label: 'Отметить прочитанным',
    icon: IconCheck,
    disabled: saving.value,
    run: () => readNotification(row.id),
  }];
}

const tableActions = computed<TableAction[]>(() => [{
  id: 'read-all',
  type: 'button',
  label: 'Отметить все прочитанными',
  title: 'Отметить все уведомления прочитанными',
  variant: 'primary',
  disabled: allReadDisabled.value,
  run: readAll,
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
      :preference-name="preferenceName"
      mobile-list
      :rows="rows"
      :columns="columns"
      :actions="tableActions"
      :row-menu="notificationMenu"
      caption="Уведомления"
      :row-route="rowRoute"
      :loading="loading"
      :error="!!error"
      :total="total"
      :page="page"
      empty-text="Уведомлений пока нет."
      @page-change="load"
    >
      <template #filters>
        <DataTableFilters>
          <div>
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
          <div>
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
                Непрочитанные
              </option>
            </select>
          </div>
        </DataTableFilters>
      </template>
      <template #mobileMeta="{ row }">
        <Badge
          :color="row.statusColor"
          class="list-item-meta-badge flex-shrink-0"
          size="small"
          wrap
        >
          {{ row.statusLabel }}
        </Badge>
      </template>
      <template #mobileDetails="{ row }">
        <div>
          Получено {{ row.dateLabel }}
        </div>
        <div
          v-if="row.dueDate"
          class="text-end text-blue py-1"
        >
          Срок {{ row.dueLabel }}
        </div>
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
            aria-label="Не прочитано"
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
        <span
          v-else-if="column.key === 'readAt'"
          class="text-secondary"
        >
          {{ row.statusLabel }}
        </span>
      </template>
    </DataTable>
  </section>
</template>
