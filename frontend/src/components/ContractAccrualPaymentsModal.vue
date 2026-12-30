<script setup lang="ts">
import { formatDate } from '../use/dateFormat';
import { formatMoney } from '../use/moneyFormat';
import { IconReceipt, IconTrash } from '@tabler/icons-vue';
import { computed } from 'vue';
import FormModal from './ui/FormModal.vue';
import ActionMenu from './ui/ActionMenu.vue';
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
      allocationLabel: payment.appliedAmount && payment.appliedAmount !== payment.amount
        ? 'В счёт начисления ' + formatMoney(payment.appliedAmount) + ' ₽'
        : '',
      authorLabel: payment.isWalletCredit
        ? 'Автоматически из кошелька'
        : (payment.isDepositCredit ? 'Зачёл ' : 'Внес ') + payment.createdByName,
    })),
);
const title = computed(() =>
  props.securityDeposit ? 'Оплата обеспечительного платежа' : 'Платежи за ' + props.period,
);
const deletableIds = computed(() => new Set(props.deletablePayments.map(({ id }) => id)));
const paymentActions = [{ value: 'delete', label: 'Удалить оплату', icon: IconTrash, iconColor: 'danger' }] as const;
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
              {{ formatDate(payment.date) }}
            </time>
          </div>
          <div class="list-group-item-description">
            {{ formatMoney(payment.amount) }}&nbsp;руб.
          </div>
          <div
            v-if="payment.allocationLabel"
            class="list-group-item-description"
          >
            {{ payment.allocationLabel }}
          </div>
        </div>
        <div class="list-group-item-actions">
          <ActionMenu
            :label="'Действия с оплатой от ' + formatDate(payment.date) + ' на сумму ' + formatMoney(payment.amount) + ' руб.'"
            variant="ghost-secondary"
            :items="paymentActions"
            :disabled="!deletableIds.has(payment.id)"
            icon-only
            floating
            @select="emit('requestDelete', payment.id)"
          />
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
