<script setup lang="ts">
import { computed } from 'vue';
import DonutChart from './ui/DonutChart.vue';
import type { DonutSeries } from '../types/components/ui/DonutChart';
import type { RentalObjectAreaProps } from '../types/components/RentalObjectArea';

const props = defineProps<RentalObjectAreaProps>();
const title = computed(() => 'Площадь объекта ' + formatArea(props.area.square));
const available = computed(() => formatArea(props.area.availableSquare));
const series = computed<DonutSeries[]>(() => [
  {
    label: 'Занято',
    value: Number(props.area.occupiedSquare),
    valueLabel: formatArea(props.area.occupiedSquare),
    color: 'green',
  },
  {
    label: 'Свободно',
    value: Number(props.area.availableSquare),
    valueLabel: available.value,
    color: 'orange',
  },
]);

function formatArea(square: string): string {
  return square.replace('.', ',') + ' м²';
}
</script>

<template>
  <section
    class="rental-object-area"
    :aria-label="title"
  >
    <h2 class="card-title">
      {{ title }}
    </h2>
    <DonutChart
      :series="series"
      :total="available"
      total-label="Свободно"
    />
  </section>
</template>

<style scoped>
.rental-object-area {
  width: 100%;
  max-width: 22rem;
  min-width: 0;
}
</style>
