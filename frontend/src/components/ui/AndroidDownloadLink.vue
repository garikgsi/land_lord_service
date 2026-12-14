<script setup lang="ts">
import { Capacitor } from '@capacitor/core';
import { IconBrandAndroid } from '@tabler/icons-vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { fetchAndroidRelease } from '../../use/androidRelease';

const apkUrl = ref('');
const request = new AbortController();

onMounted(async () => {
  if (Capacitor.isNativePlatform()) return;

  const release = await fetchAndroidRelease(request.signal);

  apkUrl.value = release?.apkUrl ?? '';
});

onBeforeUnmount(() => request.abort());
</script>

<template>
  <span
    v-if="apkUrl"
    class="text-nowrap"
  >
    ·
    <a
      :href="apkUrl"
      target="_blank"
      rel="noopener"
    >
      <IconBrandAndroid
        :size="16"
        class="align-text-bottom"
        aria-hidden="true"
      />
      Android
    </a>
  </span>
</template>
