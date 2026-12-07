<script setup lang="ts">
import MeterTable from '../components/MeterTable.vue';
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Приборы учёта
      </h1>
      <p>
        Найдите прибор по объекту, месту установки или коммуникации.
      </p>
    </div>
  </div>
  <section class="card">
    <MeterTable />
  </section>
</template>
