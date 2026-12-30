<script setup lang="ts">
import { contractPaymentOrderLabels } from '../../store/contracts';
import type { PaymentFieldProps } from '../../types/components/ui/PaymentFields';
import type { ContractPaymentOrder } from '../../types/models/Contract';

defineProps<PaymentFieldProps>();
const order = defineModel<ContractPaymentOrder>({ required: true });
</script>

<template>
  <label class="form-label"
         :for="id">
    Порядок оплаты
  </label>
  <select
    :id="id"
    v-model="order"
    class="form-select"
    :class="{ 'is-invalid': error }"
    :disabled="disabled"
  >
    <option v-for="(label, value) in contractPaymentOrderLabels"
            :key="value"
            :value="value">
      {{ label }}
    </option>
  </select>
  <div v-if="error"
       class="invalid-feedback">
    {{ error }}
  </div>
</template>
