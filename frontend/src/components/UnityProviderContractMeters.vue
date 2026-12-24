<script setup lang="ts">
import { computed, ref } from 'vue';
import { IconPlugOff } from '@tabler/icons-vue';
import DataTable from './ui/DataTable.vue';
import FormModal from './ui/FormModal.vue';
import ReportNotice from './ui/ReportNotice.vue';
import MeterAttachModal from './MeterAttachModal.vue';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import { formatDate } from '../use/dateFormat';
import { showNotice } from '../use/notice';
import { DATA_SAVED_MESSAGE } from '../messages';
import type { UnityProviderContractMetersProps } from '../types/components/UnityProviderContractMeters';
import type { TableColumn, TableCreateAction, TableRowAction } from '../types/components/ui/DataTable';
import type { Meter } from '../types/models/Meter';
import type { UnityProviderContract } from '../types/models/UnityProviderContract';

const props = defineProps<UnityProviderContractMetersProps>();
const emit = defineEmits<{ updated: [contract: UnityProviderContract]; busy: [busy: boolean] }>();
const { api, errorText } = useApi();
const auth = useAuthStore();
const settings = useServiceSettingsStore();
const attaching = ref(false);
const detaching = ref<Meter>();
const error = ref('');
const saving = ref(false);
const disabled = computed(() => saving.value || props.disabled);
const rowMenu = computed(() =>
  !props.contract.isDeleted && (auth.canInstallMeters || auth.user?.roles.includes('ROLE_DIRECTOR'))
    ? menu
    : undefined,
);
const columns = computed<TableColumn<Meter>[]>(() => [
  { key: 'name', label: 'Прибор' },
  { key: 'serialNumber', label: 'Серийный номер', value: (row) => row.serialNumber || '—' },
  ...(settings.meterReadingsEnabled ? [{
    key: 'lastReading' as const,
    label: 'Показание',
    value: (row: Meter) => row.lastReading?.meterRead ?? row.startRead,
  }] : []),
  { key: 'nextVerificationDate', label: 'Поверка' },
]);
const createAction = computed<TableCreateAction | undefined>(() =>
  auth.canInstallMeters && props.utilityId && !props.contract.isDeleted
    ? {
        label: 'Добавить счётчик',
        mobileText: 'Счетчик',
        variant: 'secondary',
        disabled: !!disabled.value,
        run: () => { attaching.value = true; },
      }
    : undefined,
);

function menu(meter: Meter): TableRowAction[] {
  if (disabled.value) return [];

  return [{
    value: 'detach',
    label: 'Снять счетчик',
    icon: IconPlugOff,
    run: () => { detaching.value = meter; },
  }];
}

function closeDetach() {
  if (saving.value) return;

  detaching.value = undefined;
  error.value = '';
}

async function attachMeter(meterId: number) {
  const result = await api<UnityProviderContract>('/api/unity-provider-contracts/' + props.contract.id + '/meters', {
    method: 'POST',
    body: JSON.stringify({ meterId }),
  });

  emit('updated', result);
}

async function detachMeter() {
  if (!detaching.value || disabled.value) return;

  saving.value = true;
  emit('busy', true);
  error.value = '';

  try {
    const endpoint = '/api/unity-provider-contracts/' + props.contract.id + '/meters/' + detaching.value.id;
    const result = await api<UnityProviderContract>(endpoint, { method: 'DELETE' });

    emit('updated', result);
    showNotice(DATA_SAVED_MESSAGE);
    detaching.value = undefined;
  } catch (e) {
    error.value = errorText(e);
  } finally {
    saving.value = false;
    emit('busy', false);
  }
}

function meterRoute(meter: Meter) {
  return '/meters/' + meter.id;
}
</script>

<template>
  <DataTable
    preference-name="provider-meters"
    caption="Счетчики договора"
    hide-heading
    mobile-list
    client-pagination
    empty-text="К договору пока не привязаны счетчики."
    :rows="contract.meters"
    :columns="columns"
    :create-action="createAction"
    :row-route="meterRoute"
    :row-menu="rowMenu"
  >
    <template #mobileDetails="{ row }">
      <div v-if="row.serialNumber">
        № {{ row.serialNumber }}
      </div>
      <div v-if="settings.meterReadingsEnabled">
        Показание {{ row.lastReading?.meterRead ?? row.startRead }} {{ row.utility.unit }}
      </div>
      <div :class="{ 'text-danger': row.verificationExpired }">
        Поверка {{ formatDate(row.nextVerificationDate) }}
      </div>
    </template>
    <template #cell="{ row, column }">
      <span v-if="column.key === 'nextVerificationDate'"
            :class="{ 'text-danger': row.verificationExpired }">
        {{ formatDate(row.nextVerificationDate) }}
      </span>
      <template v-else-if="column.value">
        {{ column.value(row) }}
      </template>
      <template v-else>
        {{ row.name }}
      </template>
    </template>
  </DataTable>
  <MeterAttachModal
    v-if="attaching && utilityId"
    id="supplier-contract-add-meter"
    :utility-id="utilityId"
    :disabled="disabled"
    :install="attachMeter"
    @close="attaching = false"
    @busy="emit('busy', $event)"
  />
  <FormModal
    v-if="detaching"
    title="Снять счетчик?"
    :busy="saving"
    @close="closeDetach"
  >
    <form novalidate
          @submit.prevent="detachMeter">
      <div class="modal-body">
        <p class="mb-0">
          {{ detaching.name }} будет снят с объекта. Показания и поверки сохранятся.
        </p>
        <ReportNotice v-if="error"
                      :message="error" />
      </div>
      <div class="modal-footer">
        <button type="button"
                class="btn"
                :disabled="saving"
                @click="closeDetach">
          Отмена
        </button>
        <button
          type="submit"
          class="btn btn-danger"
          :disabled="disabled"
        >
          Снять
        </button>
      </div>
    </form>
  </FormModal>
</template>
