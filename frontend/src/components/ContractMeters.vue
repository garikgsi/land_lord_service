<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import EntityPreviewBadge from './ui/EntityPreviewBadge.vue';
import Badge from './ui/Badge.vue';
import DataTable from './ui/DataTable.vue';
import ActionMenu from './ui/ActionMenu.vue';
import MeterDetachModal from './MeterDetachModal.vue';
import MeterReadingCreateModal from './MeterReadingCreateModal.vue';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import { formatDate } from '../use/dateFormat';
import type {
  ContractMetersProps,
  ContractMeterRow,
  ContractMeterAction,
} from '../types/components/ContractMeters';
import type { FormState } from '../types/components/FormState';
import type { Meter } from '../types/models/Meter';
import type { RegistryList } from '../types/api/Registry';
import type { ActionMenuItem } from '../types/components/ui/ActionMenu';
import type { TableColumn, TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<ContractMetersProps>();
const auth = useAuthStore();
const settings = useServiceSettingsStore();
const { api, errorText } = useApi();
const items = ref<Meter[]>([]);
const total = ref(0);
const page = ref(1);
const preferenceName = 'contract-meters';
const { listQuery } = useServerTablePreferences(preferenceName, () => changePage(1), { paginated: true });
const loading = ref(false);
const error = ref('');
const readingMeter = ref<Meter | null>(null);
const readingModal = ref<Pick<FormState, 'saving'> | null>(null);
const detachMeter = ref<Meter | null>(null);
const detachModal = ref<Pick<FormState, 'saving'> | null>(null);
const saving = computed(() => !!(readingModal.value?.saving || detachModal.value?.saving));
const actions = computed<ActionMenuItem<ContractMeterAction>[]>(() => [
  ...(auth.canEditMeterReadings ? [{ value: 'readings' as const, label: 'Показания' }] : []),
  ...(auth.canInstallMeters ? [{ value: 'detach' as const, label: 'Снять' }] : []),
]);
const rows = computed<ContractMeterRow[]>(() =>
  items.value.map((meter) => ({
    ...meter,
    verificationLabel: formatDate(meter.nextVerificationDate),
    readingLabel: meter.nextReadingDueDate ? formatDate(meter.nextReadingDueDate) : '—',
    badgeColor:
      meter.verificationExpired || (settings.meterReadingsEnabled && meter.readingAttention)
        ? 'orange'
        : settings.meterReadingsEnabled && meter.readingSubmitted
          ? 'green'
          : 'secondary',
  })),
);
const createRoute = computed(() =>
  fromTable({
    path: '/meters/new',
    query: {
      objectId: String(props.objectId),
      spaceId: String(props.spaceId),
    },
  }),
);
const meterColumns: TableColumn<ContractMeterRow>[] = [
  { key: 'utility', label: 'Коммуникация', value: (row) => row.utility.name },
  { key: 'serialNumber', label: 'Номер', value: (row) => row.serialNumber ?? '—' },
  { key: 'verificationLabel', label: 'Дата поверки', value: (row) => row.verificationLabel },
  {
    key: 'readingLabel',
    label: 'Ближайшая дата снятия показаний',
    value: (row) => row.readingLabel,
  },
  { key: 'name', label: 'Счетчик' },
];
const columns = computed(() =>
  meterColumns.filter(({ key }) => settings.meterReadingsEnabled || key !== 'readingLabel'),
);
let controller: AbortController | undefined;

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Meter>>(
      '/api/meters?' +
        new URLSearchParams({ ...listQuery.value,
          objectId: String(props.objectId),
          spaceId: String(props.spaceId),
          state: 'installed',
          page: String(page.value),
        }),
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    items.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function changePage(value: number) {
  page.value = value;
  void load();
}

function act(action: ContractMeterAction, meter: Meter) {
  if (saving.value || loading.value) return;

  if (action === 'readings' && auth.canEditMeterReadings) readingMeter.value = meter;
  else if (action === 'detach' && auth.canInstallMeters) detachMeter.value = meter;
}

async function detached() {
  detachMeter.value = null;

  if (items.value.length === 1 && page.value > 1) page.value--;

  await load();
}

async function readingCreated() {
  readingMeter.value = null;
  await load();
}

onMounted(load);
onBeforeUnmount(() => controller?.abort());
defineExpose({ saving });

const createAction = computed<TableCreateAction | undefined>(() => auth.canInstallMeters ? {
  label: 'Добавить счетчик',
  mobileText: 'Счетчик',
  text: 'Счетчик',
  to: createRoute.value,
  variant: 'secondary',
} : undefined);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку счётчиков договора"
    @action="load"
  />
  <DataTable
    :preference-name="preferenceName"
    mobile-list
    :create-action="createAction"
    :rows="rows"
    :columns="columns"
    caption="Счетчики"
    hide-heading
    empty-text="Установленных счетчиков нет."
    :loading="loading"
    :error="!!error"
    :total="total"
    :page="page"
    @page-change="changePage"
  >
    <template #mobileTitle="{ row }">
      <EntityPreviewBadge
        class="mb-1"
        :to="'/meters/' + row.id"
        :color="row.badgeColor"
        wrap
      >
        {{ row.name }}
      </EntityPreviewBadge>
    </template>
    <template #mobileMeta="{ row }">
      <Badge
        v-if="row.utility.unit"
        size="small"
        class="list-item-meta-badge flex-shrink-0"
        wrap
      >
        {{ row.utility.unit }}
      </Badge>
    </template>
    <template #mobileDetails="{ row }">
      <div>
        {{ row.utility.name }}<template v-if="row.serialNumber">
          · № {{ row.serialNumber }}
        </template>
      </div>
      <div>
        <span :class="{ 'text-danger': row.verificationExpired }">
          Очередная поверка:
        </span>
        <span class="fw-bold text-blue text-nowrap">
          {{ row.verificationLabel }}<template v-if="row.verificationLabel !== '—'">
            г.
          </template>
        </span>
      </div>
      <div v-if="settings.meterReadingsEnabled && row.nextReadingDueDate">
        Снять показания до {{ row.readingLabel }}
      </div>
    </template>
    <template #rowActions="{ row }">
      <ActionMenu
        label="Действия"
        title="Открыть действия с этим счётчиком"
        variant="ghost-secondary"
        icon-only
        :items="actions"
        floating
        :disabled="saving || loading"
        @select="act($event, row)"
      />
    </template>
    <template #cell="{ row, column }">
      <div
        v-if="column.key === 'name'"
        class="d-flex align-items-center flex-wrap gap-1"
      >
        <EntityPreviewBadge
          :to="'/meters/' + row.id"
          :color="row.badgeColor"
          wrap
        >
          {{ row.name }}
        </EntityPreviewBadge>
      </div>
      <template v-else>
        {{ column.value?.(row) }}
      </template>
    </template>
  </DataTable>
  <MeterReadingCreateModal
    v-if="auth.canEditMeterReadings && readingMeter"
    ref="readingModal"
    :meter="readingMeter"
    @close="readingMeter = null"
    @saved="readingCreated"
  />
  <MeterDetachModal
    v-if="detachMeter"
    ref="detachModal"
    :meter="detachMeter"
    @close="detachMeter = null"
    @updated="detached"
  />
</template>
