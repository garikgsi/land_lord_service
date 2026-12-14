<script setup lang="ts">
defineProps<{
  label: string;
  fields: readonly { label: string; value: string; valueClass?: string }[];
}>();
</script>

<template>
  <section
    class="card-body border-top py-2 small"
    :aria-label="label + ' по отчёту'"
  >
    <div class="fw-semibold mb-1">
      {{ label }}
    </div>
    <dl class="d-grid gap-1 mb-0">
      <div
        v-for="field in fields"
        :key="field.label"
        class="d-flex flex-wrap justify-content-between gap-1"
      >
        <dt class="text-secondary fw-normal">
          {{ field.label }}
        </dt>
        <dd
          class="fw-semibold mb-0"
          :class="field.valueClass"
        >
          {{ field.value }} руб.
        </dd>
      </div>
    </dl>
  </section>
</template>
