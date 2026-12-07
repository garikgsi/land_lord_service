<script setup lang="ts">
import { IconReceipt, IconTrash } from '@tabler/icons-vue';
import { computed } from 'vue';
import FormModal from './ui/FormModal.vue';
import type { ContractAccrual } from '../types/models/ContractAccrual';

const props = defineProps<{
  period: string;
  securityDeposit?: boolean;
  payments: ContractAccrual['payments'];
  deletablePayments: ContractAccrual['deletablePayments'];
}>();
const emit = defineEmits<{ close: []; requestDelete: [paymentId: number] }>();
const sortedPayments = computed(() =>
  [...props.payments]
    .sort((left, right) => right.date.localeCompare(left.date) || right.id - left.id)
    .map((payment) => ({
      ...payment,
      authorLabel: (payment.isDepositCredit ? 'Зачёл ' : 'Внес ') + payment.createdByName,
    })),
);
const title = computed(() =>
  props.securityDeposit ? 'Оплата обеспечительного платежа' : 'Платежи за ' + props.period,
);
const deletableIds = computed(() => new Set(props.deletablePayments.map(({ id }) => id)));
const amount = new Intl.NumberFormat('ru-RU', {
  minimumFractionDigits: 2,
  maximumFractionDigits: 2,
});
const date = new Intl.DateTimeFormat('ru-RU', {
  day: '2-digit',
  month: '2-digit',
  year: 'numeric',
  timeZone: 'UTC',
});
</script>

<template>
  <FormModal
    :title="title"
    compact
    @close="emit('close')"
  >
    <ul
      v-if="sortedPayments.length"
      class="list-group list-group-flush"
    >
      <li
        v-for="payment in sortedPayments"
        :key="payment.id"
        class="list-group-item"
      >
        <div class="list-group-item-media">
          <IconReceipt
            :size="20"
            class="text-secondary"
            aria-hidden="true"
          />
        </div>
        <div class="list-group-item-content">
          <div class="list-group-item-title text-wrap text-break">
            {{ payment.authorLabel }}
            <time
              class="text-nowrap"
              :datetime="payment.date"
            >
              {{ date.format(new Date(payment.date)) }}
            </time>
          </div>
          <div class="list-group-item-description">
            {{ amount.format(payment.amount) }}&nbsp;руб.
          </div>
        </div>
        <div
          v-if="deletableIds.has(payment.id)"
          class="list-group-item-actions"
        >
          <button
            type="button"
            class="btn btn-outline-secondary btn-sm btn-icon"
            :aria-label="
              'Удалить оплату от ' +
                date.format(new Date(payment.date)) +
                ' на сумму ' +
                amount.format(payment.amount) +
                ' руб.'
            "
            title="Удалить оплату"
            @click="emit('requestDelete', payment.id)"
          >
            <IconTrash
              :size="18"
              aria-hidden="true"
            />
          </button>
        </div>
      </li>
    </ul>
    <p
      v-else
      class="modal-body m-0 text-secondary"
    >
      За этот период платежей нет.
    </p>
  </FormModal>
</template>
