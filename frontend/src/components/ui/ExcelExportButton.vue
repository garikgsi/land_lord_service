<script setup lang="ts">
import { IconFileSpreadsheet } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref } from 'vue';
import useApi from '../../use/api';

const props = defineProps<{ endpoint: string; filename: string; disabled?: boolean }>();
const { request, errorText } = useApi();
const saving = ref(false);
const label = computed(() => (saving.value ? 'Скачиваем…' : 'Excel'));
const error = ref('');
let controller: AbortController | undefined;

async function download() {
  if (props.disabled || saving.value) return;

  saving.value = true;
  error.value = '';
  const current = new AbortController();

  controller = current;

  try {
    const response = await request(props.endpoint, { signal: current.signal });
    const file = await response.blob();

    if (current.signal.aborted) return;

    const url = URL.createObjectURL(file);
    const link = document.createElement('a');

    link.href = url;
    link.download = props.filename;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (cause) {
    if (!current.signal.aborted) error.value = errorText(cause);
  } finally {
    saving.value = false;
  }
}

onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <div>
    <button
      type="button"
      class="btn btn-success"
      :disabled="disabled || saving"
      :aria-busy="saving"
      @click="download"
    >
      <IconFileSpreadsheet :size="18"
                           aria-hidden="true" />
      {{ label }}
    </button>
    <p
      v-if="error"
      class="text-danger small mt-2 mb-0"
      role="alert"
    >
      {{ error }}
    </p>
  </div>
</template>
