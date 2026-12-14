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
const exportLabel = computed(() => saving.value ? 'Скачиваем таблицу в Excel' : 'Скачать таблицу в Excel');
const error = ref('');
let controller: AbortController | undefined;

const exportActions = computed(() => props.actions.filter((action) => action.type === 'export'));
const buttonActions = computed(() => props.actions.filter((action) => action.type === 'button'));
const single = computed(() => buttonActions.value.length === 1 ? buttonActions.value[0] : undefined);
const menuItems = computed<ActionMenuItem<string>[]>(() => buttonActions.value.map((action) => ({
  value: action.id,
  label: action.label,
  disabled: action.disabled,
})));

function select(id: string) {
  const action = buttonActions.value.find((item) => item.id === id);

  if (action && !action.disabled) action.run();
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
  <div
    v-if="$slots.default || exportActions.length || $slots.columns"
    class="data-table-primary-actions"
  >
    <slot>
    </slot>
    <button
      v-for="action in exportActions"
      :key="action.id"
      type="button"
      class="btn btn-success data-table-export-button"
      :class="{ 'btn-icon': !action.label, 'data-table-export-mobile-label': action.mobileLabel }"
      :disabled="action.disabled || saving"
      :aria-busy="saving"
      :aria-label="exportLabel"
      :title="exportLabel"
      @click="download(action)"
    >
      <IconFileSpreadsheet
        :size="18"
        aria-hidden="true"
      />
      <span v-if="action.label">
        {{ action.label }}
      </span>
      <span
        v-else-if="action.mobileLabel"
        class="d-md-none"
      >
        {{ action.mobileLabel }}
      </span>
    </button>
    <slot name="columns">
    </slot>
  </div>
  <div
    v-if="buttonActions.length"
    class="data-table-extra-actions"
  >
    <button
      v-if="single"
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
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
  />
</template>
