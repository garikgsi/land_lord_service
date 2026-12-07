<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { computed, ref } from 'vue';
import FormModal from './ui/FormModal.vue';
import TextInput from './ui/TextInput.vue';
import {
  amountAfterDiscount,
  discountAmount,
  discountPercent,
  isAccrualDecimal,
  normalizeAccrualDecimal,
} from '../use/accrualDiscount';
import { addDecimal, compareDecimal } from '../use/decimal';
import type {
  ContractAccrualModalState,
  ContractAccrualRequest,
} from '../types/components/ContractAccrualAction';

const props = defineProps<{
  action: ContractAccrualModalState;
  period: string;
  draft?: boolean;
  saving: boolean;
  error: string;
}>();
const emit = defineEmits<{ close: []; save: [request: ContractAccrualRequest] }>();
const baseAmount = props.action.row.amount;
const paymentAmount = ref<string>(props.action.row.remainingAmount);
const paymentDate = ref(
  new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Moscow' }).format(new Date()),
);
const percent = ref('0');
const amount = ref<string>(baseAmount);
const confirmingDiscount = ref(false);
const paymentsToDelete = computed(() => props.action.row.deletablePayments);
const selectedPayment = computed(() => paymentsToDelete.value[0]);
const restoreLabel = computed(() =>
  props.action.row.isHoliday
    ? 'Будет восстановлена сумма каникулярного начисления за'
    : 'Будет начислена полная стоимость по договору за',
);
const paymentPlural = new Intl.PluralRules('ru-RU');
const deletionSummary = computed(() => {
  const count = paymentsToDelete.value.length;
  const paymentWord = paymentPlural.select(count) === 'few' ? 'платежа' : 'платежей';
  const total = paymentsToDelete.value.reduce(
    (sum, payment) => addDecimal(sum, payment.amount),
    '0',
  );

  return count + ' ' + paymentWord + ' на общую сумму ' + formatAmount(total) + ' руб.';
});
const number = new Intl.NumberFormat('ru-RU', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 20,
});
const titles = {
  payment: 'Внести оплату',
  discount: 'Скидка',
  restore: 'Полное начисление',
  delete: 'Удалить оплату',
  deleteAll: 'Удалить оплату',
};
const percentValid = computed(
  () => isAccrualDecimal(percent.value) && compareDecimal(percent.value, '100') <= 0,
);
const amountValid = computed(
  () => isAccrualDecimal(amount.value) && compareDecimal(amount.value, baseAmount) <= 0,
);
const paymentAmountValid = computed(
  () => isAccrualDecimal(paymentAmount.value) && compareDecimal(paymentAmount.value, '0') > 0,
);
const canSubmit = computed(() => {
  switch (props.action.kind) {
    case 'payment':
      return paymentAmountValid.value && !!paymentDate.value;
    case 'discount':
      return percentValid.value && amountValid.value;
    case 'delete':
    case 'deleteAll':
      return !!selectedPayment.value;
    case 'restore':
      return !!props.action.row.fullAccrual;
  }
});
const confirmation = computed(
  () =>
    props.action.kind === 'restore' ||
    props.action.kind === 'delete' ||
    props.action.kind === 'deleteAll' ||
    confirmingDiscount.value,
);
const decreasedBy = computed(() =>
  amountValid.value ? formatAmount(discountAmount(baseAmount, amount.value)) : '',
);
const percentLabel = computed(() => normalizeAccrualDecimal(percent.value).replace('.', ','));
const percentError = computed(() => (percentValid.value ? '' : 'Введите процент от 0 до 100.'));
const amountError = computed(() =>
  amountValid.value ? '' : 'Введите сумму от 0 до ' + formatAmount(baseAmount) + ' руб.',
);
const paymentAmountError = computed(() =>
  paymentAmountValid.value || !paymentAmount.value ? '' : 'Введите положительную сумму оплаты.',
);
const submitLabel = computed(() =>
  props.saving ? 'Сохраняем…' : confirmation.value ? 'Да' : 'ОК',
);
const closeLabel = computed(() => (confirmation.value ? 'Нет' : 'Закрыть'));
const submitClass = computed(() => {
  if (props.action.kind === 'restore') return 'btn-success';

  if (props.action.kind === 'payment') return 'btn-info';

  return 'btn-danger';
});

function formatAmount(value: string): string {
  return number.format(normalizeAccrualDecimal(value) as `${number}`);
}

function updatePercent(value: string) {
  percent.value = value;

  if (percentValid.value) {
    amount.value = amountAfterDiscount(baseAmount, value);
  }
}

function updateAmount(value: string) {
  amount.value = value;

  if (amountValid.value) {
    percent.value = discountPercent(baseAmount, value);
  }
}

function submit() {
  if (props.saving || !canSubmit.value) return;

  switch (props.action.kind) {
    case 'payment':
      emit('save', {
        kind: 'payment',
        amount: normalizeAccrualDecimal(paymentAmount.value),
        paymentDate: paymentDate.value,
      });
      break;
    case 'discount':
      if (!confirmingDiscount.value) {
        confirmingDiscount.value = true;

        return;
      }

      emit('save', { kind: 'discount', amount: normalizeAccrualDecimal(amount.value) });
      break;
    case 'restore':
      if (props.action.row.fullAccrual) {
        emit('save', {
          kind: 'restore',
          amount: props.action.row.fullAccrual.amount,
          expectedCorrectionId: props.action.row.fullAccrual.correctionId,
        });
      }

      break;
    case 'delete':
      if (selectedPayment.value)
        emit('save', { kind: 'delete', paymentId: selectedPayment.value.id });

      break;
    case 'deleteAll':
      emit('save', { kind: 'deleteAll', paymentIds: paymentsToDelete.value.map(({ id }) => id) });
      break;
  }
}
</script>

<template>
  <FormModal
    :title="titles[action.kind]"
    :busy="saving"
    compact
    @close="emit('close')"
  >
    <form @submit.prevent="submit">
      <div class="modal-body">
        <ReportNotice
          v-if="error"
          :message="error"
        />
        <div
          v-if="action.kind === 'payment'"
          class="d-grid gap-3"
        >
          <TextInput
            id="accrual-payment-amount"
            v-model="paymentAmount"
            label="Сумма оплаты"
            inputmode="decimal"
            :disabled="saving"
            :validation-error="paymentAmountError"
            required
          />
          <TextInput
            id="accrual-payment-date"
            v-model="paymentDate"
            label="Дата оплаты"
            type="date"
            :disabled="saving"
            required
          />
        </div>
        <template v-else-if="action.kind === 'discount'">
          <p
            v-if="confirmingDiscount"
            class="mb-0"
          >
            Начисление за
            <strong>
              {{ period }}
            </strong>
            уменьшится на {{ decreasedBy }} руб ({{ percentLabel }} %). Вы уверены, что хотите
            продолжить?
          </p>
          <div
            v-else
            class="d-grid gap-3"
          >
            <TextInput
              id="accrual-discount-percent"
              :model-value="percent"
              label="Скидка %"
              inputmode="decimal"
              :validation-error="percentError"
              required
              @update:model-value="updatePercent"
            />
            <TextInput
              id="accrual-discount-amount"
              :model-value="amount"
              label="Сумма начисления"
              inputmode="decimal"
              :validation-error="amountError"
              required
              @update:model-value="updateAmount"
            />
          </div>
        </template>
        <p
          v-else-if="action.kind === 'restore' && action.row.fullAccrual"
          class="mb-0"
        >
          {{ restoreLabel }}
          <strong>
            {{ period }}
          </strong>
          на сумму {{ formatAmount(action.row.fullAccrual.amount) }} руб.
          <template v-if="!draft">
            Возможно образование задолженности.
          </template>
          Продолжить?
        </p>
        <template v-else>
          <p
            v-if="action.kind === 'deleteAll' && paymentsToDelete.length > 1"
            class="mb-0"
          >
            За
            <strong>
              {{ period }}
            </strong>
            будут удалены {{ deletionSummary }}
            <template v-if="!draft">
              Возможно образование задолженности.
            </template>
            Продолжить?
          </p>
          <p
            v-else-if="selectedPayment"
            class="mb-0"
          >
            Оплата за
            <strong>
              {{ period }}
            </strong>
            на сумму {{ formatAmount(selectedPayment.amount) }} руб. будет аннулирована, возможно
            образование задолженности. Вы уверены, что хотите продолжить?
          </p>
        </template>
      </div>
      <div class="modal-footer justify-content-between">
        <button
          type="submit"
          class="btn"
          :class="submitClass"
          :disabled="saving || !canSubmit"
          :title="submitLabel"
        >
          {{ submitLabel }}
        </button>
        <button
          type="button"
          class="btn ms-auto"
          :disabled="saving"
          @click="emit('close')"
        >
          {{ closeLabel }}
        </button>
      </div>
    </form>
  </FormModal>
</template>
