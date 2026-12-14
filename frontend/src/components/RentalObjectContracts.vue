<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { useServerTableSort } from '../use/tableSort';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import RentalContractsTable from './RentalContractsTable.vue';
import { useAuthStore } from '../store/auth';
import useApi from '../use/api';
import type { Contract } from '../types/models/Contract';
import type { RegistryList } from '../types/api/Registry';
import type { RentalObjectContractsProps } from '../types/components/RentalObjectContracts';
import type { TableCreateAction } from '../types/components/ui/DataTable';

const { fromTable } = useCreateNavigation();
const props = defineProps<RentalObjectContractsProps>();
const emit = defineEmits<{ updated: [] }>();
const auth = useAuthStore();
const { api, errorText } = useApi();
const items = ref<Contract[]>([]);
const page = ref(1);
const { sortQuery, changeSort } = useServerTableSort(() => void reload(1));
const total = ref(0);
const loading = ref(false);
const error = ref('');
const createRoute = computed(() =>
  fromTable({
    path: '/contracts/new',
    query: { objectId: String(props.objectId) },
  }),
);
let controller: AbortController | undefined;

async function reload(value = page.value) {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  page.value = value;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<RegistryList<Contract>>(
      '/api/objects/' + props.objectId + '/contracts?' + new URLSearchParams({ page: String(page.value), ...sortQuery.value }),
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    items.value = result.items;
    total.value = result.total;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function updated() {
  emit('updated');
  void reload();
}

onMounted(() => reload());
onBeforeUnmount(() => controller?.abort());
defineExpose({ reload });

const createAction = computed<TableCreateAction | undefined>(() => auth.canManageRentalRegistry ? {
  label: 'Добавить договор на объекте',
  mobileText: 'Договор',
  to: createRoute.value,
  variant: 'secondary',
} : undefined);
</script>

<template>
  <ReportNotice
    v-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку договоров объекта"
    @action="reload()"
  />
  <RentalContractsTable
    mobile-list
    :create-action="createAction"
    :items="items"
    :total="total"
    :page="page"
    :loading="loading"
    :error="!!error"
    :show-object="false"
    show-actions
    caption="Арендаторы объекта"
    hide-heading
    @page-change="reload"
    @sort-change="changeSort"
    @updated="updated"
  >
  </RentalContractsTable>
</template>
