<script setup lang="ts">
import { computed } from 'vue';
import ContractAccruals from '../components/ContractAccruals.vue';
import FormBackButton from '../components/ui/FormBackButton.vue';

const props = defineProps<{ contractId: string; accrualId: string }>();
const contractId = computed(() => Number(props.contractId));
const accrualKey = computed(() => props.contractId + '/' + props.accrualId);
</script>

<template>
  <div class="page-heading d-flex align-items-center">
    <h1>
      Начисление
    </h1>
    <FormBackButton to="/accruals" />
  </div>
  <section class="card">
    <ContractAccruals
      :key="accrualKey"
      :contract-id="contractId"
      :accrual-id="accrualId"
    />
  </section>
</template>
