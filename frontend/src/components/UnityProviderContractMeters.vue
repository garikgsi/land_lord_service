<script setup lang="ts">
import { computed, ref } from 'vue';
import { IconPlugOff } from '@tabler/icons-vue';
import DataTable from './ui/DataTable.vue';
import FormModal from './ui/FormModal.vue';
import ReportNotice from './ui/ReportNotice.vue';
import MeterSelect from './MeterSelect.vue';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi, { ApiError } from '../use/api';
import { formatDate } from '../use/dateFormat';
import { dateError } from '../use/meterValidation';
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
const meterId = ref<number | null>(null);
const deadline = ref('');
const error = ref('');
const fields = ref<Record<string, string>>({});
const saving = ref(false);
const disabled = computed(() => saving.value || props.disabled);
const canSubmit = computed(() =>
  !disabled.value && (!!detaching.value || (!!meterId.value && !dateError(deadline.value))),
);
const modalAction = computed(() => detaching.value
  ? { title: 'Снять счетчик?', label: 'Снять', variant: 'btn-danger' }
  : { title: 'Добавить счетчик', label: 'Добавить', variant: 'btn-primary' },
);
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

function clearErrors() {
  error.value = '';
  fields.value = {};
}

function close() {
  if (saving.value) return;

  attaching.value = false;
  detaching.value = undefined;
  meterId.value = null;
  deadline.value = '';
  clearErrors();
}

async function changeMeters() {
  if (!canSubmit.value) return;

  saving.value = true;
  emit('busy', true);
  clearErrors();

  try {
    const endpoint = '/api/unity-provider-contracts/' + props.contract.id + '/meters';
    const result = detaching.value
      ? await api<UnityProviderContract>(endpoint + '/' + detaching.value.id, { method: 'DELETE' })
      : await api<UnityProviderContract>(endpoint, {
          method: 'POST',
          body: JSON.stringify({ meterId: meterId.value, nextVerificationDate: deadline.value }),
        });

    emit('updated', result);
    showNotice(DATA_SAVED_MESSAGE);
    saving.value = false;
    close();
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) fields.value = e.errors;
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
  <FormModal
    v-if="attaching || detaching"
    :title="modalAction.title"
    :busy="saving"
    @close="close"
  >
    <form novalidate
          @submit.prevent="changeMeters">
      <div class="modal-body">
        <p v-if="detaching"
           class="mb-0">
          {{ detaching.name }} будет снят с объекта. Показания и поверки сохранятся.
        </p>
        <MeterSelect
          v-else
          id="supplier-contract-add-meter"
          v-model="meterId"
          v-model:deadline="deadline"
          label="Счетчик"
          placeholder="Выберите свободный счетчик"
          :utility-id="utilityId ?? null"
          :disabled="disabled"
          :error="fields.meterId"
          :deadline-error="fields.nextVerificationDate"
          @update:model-value="clearErrors"
          @update:deadline="clearErrors"
        />
        <ReportNotice v-if="error"
                      :message="error" />
      </div>
      <div class="modal-footer">
        <button type="button"
                class="btn"
                :disabled="saving"
                @click="close">
          Отмена
        </button>
        <button
          type="submit"
          class="btn"
          :class="modalAction.variant"
          :disabled="!canSubmit"
        >
          {{ modalAction.label }}
        </button>
      </div>
    </form>
  </FormModal>
</template>
