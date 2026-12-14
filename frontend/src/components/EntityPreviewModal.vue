<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import ContractDetailsModal from './ContractDetailsModal.vue';
import MeterDetailsModal from './MeterDetailsModal.vue';
import DetailsGrid from './ui/DetailsGrid.vue';
import FormModal from './ui/FormModal.vue';
import ReportNotice from './ui/ReportNotice.vue';
import { entityColor } from '../store/colors';
import useApi from '../use/api';
import useCreateNavigation from '../use/createNavigation';
import { formatDate } from '../use/dateFormat';
import type { EntityPreviewTarget } from '../use/entityPreview';
import type { DetailField } from '../types/components/ui/DetailsGrid';
import type { NamedRecord } from '../types/models/NamedRecord';
import type { RentalObject } from '../types/models/RentalObject';
import type { Renter } from '../types/models/Renter';
import type { Space } from '../types/models/Space';

const props = defineProps<{ target: EntityPreviewTarget; to: RouteLocationRaw }>();
const emit = defineEmits<{ close: [] }>();
const { api, errorText } = useApi();
const { fromTable } = useCreateNavigation();
const registryLabels = {
  object: 'Объект',
  space: 'Помещение',
  renter: 'Арендатор',
  landLord: 'Арендодатель',
  unityProvider: 'Поставщик',
};
const preview = ref<{ name: string; fields: DetailField[] }>();
const error = ref('');
const loading = ref(true);
let controller: AbortController | undefined;
const title = computed(() => {
  const { kind } = props.target;

  if (kind === 'rental' || kind === 'utility' || kind === 'meter') return '';

  return preview.value ? registryLabels[kind] + ' · ' + preview.value.name : registryLabels[kind];
});
const cardRoute = computed(() => fromTable(props.to));

async function loadRegistryPreview(signal: AbortSignal) {
  const { id, kind } = props.target;
  const options = { signal };

  switch (kind) {
    case 'object': {
      const object = await api<RentalObject>('/api/objects/' + id, options);
      const landLord = object.landLord;

      return {
        name: object.name,
        fields: [
          { label: 'Адрес', value: object.address || '—' },
          { label: 'Площадь', value: object.square.replace('.', ',') + ' м²' },
          { label: 'Арендодатель', value: landLord.name, to: '/objects/land-lords/' + landLord.id, entityColor: entityColor(landLord.color) },
        ],
      };
    }

    case 'space': {
      const space = await api<Space>('/api/spaces/' + id, options);

      return {
        name: space.name,
        fields: [
          { label: 'Объект', value: space.object.name, to: '/objects/' + space.object.id },
          { label: 'Площадь', value: space.square.replace('.', ',') + ' м²' },
          { label: 'Статус', value: space.active ? 'Занято / зарезервировано' : 'Освобождено' },
          { label: 'Окончание договора', value: formatDate(space.contractEndDate) },
        ],
      };
    }

    case 'renter': {
      const renter = await api<Renter>('/api/renters/' + id, options);

      return {
        name: renter.name,
        fields: [
          { label: 'Форма собственности', value: renter.ownership.name },
          { label: 'ИНН', value: renter.inn ?? '—' },
        ],
      };
    }

    case 'landLord': {
      const landLord = await api<NamedRecord>('/api/land-lords/' + id, options);

      return { name: landLord.name, fields: [{ label: 'Наименование', value: landLord.name }] };
    }

    case 'unityProvider': {
      const provider = await api<NamedRecord>('/api/unity-providers/' + id, options);

      return { name: provider.name, fields: [{ label: 'Наименование', value: provider.name }] };
    }
  }
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const details = await loadRegistryPreview(current.signal);

    if (!current.signal.aborted) preview.value = details;
  } catch (cause) {
    if (!current.signal.aborted) error.value = errorText(cause);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

onMounted(() => {
  if (title.value) void load();
});
onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <ContractDetailsModal
    v-if="target.kind === 'rental' || target.kind === 'utility'"
    :kind="target.kind"
    :contract-id="target.id"
    :card-to="to"
    @close="emit('close')"
  />
  <MeterDetailsModal
    v-else-if="target.kind === 'meter'"
    :meter-id="target.id"
    :card-to="to"
    @close="emit('close')"
  />
  <FormModal
    v-else
    :title="title"
    @close="emit('close')"
  >
    <div class="modal-body">
      <p
        v-if="loading"
        class="mb-0"
        role="status"
      >
        Загрузка…
      </p>
      <ReportNotice
        v-else-if="error"
        :message="error"
        action-label="Повторить"
        action-title="Повторить загрузку записи"
        @action="load"
      />
      <DetailsGrid
        v-else-if="preview"
        :fields="preview.fields"
      />
    </div>
    <div class="modal-footer">
      <RouterLink
        v-if="preview"
        :to="cardRoute"
        class="btn btn-primary"
      >
        К карточке
      </RouterLink>
      <button
        type="button"
        class="btn"
        @click="emit('close')"
      >
        Закрыть
      </button>
    </div>
  </FormModal>
</template>
