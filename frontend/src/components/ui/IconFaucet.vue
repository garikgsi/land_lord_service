<script setup lang="ts">
withDefaults(defineProps<{ size?: number }>(), { size: 24 });
</script>

<template>
  <svg
    :width="size"
    :height="size"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="2"
    stroke-linecap="round"
    stroke-linejoin="round"
  >
    <path d="M3 7v10M7 3h8M11 3v4" />
    <path d="M3 9h5a3.25 3.25 0 0 1 6 0h2a5 5 0 0 1 5 5v1h-5v-1h-2a3.25 3.25 0 0 1-6 0H3" />
    <path d="M18.5 18l-1.2 1.6a1.5 1.5 0 1 0 2.4 0z" />
  </svg>
</template>
