<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Badge from './ui/Badge.vue';
import { IconPlugOff } from '@tabler/icons-vue';
import MeterDetachModal from './MeterDetachModal.vue';
import DataTable from './ui/DataTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import SelectInput from './ui/SelectInput.vue';
import type { SelectOption } from '../types/components/ui/SelectInput';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import { meterSubmissionBadge } from '../use/meterReading';
import type { MeterTableRow } from '../types/components/MeterTable';
import type { Meter } from '../types/models/Meter';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction, TableRowAction } from '../types/components/ui/DataTable';
import type { MeterTableProps } from '../types/forms/Meter';

const { fromTable } = useCreateNavigation();
const props = defineProps<MeterTableProps>();
const auth = useAuthStore();
const settings = useServiceSettingsStore();
const deleteEndpoint = computed(() => (auth.canManageMeters ? '/api/meters' : undefined));
const { api, errorText } = useApi();
const items = ref<Meter[]>([]);
const rows = computed<MeterTableRow[]>(() =>
  items.value.map((meter) => ({
    ...meter,
    readingBadge: meterSubmissionBadge(meter),
  })),
);
const total = ref(0);
const page = ref(1);
const preferenceName = computed(() => props.spaceId ? 'space-meters' : props.objectId ? 'object-meters' : 'meters');
const { listQuery, showDeleted } = useServerTablePreferences(preferenceName, () => changePage(1), { paginated: true, restorable: true });
const query = ref('');
const state = ref('all');
const objectId = ref<number | null>(null);
const spaceId = ref<number | null>(null);
const utilityId = ref<number | null>(null);
const uninstalledOption = { id: -1, name: 'Не установлен' };
const extraObjectOptions = [uninstalledOption];
const uninstalledOnly = computed(() => !props.objectId && objectId.value === uninstalledOption.id);
const effectiveObjectId = computed(
  () => props.objectId ?? (uninstalledOnly.value ? null : objectId.value),
);
const objectOnlyOption = { id: -1, name: 'На объекте' };
const extraSpaceOptions = [objectOnlyOption];
const effectiveSpaceId = computed(
  () => props.spaceId ?? (spaceId.value === objectOnlyOption.id ? null : spaceId.value),
);
const installationOptions: SelectOption[] = [
  { value: 'installed', label: 'Да' },
  { value: 'uninstalled', label: 'Нет' },
  { value: 'all', label: 'Не выбрано' },
];
const showObjectFilter = computed(() => !props.objectId && !props.spaceId);
const spaceEndpoint = computed(() => '/api/objects/' + (effectiveObjectId.value ?? 0) + '/spaces');
const spacePlaceholder = computed(() =>
  effectiveObjectId.value ? 'Все места установки' : 'Сначала выберите объект',
);
const filtered = computed(() =>
  objectId.value !== null ||
  spaceId.value !== null ||
  utilityId.value !== null ||
  query.value.trim() !== '' ||
  state.value !== 'all',
);
const loading = ref(false);
const error = ref('');
const detachMeter = ref<Meter>();
const createButtonVariant = computed(() => props.objectId || props.spaceId ? 'secondary' : 'primary');
const createRoute = computed(() =>
  fromTable({
    path: '/meters/new',
    query: { objectId: props.objectId, spaceId: props.spaceId },
  }),
);
const meterColumns: TableColumn<MeterTableRow>[] = [
  { key: 'name', label: 'Прибор' },
  { key: 'installation', label: 'Место установки' },
  { key: 'lastReading', label: 'Показание' },
  { key: 'nextVerificationDate', label: 'Поверка' },
  { key: 'readingDueDate', label: 'Показания' },
];
const columns = computed(() =>
  meterColumns.filter(({ key }) =>
    settings.meterReadingsEnabled || (key !== 'lastReading' && key !== 'readingDueDate'),
  ),
);
let controller: AbortController | undefined;
let timer: ReturnType<typeof setTimeout> | undefined;

function rowRoute(row: Meter) {
  return '/meters/' + row.id;
}

function nextVerificationLabel(date: string) {
  const formatted = formatDate(date);

  return formatted === '—' ? formatted : formatted + ' г.';
}

function meterMenu(row: MeterTableRow): TableRowAction[] {
  if (!auth.canInstallMeters || !row.installation || row.isDeleted) return [];

  return [{
    value: 'detach',
    label: 'Снять счётчик',
    icon: IconPlugOff,
    run: () => { detachMeter.value = row; },
  }];
}

function detached() {
  detachMeter.value = undefined;
  deleted();
}

function deleted() {
  if (!showDeleted.value && items.value.length === 1 && page.value > 1) page.value--;

  void load();
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  const params = new URLSearchParams({ ...listQuery.value,
    ...(showDeleted.value ? { showDeleted: '1' } : {}),
    query: query.value,
    state: uninstalledOnly.value ? 'uninstalled' : state.value,
    page: String(page.value),
  });

  if (effectiveObjectId.value) params.set('objectId', String(effectiveObjectId.value));

  if (effectiveSpaceId.value) params.set('spaceId', String(effectiveSpaceId.value));

  if (utilityId.value) params.set('utilityId', String(utilityId.value));

  if (!props.spaceId && spaceId.value === objectOnlyOption.id) params.set('objectOnly', '1');

  try {
    const result = await api<RegistryList<Meter>>('/api/meters?' + params, {
      signal: current.signal,
    });

    if (current.signal.aborted) return;

    items.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function search() {
  page.value = 1;
  clearTimeout(timer);
  timer = setTimeout(load, 300);
}

function filterChanged() {
  clearTimeout(timer);
  page.value = 1;
  void load();
}

function objectChanged() {
  spaceId.value = null;

  if (uninstalledOnly.value) state.value = 'uninstalled';
  else if (state.value === 'uninstalled') state.value = 'all';

  filterChanged();
}

function resetFilters() {
  objectId.value = null;
  spaceId.value = null;
  utilityId.value = null;
  query.value = '';
  state.value = 'all';
  filterChanged();
}

function changePage(value: number) {
  page.value = value;
  void load();
}

onMounted(load);
onBeforeUnmount(() => {
  controller?.abort();
  clearTimeout(timer);
});
defineExpose({ reload: load });

const createAction = computed<TableCreateAction | undefined>(() => auth.canInstallMeters ? {
  label: 'Добавить прибор учёта',
  mobileText: 'Счетчик',
  to: createRoute.value,
  variant: createButtonVariant.value,
} : undefined);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку списка приборов учёта"
    @action="load"
  />
  <DataTable
    :preference-name="preferenceName"
    mobile-list
    :show-filter-reset="filtered"
    @reset-filters="resetFilters"
    :create-action="createAction"
    @restored="load()"
    :delete-endpoint="deleteEndpoint"
    :row-menu="meterMenu"
    @deleted="deleted"
    :rows="rows"
    :columns="columns"
    caption="Приборы учёта"
    :loading="loading"
    :error="!!error"
    :total="total"
    :page="page"
    :row-route="rowRoute"
    @page-change="changePage"
  >
    <template #filters>
      <DataTableFilters>
        <div>
          <label
            for="meters-search"
            class="form-label"
          >
            Поиск
          </label>
          <input
            id="meters-search"
            v-model="query"
            type="search"
            title="Поиск"
            class="form-control"
            placeholder="Коммуникация, номер, место установки"
            aria-label="Поиск приборов"
            @input="search"
          />
        </div>
        <div
          v-if="showObjectFilter"
        >
          <ReferenceSelect
            id="meters-object-filter"
            v-model="objectId"
            label="Объект"
            endpoint="/api/objects"
            placeholder="Все объекты"
            :extra-options="extraObjectOptions"
            :required="false"
            :allow-create="false"
            :validate-on-blur="false"
            @update:model-value="objectChanged"
          />
        </div>
        <div
          v-if="!props.spaceId"
        >
          <ReferenceSelect
            :key="spaceEndpoint"
            id="meters-space-filter"
            v-model="spaceId"
            label="Помещение"
            :endpoint="spaceEndpoint"
            :extra-options="extraSpaceOptions"
            :placeholder="spacePlaceholder"
            :disabled="!effectiveObjectId"
            :required="false"
            :allow-create="false"
            :validate-on-blur="false"
            @update:model-value="filterChanged"
          />
        </div>
        <div>
          <ReferenceSelect
            id="meters-utility-filter"
            v-model="utilityId"
            label="Коммуникация"
            endpoint="/api/unities"
            placeholder="Все коммуникации"
            :required="false"
            :allow-create="false"
            :validate-on-blur="false"
            @update:model-value="filterChanged"
          />
        </div>
        <div>
          <label
            for="meters-installation-filter"
            class="form-label"
          >
            Установлен
          </label>
          <SelectInput
            id="meters-installation-filter"
            v-model="state"
            label="Установлен"
            :options="installationOptions"
            :disabled="uninstalledOnly"
            @update:model-value="filterChanged"
          />
        </div>
      </DataTableFilters>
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
        {{ row.installation?.name ?? 'Не установлен' }}
      </div>
      <div>
        <span :class="{ 'text-danger': row.verificationExpired }">
          Очередная поверка:
        </span>
        <span class="fw-bold text-blue">
          {{ nextVerificationLabel(row.nextVerificationDate) }}
        </span>
      </div>
    </template>
    <template #cell="{ row, column }">
      <template v-if="column.key === 'name'">
        <strong>
          {{ row.name }}
        </strong>
        <div class="text-secondary">
          {{ row.utility.unit }}
        </div>
      </template>
      <template v-else-if="column.key === 'installation'">
        <Badge
          v-if="!row.installation"
          color="green"
        >
          Не установлен
        </Badge>
        <template v-else>
          {{ row.installation.name }}
        </template>
        <div
          v-if="row.installation?.provider"
          class="text-secondary"
        >
          {{ row.installation.provider.unityProvider.name }}
        </div>
      </template>
      <template v-else-if="column.key === 'lastReading'">
        {{ row.lastReading?.meterRead ?? row.startRead }}
      </template>
      <template v-else-if="column.key === 'nextVerificationDate'">
        <span class="fw-bold text-blue">
          {{ formatDate(row.nextVerificationDate) }}
        </span>
        <div
          v-if="row.verificationExpired"
          class="text-danger"
        >
          Требуется поверка
        </div>
      </template>
      <template v-else-if="column.key === 'readingDueDate'">
        <Badge
          :color="row.readingBadge.color"
          :title="row.readingBadge.title"
        >
          {{ row.readingBadge.label }}
        </Badge>
      </template>
    </template>
  </DataTable>
  <MeterDetachModal
    v-if="detachMeter"
    :meter="detachMeter"
    @close="detachMeter = undefined"
    @updated="detached"
  />
</template>
