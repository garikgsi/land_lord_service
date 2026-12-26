<script setup lang="ts">
import {
  IconAddressBook,
  IconAsteriskSimple,
  IconFileCertificate,
  IconFileText,
  IconGauge,
  IconHistory,
  IconListCheck,
  IconListNumbers,
  IconPlug,
  IconReceipt2,
  IconReportMoney,
  IconUsers,
} from '@tabler/icons-vue';

const icons = {
  main: IconAsteriskSimple,
  accruals: IconReceipt2,
  meters: IconGauge,
  history: IconHistory,
  tenants: IconUsers,
  utilities: IconPlug,
  expenses: IconReportMoney,
  egrn: IconFileCertificate,
  contacts: IconAddressBook,
  contracts: IconFileText,
  readings: IconListNumbers,
  verifications: IconListCheck,
};

defineProps<{ icon: keyof typeof icons; label: string }>();
</script>

<template>
  <component
    :is="icons[icon]"
    :size="30"
    stroke="1.5"
    class="card-tab-icon"
    aria-hidden="true"
  />
  <span class="card-tab-label">
    {{ label }}
  </span>
</template>
