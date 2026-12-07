<script setup lang="ts">
import ReportNotice from './ReportNotice.vue';
import { IconFileSpreadsheet } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, ref } from 'vue';
import ActionMenu from './ActionMenu.vue';
import useApi from '../../use/api';
import type { ActionMenuItem } from '../../types/components/ui/ActionMenu';
import type { TableAction } from '../../types/components/ui/DataTable';

const props = defineProps<{ actions: readonly TableAction[] }>();
const { request, errorText } = useApi();
const saving = ref(false);
const exportLabel = computed(() => saving.value ? 'Скачиваем…' : 'Excel');
const error = ref('');
let controller: AbortController | undefined;

const single = computed(() => props.actions.length === 1 ? props.actions[0] : undefined);
const menuItems = computed<ActionMenuItem<string>[]>(() => props.actions.map((action) => ({
  value: action.id,
  label: action.type === 'export' ? 'Скачать в Excel' : action.label,
  icon: action.type === 'export' ? IconFileSpreadsheet : undefined,
  disabled: action.disabled || (action.type === 'export' && saving.value),
})));

function select(id: string) {
  const action = props.actions.find((item) => item.id === id);

  if (!action || action.disabled) return;

  if (action.type === 'export') void download(action);
  else action.run();
}

async function download(action: Extract<TableAction, { type: 'export' }>) {
  if (saving.value) return;

  saving.value = true;
  error.value = '';
  const current = new AbortController();

  controller = current;

  try {
    const response = await request(action.endpoint, { signal: current.signal });
    const file = await response.blob();

    if (current.signal.aborted) return;

    const url = URL.createObjectURL(file);
    const link = document.createElement('a');

    link.href = url;
    link.download = action.filename;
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
  <div class="data-table-extra-actions">
    <button
      v-if="single?.type === 'export'"
      type="button"
      class="btn btn-success"
      :disabled="single.disabled || saving"
      :aria-busy="saving"
      title="Скачать таблицу в Excel"
      @click="download(single)"
    >
      <IconFileSpreadsheet
        :size="18"
        aria-hidden="true"
      />
      {{ exportLabel }}
    </button>
    <button
      v-else-if="single?.type === 'button'"
      type="button"
      class="btn"
      :class="'btn-' + single.variant"
      :disabled="single.disabled"
      :title="single.title"
      @click="select(single.id)"
    >
      {{ single.label }}
    </button>
    <ActionMenu
      v-else
      label="Действия"
      variant="outline-secondary"
      :items="menuItems"
      @select="select"
    />
    <ReportNotice
      v-if="error"
      :message="error"
    />
  </div>
</template>
