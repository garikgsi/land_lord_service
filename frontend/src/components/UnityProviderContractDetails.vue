<script setup lang="ts">
import { providerContractExpiry } from '../use/providerContractExpiry';
import { computed } from 'vue';
import Badge from './ui/Badge.vue';
import DetailsGrid from './ui/DetailsGrid.vue';
import EntityPreviewBadge from './ui/EntityPreviewBadge.vue';
import {
  unityProviderContractStatusLabels,
  unityProviderContractStatusColors,
} from '../store/unityProviderContracts';
import { formatDate } from '../use/dateFormat';
import type { UnityProviderContractDetailsProps } from '../types/components/ContractDetails';
import type { DetailField } from '../types/components/ui/DetailsGrid';

const props = defineProps<UnityProviderContractDetailsProps>();
const status = computed(() => unityProviderContractStatusLabels[props.contract.status]);
const statusColor = computed(() => unityProviderContractStatusColors[props.contract.status]);
const fields = computed<DetailField[]>(() => [
  {
    label: 'Объект',
    value: props.contract.object.name,
    to: '/objects/' + props.contract.object.id,
  },
  {
    label: 'Поставщик',
    value: props.contract.unityProvider.name,
    to: '/catalogues/unity-providers/' + props.contract.unityProvider.id,
  },
  { label: 'Номер', value: props.contract.contractNum ?? '—' },
  {
    label: 'Дата договора',
    value: props.contract.contractDate ? formatDate(props.contract.contractDate) : '—',
  },
  { label: 'Дата окончания', value: providerContractExpiry(props.contract.expiryDate) },
  {
    label: 'Коммуникации',
    value: props.contract.unities.map((item) => item.name).join(', ') || '—',
  },
]);
</script>

<template>
  <Badge
    :color="statusColor"
    class="mb-3"
  >
    {{ status }}
  </Badge>
  <DetailsGrid :fields="fields" />
  <h3 class="card-title mt-4">
    Счетчики
  </h3>
  <div class="d-flex flex-wrap gap-2">
    <EntityPreviewBadge
      v-for="meter in contract.meters"
      :key="meter.id"
      :to="'/meters/' + meter.id"
      wrap
    >
      {{ meter.name }}
    </EntityPreviewBadge>
    <p
      v-if="!contract.meters.length"
      class="text-secondary mb-0"
    >
      Нет счетчиков
    </p>
  </div>
</template>
