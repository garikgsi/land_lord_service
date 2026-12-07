<script setup lang="ts">
import { IconColumns } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, onMounted, onUpdated, ref } from 'vue';
import type { TableColumnOption, TableSort } from '../../types/components/ui/DataTable';

const props = defineProps<{
  columns: readonly TableColumnOption[];
  sortableColumns: readonly { key: string; label: string }[];
  sort: TableSort | null;
  busy?: boolean;
}>();
const emit = defineEmits<{
  toggle: [key: string];
  reset: [];
  sort: [value: TableSort | null];
}>();
const details = ref<HTMLDetailsElement | null>(null);
const trigger = ref<HTMLElement | null>(null);
const menu = ref<HTMLDivElement | null>(null);
const sortValue = computed(() => props.sort ? props.sort.direction + ':' + props.sort.key : '');

function positionMenu() {
  if (!details.value?.open || !trigger.value || !menu.value) return;

  const anchor = trigger.value.getBoundingClientRect();
  const bounds = menu.value.getBoundingClientRect();
  const gap = 4;
  const edge = 8;
  const below = anchor.bottom + gap;
  const top = below + bounds.height + edge <= window.innerHeight
    ? below
    : Math.max(edge, anchor.top - bounds.height - gap);
  const left = Math.max(edge, Math.min(anchor.right - bounds.width, window.innerWidth - bounds.width - edge));

  menu.value.style.top = top + 'px';
  menu.value.style.left = left + 'px';
}

function closeOnMove(event: Event) {
  if (details.value?.open && !(event.target instanceof Node && menu.value?.contains(event.target)))
    details.value.open = false;
}

onUpdated(positionMenu);
onMounted(() => {
  if (typeof window === 'undefined') return;

  window.addEventListener('scroll', closeOnMove, true);
  window.addEventListener('resize', closeOnMove);
});
onBeforeUnmount(() => {
  if (typeof window === 'undefined') return;

  window.removeEventListener('scroll', closeOnMove, true);
  window.removeEventListener('resize', closeOnMove);
});

function changeSort(event: Event) {
  const input = event.target as HTMLSelectElement;
  const [direction, key] = input.value.split(':');

  emit('sort', key && (direction === 'asc' || direction === 'desc') ? { key, direction } : null);
}

function closeOutside(event: FocusEvent) {
  if (details.value && !details.value.contains(event.relatedTarget as Node | null)) {
    details.value.open = false;
  }
}

function escape() {
  if (!details.value?.open) return;

  details.value.open = false;
  trigger.value?.focus();
}
</script>

<template>
  <details
    ref="details"
    class="dropdown data-table-columns"
    @toggle="positionMenu"
    @focusout="closeOutside"
    @keydown.esc.stop="escape"
  >
    <summary
      ref="trigger"
      class="btn btn-outline-secondary btn-icon btn-sm"
      aria-label="Выбрать столбцы"
      title="Выбрать видимые столбцы таблицы"
    >
      <IconColumns
        :size="18"
        aria-hidden="true"
      />
    </summary>
    <div
      ref="menu"
      class="dropdown-menu show p-3 data-table-columns-menu"
    >
      <label
        v-for="column in columns"
        :key="column.key"
        class="form-check mb-2"
      >
        <input
          class="form-check-input"
          type="checkbox"
          :checked="column.visible"
          :disabled="busy || !column.canHide"
          @change="emit('toggle', column.key)"
        />
        <span class="form-check-label">
          {{ column.label }}
        </span>
      </label>
      <button
        v-if="columns.some((column) => !column.visible)"
        type="button"
        class="btn btn-outline-secondary btn-sm"
        :disabled="busy"
        title="Показать все скрытые столбцы"
        @click="emit('reset')"
      >
        Показать все
      </button>
      <label
        v-if="sortableColumns.length"
        class="data-table-mobile-sort pt-2"
      >
        <span class="form-label">
          Сортировка
        </span>
        <select
          class="form-select"
          :value="sortValue"
          :disabled="busy"
          @change="changeSort"
        >
          <option value="">
            Исходный порядок
          </option>
          <template
            v-for="column in sortableColumns"
            :key="column.key"
          >
            <option :value="'asc:' + column.key">
              {{ column.label }} ↑
            </option>
            <option :value="'desc:' + column.key">
              {{ column.label }} ↓
            </option>
          </template>
        </select>
      </label>
    </div>
  </details>
</template>
