<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import useCreateNavigation from '../use/createNavigation';
import Badge from './ui/Badge.vue';
import { computed, onMounted, ref } from 'vue';
import DataTable from './ui/DataTable.vue';
import useApi from '../use/api';
import {
  meterReadingMonth,
  meterReadingBadge,
  pendingMeterReadingBadge,
} from '../use/meterReading';
import { useAuthStore } from '../store/auth';
import type { MeterReading, MeterVerification } from '../types/models/Meter';
import type { MeterRecordsProps, MeterRecordRow } from '../types/components/MeterRecords';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<MeterRecordsProps>();
const emit = defineEmits<{ createReading: [] }>();
const { api, errorText } = useApi();
const auth = useAuthStore();
const rows = ref<MeterRecordRow[]>([]);
const total = ref(0);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => changePage(1));
const loading = ref(false);
const error = ref('');
const isReadings = computed(() => props.kind === 'readings');
const canAdd = computed(() =>
  isReadings.value ? auth.canEditMeterReadings : auth.canManageMeters,
);
const title = computed(() => (isReadings.value ? 'Показания и потребление' : 'История поверок'));
const base = computed(() => '/meters/' + props.meterId + '/' + props.kind);
const columns = computed<TableColumn<MeterRecordRow>[]>(() =>
  isReadings.value
    ? [
        { key: 'date', label: 'Дата снятия' },
        { key: 'previousValue', label: 'Предыдущее' },
        { key: 'value', label: 'Текущее' },
        { key: 'consumption', label: 'Потребление' },
        { key: 'month', label: 'Месяц' },
        { key: 'statusLabel', label: 'Статус' },
      ]
    : [
        { key: 'date', label: 'Дата поверки' },
        { key: 'nextVerification', label: 'Следующая поверка' },
      ],
);
const rowNavigation = computed(() => (isReadings.value ? rowRoute : undefined));
const pageSize = 20;
const pendingBadge = computed(() =>
  isReadings.value ? pendingMeterReadingBadge(props.meter) : null,
);

function rowRoute(row: MeterRecordRow) {
  return base.value + '/' + row.id;
}

async function load() {
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<MeterReading | MeterVerification>>(
      '/api' + base.value + '?' + new URLSearchParams({ page: String(page.value), ...sortQuery.value }),
    );

    rows.value = result.items.map((row) => {
      const badge = meterReadingBadge('meterRead' in row ? row.submissionStatus : null);

      return {
        id: row.id,
        date: formatDate(
          'meterReadingDate' in row ? row.meterReadingDate : row.verificationDate,
        ),
        nextVerification:
          'nextVerificationDate' in row && row.nextVerificationDate
            ? formatDate(row.nextVerificationDate)
            : '—',
        previousValue: 'meterRead' in row ? (row.previousRead ?? '') : '',
        value: 'meterRead' in row ? row.meterRead : '',
        consumption: 'meterRead' in row ? (row.consumption ?? '') : '',
        month: 'meterReadingDate' in row ? meterReadingMonth(row.meterReadingDate) : '',
        statusLabel: badge.label,
        statusColor: badge.color,
        deadlineLabel:
          'meterRead' in row && row.readingDueDate ? formatDate(row.readingDueDate) : '',
      };
    });
    total.value = result.total;
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

function changePage(value: number) {
  page.value = value;
  void load();
}

onMounted(load);

const createAction = computed<TableCreateAction | undefined>(() => {
  if (!canAdd.value) return undefined;

  return isReadings.value
    ? {
        label: 'Добавить показание счётчика',
        mobileText: 'Показание',
        variant: 'secondary',
        run: () => emit('createReading'),
      }
    : {
        label: 'Добавить поверку счётчика',
        mobileText: 'Поверка',
        variant: 'secondary',
        to: fromTable(base.value + '/new'),
      };
});
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку записей прибора учёта"
    @action="load"
  />
  <DataTable
    :mobile-list="!isReadings"
    :create-action="createAction"
    :rows="rows"
    :columns="columns"
    :caption="title"
    hide-heading
    :total="total"
    :page="page"
    :page-size="pageSize"
    server-sorting
    :client-pagination="!isReadings"
    :loading="loading"
    :error="!!error"
    :row-route="rowNavigation"
    @page-change="changePage"
    @sort-change="changeSort"
  >
    <template
      v-if="pendingBadge"
      #header
    >
      <Badge
        :title="pendingBadge.title"
        role="status"
        :color="pendingBadge.color"
      >
        {{ pendingBadge.label }}
      </Badge>
    </template>
    <template #mobileDetails="{ row }">
      Следующая поверка:
      <span :class="{ 'fw-bold text-blue': row.nextVerification !== '—' }">
        {{ row.nextVerification }}
      </span>
    </template>
    <template #cell="{ row, column }">
      <Badge
        v-if="column.key === 'statusLabel' && row.statusColor"
        :title="row.deadlineLabel"
        :color="row.statusColor"
      >
        {{ row.statusLabel }}
      </Badge>
      <template v-else>
        {{ row[column.key as keyof MeterRecordRow] }}
      </template>
    </template>
  </DataTable>
</template>
