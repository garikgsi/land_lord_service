<script setup lang="ts">
import DataTable from '../components/ui/DataTable.vue';
import { contractAccrualTypeLabels } from '../store/contracts';
import type { TableColumn } from '../types/components/ui/DataTable';

const title = 'Типы начислений';
const rows = Object.entries(contractAccrualTypeLabels).map(([id, name]) => ({ id, name }));
const columns: TableColumn<(typeof rows)[number]>[] = [{ key: 'name', label: 'Наименование' }];
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Системный справочник для фильтрации начислений.
      </p>
    </div>
  </div>
  <section class="card">
    <DataTable
      preference-name="accrual-types"
      :rows="rows"
      :columns="columns"
      :caption="title"
      hide-heading
      mobile-list
    />
  </section>
</template>
