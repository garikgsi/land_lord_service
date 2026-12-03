<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import RentalObjectArea from './RentalObjectArea.vue';
import RentalObjectFinances from './RentalObjectFinances.vue';
import useApi from '../use/api';
import type { RentalObjectOverviewProps } from '../types/components/RentalObjectOverview';
import type { SpaceAvailability } from '../types/api/SpaceAvailability';

const props = defineProps<RentalObjectOverviewProps>();
const { api, errorText } = useApi();
const area = ref<SpaceAvailability>();
const finances = ref<InstanceType<typeof RentalObjectFinances> | null>(null);
const loading = ref(true);
const error = ref('');
let controller: AbortController | undefined;

async function loadArea() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const availability = await api<SpaceAvailability>(
      '/api/objects/' + props.objectId + '/availability',
      { signal: current.signal },
    );

    if (current.signal.aborted) return;

    area.value = availability;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

async function reload() {
  await Promise.all([loadArea(), finances.value?.reload()]);
}

onMounted(loadArea);
onBeforeUnmount(() => controller?.abort());
defineExpose({ reload });
</script>

<template>
  <div class="rental-object-overview">
    <div :aria-busy="loading">
      <p
        v-if="loading && !area"
        class="text-secondary"
        role="status"
      >
        Загрузка площади…
      </p>
      <div
        v-if="error"
        class="alert alert-danger"
        role="alert"
      >
        {{ error }}
        <button
          type="button"
          class="btn btn-sm ms-2"
          @click="loadArea"
        >
          Повторить
        </button>
      </div>
      <RentalObjectArea
        v-if="area"
        :area="area"
      />
    </div>
    <RentalObjectFinances
      ref="finances"
      :object-id="objectId"
    />
  </div>
</template>

<style scoped>
.rental-object-overview {
  display: grid;
  min-width: 0;
  gap: 1.5rem;
  align-items: start;
}

@media (min-width: 992px) {
  .rental-object-overview {
    grid-template-columns: minmax(0, 22rem) minmax(0, 1fr);
  }
}
</style>
