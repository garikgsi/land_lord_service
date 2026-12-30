<script setup lang="ts">
import { computed } from 'vue';
import type { PaymentDueDayProps } from '../../types/components/ui/PaymentFields';
import { validPaymentDay } from '../../use/contractValidation';
import IntInput from './IntInput.vue';

const props = defineProps<PaymentDueDayProps>();
const day = defineModel<string>({ required: true });
const lastDay = defineModel<boolean>('lastDay', { required: true });
const dayError = computed(() => props.error || (
  day.value && !lastDay.value && !validPaymentDay(day.value) ? props.validationError : ''
));
</script>

<template>
  <IntInput
    :id="id"
    class="contract-payment-day"
    v-model="day"
    label="Оплатить до"
    maxlength="2"
    title="Число месяца от 1 до 28"
    :accept-value="validPaymentDay"
    :required="!optional && !lastDay"
    :disabled="disabled || lastDay"
    :error="dayError"
    :validation-error="validationError"
  >
    <template #prepend>
      <label class="d-flex align-items-center gap-2 mb-0">
        <input
          v-model="lastDay"
          type="checkbox"
          aria-label="Последнее число месяца"
          class="form-check-input m-0 flex-shrink-0"
          :disabled="disabled"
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
</template>

<style>
.contract-payment-day {
  flex: none;
  inline-size: calc(2ch + 1.5rem + 2 * var(--tblr-border-width));
  padding-inline: .75rem;
  text-align: center;
  font-variant-numeric: tabular-nums;
}
</style>
