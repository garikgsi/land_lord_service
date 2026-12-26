<script setup lang="ts">
import { computed, ref } from 'vue';
import type { ObjectTaxPeriod } from '../types/models/ObjectTaxAccrual';
import type { ApiErrors } from '../types/use/Api';
import useApi, { ApiError } from '../use/api';
import { dateError } from '../use/meterValidation';
import { normalizeObjectTaxAmount, objectTaxAmountError } from '../use/objectTaxValidation';
import FormModal from './ui/FormModal.vue';
import ModalFormActions from './ui/ModalFormActions.vue';
import TextInput from './ui/TextInput.vue';

const props = defineProps<{
  endpoint: string;
  objectName: string;
  taxName: string;
  today: string;
  period: ObjectTaxPeriod;
  periodLabel: string;
  withPayment: boolean;
}>();
const emit = defineEmits<{ close: []; saved: [] }>();
const { api, errorText } = useApi();
const deadline = ref(props.withPayment ? props.today : (props.period.paymentDueDate ?? ''));
const amount = ref('');
const paymentDate = ref(props.today);
const manualPaymentAmount = ref<string>();
const error = ref('');
const errors = ref<ApiErrors>({});
const saving = ref(false);
const paymentAmount = computed({
  get: () => manualPaymentAmount.value ?? amount.value,
  set: (value) => { manualPaymentAmount.value = value; },
});
const paymentSum = computed(() => paymentAmount.value.trim() || amount.value);
const amountError = computed(() => objectTaxAmountError(amount.value));
const title = computed(() => {
  const action = props.withPayment ? 'Начисление и оплата' : 'Начисление';

  return `${props.objectName} · ${action} за «${props.taxName}» — ${props.periodLabel}`;
});
const deadlineError = computed(() => dateError(deadline.value));
const paymentAmountError = computed(() =>
  objectTaxAmountError(paymentSum.value, true),
);
const visiblePaymentAmountError = computed(() => paymentAmount.value ? paymentAmountError.value : undefined);
const paymentDateError = computed(() =>
  dateError(paymentDate.value) || (paymentDate.value > props.today ? 'Дата оплаты не может быть в будущем.' : ''),
);
const canSave = computed(() =>
  !deadlineError.value && !amountError.value &&
  (!props.withPayment || (!paymentAmountError.value && !paymentDateError.value)),
);

function clearErrors() {
  error.value = '';
  errors.value = {};
}

async function save() {
  if (saving.value || !canSave.value) return;

  saving.value = true;
  clearErrors();

  try {
    await api(props.endpoint, {
      method: 'POST',
      body: JSON.stringify({
        periodStart: props.period.periodStart,
        paymentDueDate: deadline.value,
        amount: normalizeObjectTaxAmount(amount.value),
        ...(props.withPayment
          ? {
            payment: {
              paymentDate: paymentDate.value,
              paymentSum: normalizeObjectTaxAmount(paymentSum.value),
            },
          }
          : {}),
      }),
    });

    emit('saved');
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) errors.value = e.errors;
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <FormModal
    :compact="!withPayment"
    :title="title"
    :busy="saving"
    @close="emit('close')"
  >
    <form @input="clearErrors"
          @submit.prevent="save">
      <fieldset class="modal-body pt-0 pb-2"
                :disabled="saving">
        <div v-if="errors.periodStart || error"
             class="alert alert-danger"
             role="alert">
          {{ errors.periodStart || error }}
        </div>
        <div class="d-grid gap-3"
             :class="{ 'object-tax-accrual-payment-fields': withPayment }">
          <div>
            <TextInput
              id="object-accrual-amount"
              v-model="amount"
              label="Начислить, руб."
              inputmode="decimal"
              required
              :error="errors.amount"
              :validation-error="amountError"
            />
          </div>
          <div v-if="withPayment">
            <TextInput
              id="object-accrual-payment-amount"
              v-model="paymentAmount"
              label="Оплачено, руб."
              inputmode="decimal"
              :placeholder="amount"
              :error="errors['payment.paymentSum']"
              :validation-error="visiblePaymentAmountError"
            />
          </div>
          <div>
            <TextInput
              id="object-accrual-deadline"
              v-model="deadline"
              label="Оплатить до"
              type="date"
              required
              :error="errors.paymentDueDate"
              :validation-error="deadlineError"
            />
          </div>
          <div v-if="withPayment">
            <TextInput
              id="object-accrual-payment-date"
              v-model="paymentDate"
              label="Дата оплаты"
              type="date"
              :max="today"
              required
              :error="errors['payment.paymentDate'] || errors.paymentDate"
              :validation-error="paymentDateError"
            />
          </div>
        </div>
      </fieldset>
      <ModalFormActions :can-save="canSave"
                        :saving="saving"
                        @close="emit('close')" />
    </form>
  </FormModal>
</template>

<style scoped>
.object-tax-accrual-payment-fields {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
</style>
