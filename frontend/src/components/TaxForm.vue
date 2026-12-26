<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { contractPaymentOrderLabels, contractPaymentPeriodLabels } from '../store/contracts';
import type { Tax } from '../types/models/Tax';
import type { ApiErrors } from '../types/use/Api';
import useApi, { ApiError } from '../use/api';
import type { ReferenceOption } from '../types/components/ui/ReferenceInput';
import FormBackButton from './ui/FormBackButton.vue';
import IntInput from './ui/IntInput.vue';
import ModalFormActions from './ui/ModalFormActions.vue';
import SelectInput from './ui/SelectInput.vue';
import TextInput from './ui/TextInput.vue';

const props = defineProps<{
  endpoint: string;
  modal?: boolean;
  record?: Tax;
  backTo?: RouteLocationRaw;
}>();
const emit = defineEmits<{ cancel: []; saved: [record: ReferenceOption] }>();
const { api, errorText } = useApi();
const form = reactive({
  name: props.record?.name ?? '',
  period: String(props.record?.period ?? 'month'),
  paymentOrder: String(props.record?.paymentOrder ?? 'advance'),
  paymentDueDay: String(props.record?.paymentDueDay ?? ''),
  paymentDueLastDay: props.record?.paymentDueLastDay ?? false,
});
const periodOptions = Object.entries(contractPaymentPeriodLabels).map(([value, label]) => ({ value, label }));
const orderOptions = Object.entries(contractPaymentOrderLabels).map(([value, label]) => ({ value, label }));
const isModal = computed(() => !!props.record || !!props.modal);
const bodyClass = computed(() => isModal.value ? 'modal-body' : 'card-body');
const saving = ref(false);
const saveLabel = computed(() => saving.value ? 'Сохраняем…' : 'Создать');
const error = ref('');
const errors = ref<ApiErrors>({});
const validation = computed(() => ({
  name: form.name.trim() ? '' : 'Укажите наименование.',
  paymentDueDay: !form.paymentDueLastDay && form.paymentDueDay &&
    (!/^\d+$/.test(form.paymentDueDay) || Number(form.paymentDueDay) < 1 || Number(form.paymentDueDay) > 31)
    ? 'Укажите число от 1 до 31.'
    : '',
}));
const canSave = computed(() => Object.values(validation.value).every((message) => !message));

function clearErrors() {
  error.value = '';
  errors.value = {};
}

async function save() {
  if (saving.value || !canSave.value) return;

  saving.value = true;
  clearErrors();

  try {
    const saved = await api<ReferenceOption>(props.endpoint, {
      method: props.record ? 'PUT' : 'POST',
      body: JSON.stringify({
        name: form.name.trim(),
        period: form.period,
        paymentOrder: form.paymentOrder,
        paymentDueDay: form.paymentDueLastDay || !form.paymentDueDay ? null : Number(form.paymentDueDay),
        paymentDueLastDay: form.paymentDueLastDay,
      }),
    });

    saving.value = false;
    emit('saved', saved);
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) errors.value = e.errors;
  } finally {
    saving.value = false;
  }
}

defineExpose({ saving });
</script>

<template>
  <form
    @input="clearErrors"
    @change="clearErrors"
    @submit.prevent="save"
  >
    <fieldset
      :class="bodyClass"
      :disabled="saving"
    >
      <div
        v-if="error"
        class="alert alert-danger"
        role="alert"
      >
        {{ error }}
      </div>
      <div class="row g-3">
        <div class="col-12 col-md-6 col-lg-4">
          <TextInput
            id="object-expense-name"
            v-model="form.name"
            label="Наименование"
            maxlength="255"
            required
            :error="errors.name"
            :validation-error="validation.name"
          />
        </div>
        <div class="col-12 col-md-6 col-lg-4">
          <label for="object-expense-periodicity"
                 class="form-label">
            Периодичность
          </label>
          <SelectInput
            id="object-expense-periodicity"
            v-model="form.period"
            label="Периодичность"
            :options="periodOptions"
            :disabled="saving || record?.periodLocked"
          />
          <div
            v-if="errors.period"
            class="invalid-feedback d-block"
          >
            {{ errors.period }}
          </div>
          <div
            v-else-if="record?.periodLocked"
            class="form-hint"
          >
            Периодичность зафиксирована первым начислением.
          </div>
        </div>
        <div class="col-12 col-md-6 col-lg-4">
          <label for="object-expense-order"
                 class="form-label">
            Порядок начисления
          </label>
          <SelectInput
            id="object-expense-order"
            v-model="form.paymentOrder"
            label="Порядок начисления"
            :options="orderOptions"
          />
          <div
            v-if="errors.paymentOrder"
            class="invalid-feedback d-block"
          >
            {{ errors.paymentOrder }}
          </div>
        </div>
        <div class="col-12 col-md-6 col-lg-4">
          <IntInput
            id="object-expense-due-day"
            v-model="form.paymentDueDay"
            class="object-expense-due-day"
            maxlength="2"
            label="Оплатить до"
            :disabled="form.paymentDueLastDay"
            :error="errors.paymentDueDay"
            :validation-error="validation.paymentDueDay"
          >
            <template #prepend>
              <label class="d-flex align-items-center gap-2 mb-0">
                <input
                  v-model="form.paymentDueLastDay"
                  type="checkbox"
                  aria-label="Последний день месяца"
                  class="form-check-input m-0 flex-shrink-0"
                />
                <span class="form-check-label">
                  Последнее
                </span>
              </label>
            </template>
            <template #append>
              <span>
                число месяца
              </span>
            </template>
          </IntInput>
        </div>
      </div>
      <div
        v-if="backTo"
        class="d-flex flex-wrap gap-2 mt-3"
      >
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="saving || !canSave"
          :title="saveLabel"
        >
          {{ saveLabel }}
        </button>
        <FormBackButton :to="backTo" />
      </div>
    </fieldset>
    <ModalFormActions
      v-if="isModal"
      :can-save="canSave"
      :saving="saving"
      @close="emit('cancel')"
    />
  </form>
</template>

<style scoped>
:deep(.object-expense-due-day) {
  flex: none;
  inline-size: calc(2ch + 1.5rem + 2 * var(--tblr-border-width));
  padding-inline: .75rem;
  text-align: center;
  font-variant-numeric: tabular-nums;
}
</style>
