<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import { onMounted, ref } from 'vue';
import RentalContractsTable from './RentalContractsTable.vue';
import ContractDetailsModal from './ContractDetailsModal.vue';
import UnityProviderContractsTable from './UnityProviderContractsTable.vue';
import useApi from '../use/api';
import type { Contract } from '../types/models/Contract';
import type { RegistryList } from '../types/api/Registry';

const { api, errorText } = useApi();
const contracts = ref<Contract[]>([]);
const selectedContractId = ref<number | null>(null);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => void load(1));
const total = ref(0);
const loading = ref(false);
const error = ref('');

async function load(value = page.value) {
  page.value = value;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Contract>>(
      '/api/dashboard/legal/contracts?' + new URLSearchParams({ page: String(page.value), ...sortQuery.value }),
    );

    contracts.value = result.items;
    total.value = result.total;
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

onMounted(() => load());
</script>

<template>
  <section class="card mb-4">
    <ReportNotice
      v-if="error"
      :message="error"
      action-label="Повторить"
      action-title="Повторить загрузку данных по договорам"
      @action="load()"
    />
    <RentalContractsTable
      :items="contracts"
      :total="total"
      :page="page"
      :loading="loading"
      :error="!!error"
      caption="Действующие договоры аренды"
      show-actions
      preview
      @preview="selectedContractId = $event.id"
      @updated="load()"
      @page-change="load"
      @sort-change="changeSort"
    />
  </section>
  <section class="card mb-4">
    <UnityProviderContractsTable dashboard />
  </section>
  <ContractDetailsModal
    v-if="selectedContractId !== null"
    kind="rental"
    :contract-id="selectedContractId"
    @close="selectedContractId = null"
  />
</template>
