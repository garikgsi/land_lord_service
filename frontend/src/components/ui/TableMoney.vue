<script setup lang="ts">
import { computed } from 'vue';
import { formatTableMoney } from '../../use/tableMoney';

const props = defineProps<{ amount: string }>();
const formatted = computed(() => formatTableMoney(props.amount));
</script>

<template>
  <span :class="formatted.valueClass">
    {{ formatted.value }}
  </span>
</template>
