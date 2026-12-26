<script setup lang="ts">
import { IconPlus, IconReceipt, IconX } from '@tabler/icons-vue';
import { computed, nextTick, ref } from 'vue';
import type { ObjectTaxAccrual } from '../types/models/ObjectTaxAccrual';
import type { ObjectTaxPayment } from '../types/models/ObjectTaxPayment';
import { useAuthStore } from '../store/auth';
import type { ApiErrors } from '../types/use/Api';
import useApi, { ApiError } from '../use/api';
import { formatDate } from '../use/dateFormat';
import { compareDecimal } from '../use/decimal';
import { dateError } from '../use/meterValidation';
import { normalizeObjectTaxAmount, objectTaxAmountError } from '../use/objectTaxValidation';
import { formatTableMoney } from '../use/tableMoney';
import DeleteConfirmModal from './ui/DeleteConfirmModal.vue';
import FormModal from './ui/FormModal.vue';
import TextInput from './ui/TextInput.vue';

const props = defineProps<{
  endpoint: string;
  accrual: ObjectTaxAccrual;
  objectName: string;
  canPost: boolean;
  period: string;
  paymentTitle: string;
  today: string;
  addImmediately?: boolean;
}>();
const emit = defineEmits<{ close: []; saved: []; deleted: [] }>();
const auth = useAuthStore();
const { api, errorText } = useApi();
const adding = ref(!!props.addImmediately);
const saving = ref(false);
const paymentToDelete = ref<ObjectTaxPayment>();
const deleting = ref(false);
const deleteError = ref('');
const error = ref('');
const errors = ref<ApiErrors>({});
const form = ref<HTMLFormElement>();
const amount = ref('');
const paymentDate = ref(props.addImmediately ? props.today : '');
const amountError = computed(() => objectTaxAmountError(amount.value, true));
const paymentDateError = computed(() =>
  dateError(paymentDate.value) || (paymentDate.value > props.today ? 'Дата оплаты не может быть в будущем.' : ''),
);
const canSave = computed(() => !amountError.value && !paymentDateError.value);
const title = computed(() => {
  const action = adding.value ? props.paymentTitle : 'Оплаты · ' + props.period;

  return `${props.objectName} · ${action}`;
});
const summaryMoney = new Intl.NumberFormat('ru-RU', {
  useGrouping: false,
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
  trailingZeroDisplay: 'stripIfInteger',
});
const paymentCoverage = computed(() => compareDecimal(props.accrual.paidAmount, props.accrual.amount));
const deletionItem = computed(() => {
  const payment = paymentToDelete.value;

  return payment ? formatDate(payment.paymentDate) + ' · ' + formatTableMoney(payment.paymentSum).value + ' руб.' : undefined;
});
const subtitleClass = computed(() => paymentCoverage.value >= 0 ? 'text-green' : 'text-secondary');
const subtitle = computed(() => {
  if (paymentCoverage.value === 0) return 'Полностью оплачено';

  const { paidAmount, amount } = props.accrual;
  const paid = summaryMoney.format(paidAmount as `${number}`);
  const total = summaryMoney.format(amount as `${number}`);

  return `Оплачено ${paid} руб из ${total} руб`;
});

function clearErrors() {
  error.value = '';
  errors.value = {};
}

async function add() {
  amount.value = '';
  paymentDate.value = props.today;
  clearErrors();
  adding.value = true;
  await nextTick();
  form.value?.querySelector<HTMLInputElement>('[autofocus]')?.focus();
}

function confirmDelete(payment: ObjectTaxPayment) {
  deleteError.value = '';
  paymentToDelete.value = payment;
}

async function deletePayment() {
  const payment = paymentToDelete.value;

  if (!payment || deleting.value) return;

  deleting.value = true;
  deleteError.value = '';

  try {
    await api(props.endpoint + '/' + payment.id, { method: 'DELETE' });
    paymentToDelete.value = undefined;
    emit('deleted');
  } catch (e) {
    deleteError.value = errorText(e);
  } finally {
    deleting.value = false;
  }
}

async function save() {
  if (saving.value || !canSave.value) return;

  saving.value = true;
  clearErrors();

  try {
    await api(props.endpoint, {
      method: 'POST',
      body: JSON.stringify({
        paymentSum: normalizeObjectTaxAmount(amount.value),
        paymentDate: paymentDate.value,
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
    compact
    :title="title"
    :subtitle="subtitle"
    :subtitle-class="subtitleClass"
    :busy="saving || deleting"
    @close="emit('close')"
  >
    <div class="modal-body">
      <ul v-if="!adding && accrual.payments.length"
          class="list-group list-group-flush">
        <li v-for="payment in accrual.payments"
            :key="payment.id"
            class="list-group-item px-0">
          <div class="list-group-item-media">
            <IconReceipt :size="20"
                         class="text-secondary"
                         aria-hidden="true" />
          </div>
          <div class="list-group-item-content">
            <div class="list-group-item-title">
              <time :datetime="payment.paymentDate">
                {{ formatDate(payment.paymentDate) }}
              </time>
              · {{ formatTableMoney(payment.paymentSum).value }} руб.
            </div>
            <div class="list-group-item-description">
              {{ payment.createdByName }}
            </div>
          </div>
          <button
            v-if="auth.isAdmin"
            class="btn btn-icon btn-outline-secondary flex-shrink-0"
            type="button"
            aria-label="Удалить оплату"
            title="Удалить оплату"
            :disabled="deleting"
            @click="confirmDelete(payment)"
          >
            <IconX :size="18"
                   class="text-danger"
                   aria-hidden="true" />
          </button>
        </li>
      </ul>
      <form v-if="adding"
            ref="form"
            @input="clearErrors"
            @submit.prevent="save">
        <div v-if="error"
             class="alert alert-danger"
             role="alert">
          {{ error }}
        </div>
        <fieldset class="d-grid gap-3"
                  :disabled="saving">
          <div>
            <TextInput
              id="object-payment-date"
              v-model="paymentDate"
              label="Дата оплаты"
              type="date"
              :max="today"
              required
              :error="errors.paymentDate"
              :validation-error="paymentDateError"
            />
          </div>
          <div>
            <TextInput
              id="object-payment-amount"
              v-model="amount"
              label="Сумма"
              inputmode="decimal"
              required
              autofocus
              :error="errors.paymentSum"
              :validation-error="amountError"
            />
          </div>
          <div class="d-flex gap-2 justify-content-between">
            <button class="btn btn-info"
                    type="submit"
                    :disabled="!canSave">
              Сохранить
            </button>
            <button class="btn"
                    type="button"
                    @click="emit('close')">
              Закрыть
            </button>
          </div>
        </fieldset>
      </form>
    </div>
    <div v-if="!adding"
         class="modal-footer justify-content-between">
      <button
        v-if="canPost"
        class="btn btn-secondary"
        type="button"
        @click="add"
      >
        <IconPlus :size="18"
                  aria-hidden="true" />
        Внести оплату
      </button>
      <button class="btn ms-auto"
              type="button"
              :disabled="saving"
              @click="emit('close')">
        Закрыть
      </button>
    </div>
  </FormModal>
  <DeleteConfirmModal
    v-if="paymentToDelete"
    title="Удалить оплату"
    message="Удалить этот платёж?"
    :item-name="deletionItem"
    :busy="deleting"
    :error="deleteError"
    @cancel="paymentToDelete = undefined"
    @confirm="deletePayment"
  />
</template>
