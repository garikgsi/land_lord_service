<script setup lang="ts">
import { computed } from 'vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import { contractAccrualTypeLabels } from '../store/contracts';
import type { ContractAccrualType } from '../types/models/ContractAccrual';

const props = defineProps<{
  report?: boolean;
  contract?: boolean;
  periods: readonly string[];
  periodLabel: (period: string) => string;
  changed: boolean;
}>();
const emit = defineEmits<{ reset: [] }>();

const periodMonth = defineModel<string>('periodMonth', { required: true });
const accrualType = defineModel<ContractAccrualType | ''>('accrualType', { required: true });
const renterId = defineModel<number | null>('renterId', { default: null });
const objectId = defineModel<number | null>('objectId', { default: null });

const idPrefix = computed(() => {
  if (props.report) return 'accrual-report';

  return props.contract ? 'contract-accrual' : 'accrual';
});
const periodId = computed(() => idPrefix.value + '-period-filter');
const typeId = computed(() => idPrefix.value + '-type-filter');
const renterFilterId = computed(() => idPrefix.value + '-renter-filter');
const objectFilterId = computed(() => idPrefix.value + '-object-filter');
const accrualTypes = computed<ContractAccrualType[]>(() =>
  props.report ? ['rent', 'utility'] : ['rent', 'utility', 'securityDeposit'],
);
</script>

<template>
  <DataTableFilters
    :reset="changed"
    reset-label="Очистить фильтры"
    @reset="emit('reset')"
  >
    <div class="col-12 col-lg-3">
      <label
        :for="periodId"
        class="form-label"
      >
        Период
      </label>
      <select
        :id="periodId"
        v-model="periodMonth"
        class="form-select"
      >
        <option
          v-if="!report"
          value=""
        >
          Все периоды
        </option>
        <option
          v-for="option in periods"
          :key="option"
          :value="option"
        >
          {{ periodLabel(option) }}
        </option>
      </select>
    </div>
    <div class="col-12 col-lg-3">
      <label
        :for="typeId"
        class="form-label"
      >
        Тип начисления
      </label>
      <select
        :id="typeId"
        v-model="accrualType"
        class="form-select"
      >
        <option value="">
          Все типы
        </option>
        <option
          v-for="value in accrualTypes"
          :key="value"
          :value="value"
        >
          {{ contractAccrualTypeLabels[value] }}
        </option>
      </select>
    </div>
    <div
      v-if="!contract"
      class="col-12 col-lg-3"
    >
      <ReferenceSelect
        :id="renterFilterId"
        v-model="renterId"
        label="Арендатор"
        endpoint="/api/renters"
        :required="false"
        :allow-create="false"
        :validate-on-blur="false"
      />
    </div>
    <div
      v-if="!contract"
      class="col-12 col-lg-3"
    >
      <ReferenceSelect
        :id="objectFilterId"
        v-model="objectId"
        label="Объект"
        endpoint="/api/objects"
        :required="false"
        :allow-create="false"
        :validate-on-blur="false"
      />
    </div>
    <slot>
    </slot>
  </DataTableFilters>
</template>
