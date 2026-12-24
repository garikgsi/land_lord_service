<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTablePreferences } from '../use/tablePreferences';
import { onBeforeUnmount, onMounted, ref } from 'vue';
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
const preferenceName = 'legal-rental-contracts';
const { listQuery } = useServerTablePreferences(preferenceName, () => void load(1), { paginated: true });
const total = ref(0);
const loading = ref(false);
const error = ref('');

let controller: AbortController | undefined;

async function load(value = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  page.value = value;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Contract>>(
      '/api/dashboard/legal/contracts?' + new URLSearchParams({ page: String(page.value), ...listQuery.value }),
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    contracts.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

onMounted(() => load());
onBeforeUnmount(() => controller?.abort());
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
      :preference-name="preferenceName"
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
