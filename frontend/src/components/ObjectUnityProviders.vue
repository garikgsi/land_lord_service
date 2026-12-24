<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import useCreateNavigation from '../use/createNavigation';
import Badge from './ui/Badge.vue';
import EntityPreviewBadge from './ui/EntityPreviewBadge.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import { IconPencilPlus, IconPlug, IconTrash } from '@tabler/icons-vue';
import { presentObjectUtilityRow } from '../use/objectUtilities';
import type { ObjectUtilityData, ObjectUtilityRow } from '../types/components/ObjectUtilities';
import type { Meter } from '../types/models/Meter';
import type { FormState } from '../types/components/FormState';
import DataTable from './ui/DataTable.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import DeleteConfirmModal from './ui/DeleteConfirmModal.vue';
import MeterAttachModal from './MeterAttachModal.vue';
import MeterReadingCreateModal from './MeterReadingCreateModal.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import SelectInput from './ui/SelectInput.vue';
import { unityProviderContractStatusLabels } from '../store/unityProviderContracts';
import type { SelectOption } from '../types/components/ui/SelectInput';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import type { ObjectUnityProvidersProps } from '../types/forms/Meter';
import type { RegistryList } from '../types/api/Registry';
import type { TableColumn, TableCreateAction, TableRowAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<ObjectUnityProvidersProps>();
const auth = useAuthStore();
const settings = useServiceSettingsStore();
const { api, errorText } = useApi();
const items = ref<ObjectUtilityData[]>([]);
const total = ref(0);
const providerId = ref<number | null>(null);
const unityId = ref<number | null>(null);
const status = ref('all');
const withMeters = ref(false);
const statusOptions: SelectOption[] = [
  { value: 'all', label: 'Все статусы' },
  ...Object.entries(unityProviderContractStatusLabels).map(([value, label]) => ({ value, label })),
];
const page = ref(1);
const preferenceName = 'object-utilities';
const { listQuery, showDeleted } = useServerTablePreferences(preferenceName, () => void load(1), { paginated: true, restorable: true });
const rows = computed(() => items.value.map((row) => ({
  ...presentObjectUtilityRow(row, settings.meterReadingsEnabled),
  isDeleted: row.contract?.isDeleted,
})));
const filtered = computed(
  () => !!(providerId.value || unityId.value || status.value !== 'all' || withMeters.value),
);
const readingMeter = ref<Meter | null>(null);
const readingModal = ref<Pick<FormState, 'saving'> | null>(null);
const meterTarget = ref<{
  objectId: number;
  utilityId: number;
  contractId?: number;
  objectUnityProviderId: number | null;
}>();
const installingMeter = ref(false);
const contractToDelete = ref<ObjectUtilityRow['contract']>(null);
const deleting = ref(false);
const deleteError = ref('');
const deleteItemName = computed(() => {
  const contract = contractToDelete.value;

  return contract?.contractNum
    ? contract.unityProvider.name + ' · № ' + contract.contractNum
    : contract?.unityProvider.name;
});
const deleteMessage = computed(() => contractToDelete.value?.meters.length
  ? 'Договор будет помечен удалённым, а его счётчики будут сняты с объекта. Показания и поверки сохранятся.'
  : 'Договор поставщика будет помечен удалённым. Данные сохранятся.');
const createRoute = computed(() =>
  fromTable({
    path: '/unity-provider-contracts/new',
    query: { objectId: String(props.objectId) },
  }),
);
const loading = ref(false);
const error = ref('');
let controller: AbortController | undefined;
const columns: TableColumn<ObjectUtilityRow>[] = [
  { key: 'unity', label: 'Коммуникация', value: (row) => row.unity?.name ?? '—' },
  { key: 'unityProvider', label: 'Поставщик' },
  { key: 'contractNumLabel', label: 'Номер', value: (row) => row.contractNumLabel },
  { key: 'expiryLabel', label: 'Дата окончания', value: (row) => row.expiryLabel },
  { key: 'statusLabel', label: 'Статус' },
  { key: 'meters', label: 'Счетчик' },
];

function rowMenu(row: ObjectUtilityRow): TableRowAction[] {
  if (row.contract?.isDeleted) return [];

  const actions: TableRowAction[] = (auth.canEditMeterReadings ? row.meters : []).map((meter) => ({
    value: 'reading-' + meter.id,
    label: 'Внести показания',
    description: meter.name,
    icon: IconPencilPlus,
    disabled: readingModal.value?.saving,
    run: () => { readingMeter.value = meter; },
  }));

  const { contract, unity, objectUnityProviderId } = row;

  if (auth.canInstallMeters) {
    actions.unshift({
      value: 'attach-meter',
      label: 'Добавить счетчик',
      icon: IconPlug,
      disabled: installingMeter.value || !unity?.useMeter || (!contract && !objectUnityProviderId),
      run: () => {
        if (unity?.useMeter) {
          meterTarget.value = {
            objectId: props.objectId,
            utilityId: unity.id,
            contractId: contract?.id,
            objectUnityProviderId,
          };
        }
      },
    });
  }

  if (auth.canManageRentalRegistry && contract) {
    actions.push({
      value: 'delete-contract',
      label: 'Удалить',
      icon: IconTrash,
      iconColor: 'danger',
      disabled: deleting.value,
      run: () => {
        deleteError.value = '';
        contractToDelete.value = contract;
      },
    });
  }

  return actions;
}

function restoreEndpoint(row: ObjectUtilityRow) {
  return row.contract ? '/api/unity-provider-contracts/' + row.contract.id + '/restore' : undefined;
}

function rowRoute(row: ObjectUtilityRow) {
  if (row.contract) return '/unity-provider-contracts/' + row.contract.id;

  return {
    path: '/unity-provider-contracts',
    query: { objectId: String(props.objectId), unityProviderId: String(row.unityProvider.id) },
  };
}

function providerTitleClass(row: ObjectUtilityRow) {
  const color = row.contract?.status === 'active' ? 'text-green' : 'text-red';

  return 'list-group-item-status-title ' + color;
}

function contractLabel(row: ObjectUtilityRow) {
  if (!row.contract) return 'Без договора';

  return row.contract.contractNum ? 'Договор № ' + row.contract.contractNum : 'Договор';
}

function resetFilters() {
  providerId.value = null;
  unityId.value = null;
  status.value = 'all';
  withMeters.value = false;
}

async function attachMeter(meterId: number) {
  const target = meterTarget.value;

  if (!target) return;

  if (target.contractId) {
    await api('/api/unity-provider-contracts/' + target.contractId + '/meters', {
      method: 'POST',
      body: JSON.stringify({ meterId }),
    });
  } else {
    await api('/api/meters/' + meterId + '/installation', {
      method: 'PUT',
      body: JSON.stringify({
        objectId: target.objectId,
        objectUnityProviderId: target.objectUnityProviderId,
        utilityId: target.utilityId,
        requireUninstalled: true,
      }),
    });
  }

  await load();
}

async function readingCreated() {
  readingMeter.value = null;
  await load();
}

async function deleteContract() {
  const contract = contractToDelete.value;

  if (!contract || deleting.value) return;

  deleting.value = true;
  deleteError.value = '';

  try {
    await api('/api/unity-provider-contracts/' + contract.id, { method: 'DELETE' });
    contractToDelete.value = null;
    await load();
  } catch (e) {
    deleteError.value = errorText(e);
  } finally {
    deleting.value = false;
  }
}

async function load(nextPage = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const params = new URLSearchParams({
      ...listQuery.value,
      page: String(nextPage),
      ...(providerId.value ? { unityProviderId: String(providerId.value) } : {}),
      ...(unityId.value ? { unityId: String(unityId.value) } : {}),
      status: status.value,
      withMeters: withMeters.value ? '1' : '0',
      ...(showDeleted.value ? { showDeleted: '1' } : {}),
    });
    const result = await api<RegistryList<ObjectUtilityData>>(
      '/api/objects/' + props.objectId + '/unity-providers/table?' + params,
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    const lastPage = Math.max(1, Math.ceil(result.total / result.pageSize));

    if (nextPage > lastPage) {
      await load(lastPage);

      return;
    }

    items.value = result.items;
    total.value = result.total;
    page.value = result.page;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

watch([providerId, unityId, status, withMeters, () => props.objectId], () => void load(1));
onBeforeUnmount(() => controller?.abort());
onBeforeRouteLeave(() => !auth.user || (!readingModal.value?.saving && !deleting.value && !installingMeter.value));
onMounted(() => void load());

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: 'Добавить договор поставщика',
  mobileText: 'Договор',
  to: createRoute.value,
  variant: 'secondary',
} : undefined);
</script>

<template>
  <div class="object-utilities">
    <ReportNotice
      v-if="error"
      :message="error"
    />
    <DataTable
      :preference-name="preferenceName"
      mobile-list
      :mobile-title="(row) => row.unityProvider.name"
      :mobile-title-class="providerTitleClass"
      :show-filter-reset="filtered"
      @reset-filters="resetFilters"
      :create-action="createAction"
      :rows="rows"
      :columns="columns"
      :row-menu="rowMenu"
      :restore-endpoint="restoreEndpoint"
      @restored="load()"
      caption="Поставщики и счетчики"
      :row-route="rowRoute"
      :loading="loading"
      :error="!!error"
      :total="total"
      :page="page"
      @page-change="load"
    >
      <template #filters>
        <DataTableFilters>
          <div>
            <ReferenceSelect
              id="object-provider-filter"
              v-model="providerId"
              label="Поставщик"
              endpoint="/api/unity-providers"
              placeholder="Все поставщики"
              :allow-create="false"
              :required="false"
              :validate-on-blur="false"
            />
          </div>
          <div>
            <ReferenceSelect
              id="object-unity-filter"
              v-model="unityId"
              label="Коммуникация"
              endpoint="/api/unities"
              placeholder="Все коммуникации"
              :allow-create="false"
              :required="false"
              :validate-on-blur="false"
            />
          </div>
          <div>
            <label
              for="object-contract-status-filter"
              class="form-label"
            >
              Статус
            </label>
            <SelectInput
              id="object-contract-status-filter"
              v-model="status"
              label="Статус договора"
              :options="statusOptions"
            />
          </div>
          <div>
            <label class="form-check form-switch">
              <input
                v-model="withMeters"
                type="checkbox"
                role="switch"
                class="form-check-input"
              />
              <span class="form-check-label">
                Со счетчиком
              </span>
            </label>
          </div>
        </DataTableFilters>
      </template>
      <template #mobileMeta="{ row }">
        <Badge
          v-if="row.unity"
          color="blue"
          class="list-item-meta-badge flex-shrink-0"
          size="small"
          wrap
        >
          {{ row.unity.name }}
        </Badge>
      </template>
      <template #mobileDetails="{ row }">
        <div
          class="d-flex flex-wrap column-gap-2"
          :class="{ 'object-utility-contract-spaced': row.unity }"
        >
          <span>
            {{ contractLabel(row) }}
          </span>
          <span
            v-if="row.contract"
            class="ms-auto text-end text-nowrap"
            :class="{ 'text-orange': row.expiryAttention, 'text-blue': row.contract.expiryDate && !row.expiryAttention }"
          >
            <template v-if="row.contract.expiryDate">
              до
            </template>
            {{ row.expiryLabel }}
          </span>
        </div>
        <div class="d-flex flex-wrap gap-1 py-1">
          <EntityPreviewBadge
            v-for="meter in row.meters"
            :key="meter.id"
            :to="'/meters/' + meter.id"
            :color="meter.badgeColor"
            size="small"
            wrap
          >
            {{ meter.name }}
          </EntityPreviewBadge>
          <Badge
            v-if="!row.meters.length"
            color="secondary"
            size="small"
          >
            Без счетчика
          </Badge>
        </div>
      </template>
      <template #cell="{ row, column }">
        <div
          v-if="column.key === 'meters'"
          class="d-flex flex-wrap gap-2"
        >
          <div
            v-for="meter in row.meters"
            :key="meter.id"
            class="d-inline-flex align-items-center gap-1 mw-100"
          >
            <EntityPreviewBadge
              :to="'/meters/' + meter.id"
              :color="meter.badgeColor"
              wrap
            >
              {{ meter.name }}
            </EntityPreviewBadge>
          </div>
          <span
            v-if="!row.meters.length"
            class="text-secondary"
          >
            Нет счетчиков
          </span>
        </div>
        <template v-else-if="column.key === 'statusLabel'">
          <Badge
            v-if="row.contract"
            :color="row.statusColor"
          >
            {{ row.statusLabel }}
          </Badge>
          <span v-else>
            —
          </span>
        </template>
        <div
          v-else-if="column.key === 'unityProvider'"
          class="d-flex align-items-center gap-2"
        >
          <span>
            {{ row.unityProvider.name }}
          </span>
        </div>
        <template v-else>
          {{ column.value?.(row) }}
        </template>
      </template>
    </DataTable>
  </div>
  <DeleteConfirmModal
    v-if="contractToDelete"
    :item-name="deleteItemName"
    :message="deleteMessage"
    :busy="deleting"
    :error="deleteError"
    @cancel="contractToDelete = null"
    @confirm="deleteContract"
  />
  <MeterAttachModal
    v-if="meterTarget"
    id="object-utility-add-meter"
    :utility-id="meterTarget.utilityId"
    :install="attachMeter"
    @close="meterTarget = undefined"
    @busy="installingMeter = $event"
  />
  <MeterReadingCreateModal
    v-if="auth.canEditMeterReadings && readingMeter"
    ref="readingModal"
    :meter="readingMeter"
    @close="readingMeter = null"
    @saved="readingCreated"
  />
</template>

<style scoped>
.object-utility-contract-spaced {
  padding-block-start: 3px;
}
</style>
