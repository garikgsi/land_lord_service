<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import Badge from '../components/ui/Badge.vue';
import { computed, onMounted, ref } from 'vue';
import DataTable from '../components/ui/DataTable.vue';
import useApi from '../use/api';
import useCreateNavigation from '../use/createNavigation';
import { useAuthStore } from '../store/auth';
import { useRolesStore } from '../store/roles';
import type { NotificationTypeList } from '../types/api/NotificationTypeList';
import { contractNotificationEvents, type NotificationType } from '../types/models/NotificationType';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { api, errorText } = useApi();
const roles = useRolesStore();
const auth = useAuthStore();
const { fromTable } = useCreateNavigation();
const createAction = computed<TableCreateAction | undefined>(() => auth.isAdmin ? {
  label: 'Добавить уведомление',
  text: 'Добавить',
  mobileText: 'Добавить',
  to: fromTable('/settings/notification-types/new'),
} : undefined);
const items = ref<NotificationType[]>([]);
const loading = ref(true);
const { sortQuery, changeSort } = useServerTableSort(() => void load());
const error = ref('');
const rows = computed(() =>
  items.value.map((item) => ({
    ...item,
    contractTypeName:
      item.contractTypeName ?? (item.event || item.timing === 'repeat' ? 'Все кроме комуналки' : '—'),
    eventLabel: item.event ? contractNotificationEvents[item.event] : '—',
    roleLabels: item.roles
      .map((role) => roles.labels[role as keyof typeof roles.labels] ?? role)
      .join(', '),
    dayLabel:
      item.timing === 'repeat' ? 'Каждые ' + item.days + ' дн.' : 'За ' + item.days + ' дн.',
    statusLabel: item.isActive ? 'Включено' : 'Выключено',
    statusColor: item.isActive ? 'green' : 'secondary',
  })),
);
const columns: TableColumn<(typeof rows.value)[number]>[] = [
  { key: 'name', label: 'Наименование' },
  { key: 'contractTypeName', label: 'Тип договора' },
  { key: 'eventLabel', label: 'Событие', sortable: false },
  { key: 'dayLabel', label: 'Срок / периодичность' },
  { key: 'roleLabels', label: 'Получатели' },
  { key: 'statusLabel', label: 'Состояние' },
];

function rowRoute(row: NotificationType) {
  return '/settings/notification-types/' + row.id;
}

async function load() {
  loading.value = true;
  error.value = '';

  try {
    await roles.load();
    items.value = (await api<NotificationTypeList>('/api/notification-types?' + new URLSearchParams(sortQuery.value))).items;
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Настройки уведомлений
      </h1>
      <p>
        События, сроки отправки и получатели уведомлений.
      </p>
    </div>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку типов уведомлений"
    @action="load"
  />
  <section class="card">
    <DataTable
      :create-action="createAction"
      server-sorting
      @sort-change="changeSort"
      :rows="rows"
      :columns="columns"
      caption="Настройки уведомлений"
      :loading="loading"
      :error="!!error"
      :row-route="rowRoute"
    >
      <template #cell="{ row, column }">
        <Badge
          v-if="column.key === 'statusLabel'"
          :color="row.statusColor"
        >
          {{ row.statusLabel }}
        </Badge>
        <template v-else>
          {{ column.value?.(row) ?? row[column.key as keyof typeof row] }}
        </template>
      </template>
    </DataTable>
  </section>
</template>
