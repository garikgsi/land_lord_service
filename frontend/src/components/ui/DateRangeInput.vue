<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, onUpdated, ref } from 'vue';
import type { Datepicker, Dropdown } from '@tabler/core';
import { IconX } from '@tabler/icons-vue';
import useTablerDatepicker from '../../use/tablerDatepicker';
import { formatDate } from '../../use/dateFormat';
import type { DateRangeInputProps } from '../../types/components/ui/DateRangeInput';

const props = defineProps<DateRangeInputProps>();
const from = defineModel<string>('from', { default: '' });
const to = defineModel<string>('to', { default: '' });
const emit = defineEmits<{ change: [] }>();
const element = ref<HTMLInputElement | null>(null);
const calendar = ref<HTMLElement | null>(null);
const error = ref('');
const dropdownToggle = ref<'dropdown'>();
const hasSelection = computed(() => Boolean(from.value || to.value));
const inputValue = computed(() =>
  [...new Set([from.value, to.value].filter(Boolean))].map(formatDate).join(' – '),
);
let picker: Datepicker | undefined;
let dropdown: Dropdown | undefined;
let lastValue = '';
let disposed = false;

function sync() {
  const next = from.value + '/' + to.value;

  if (!picker || next === lastValue) return;

  lastValue = next;
  picker.setSelectedDates([from.value, to.value].filter(Boolean));
}

function apply(dates: string[]) {
  const sorted = [...dates].sort();

  from.value = sorted[0] ?? '';
  to.value = sorted.at(-1) ?? '';
  lastValue = from.value + '/' + to.value;
  emit('change');
}

function selected() {
  const dates = picker?.getSelectedDates() ?? [];

  if (dates.length === 1) return;

  apply(dates);
  dropdown?.hide();
  element.value?.focus();
}

function closed() {
  const dates = picker?.getSelectedDates() ?? [];

  if (dates.length === 1) apply(dates);
}

function clear() {
  picker?.setSelectedDates([]);
  apply([]);
  dropdown?.hide();
  element.value?.focus();
}

function show() {
  dropdown?.show();
}

async function initialize() {
  error.value = '';

  try {
    const { Datepicker: TablerDatepicker, Dropdown: TablerDropdown } = await useTablerDatepicker();

    if (disposed || !element.value || !calendar.value) return;

    picker = new TablerDatepicker(calendar.value, {
      inline: true,
      selectionMode: 'multiple-ranged',
      locale: 'ru-RU',
      firstWeekday: 1,
    });
    dropdown = new TablerDropdown(element.value, { autoClose: 'outside' });
    calendar.value.addEventListener('change.bs.datepicker', selected);
    element.value.addEventListener('hidden.bs.dropdown', closed);
    sync();
    dropdownToggle.value = 'dropdown';
  } catch {
    if (!disposed) error.value = 'Не удалось загрузить календарь.';
  }
}

onMounted(initialize);
// The Tabler SDK is imperative; external filter resets update it without watchers.
onUpdated(sync);
onBeforeUnmount(() => {
  disposed = true;
  calendar.value?.removeEventListener('change.bs.datepicker', selected);
  element.value?.removeEventListener('hidden.bs.dropdown', closed);
  dropdown?.dispose();
  picker?.dispose();
});
</script>

<template>
  <label
    :id="id + '-label'"
    :for="id"
    class="form-label"
  >
    {{ label }}
  </label>
  <div class="input-group">
    <input
      :id="id"
      ref="element"
      class="form-control"
      :value="inputValue"
      :data-bs-toggle="dropdownToggle"
      :aria-controls="id + '-calendar'"
      aria-haspopup="dialog"
      aria-expanded="false"
      placeholder="Выберите период"
      readonly
      @keydown.enter.prevent="show"
      @keydown.space.prevent="show"
      @keydown.down.prevent="show"
    />
    <button
      type="button"
      :disabled="!hasSelection"
      class="btn btn-icon btn-secondary input-group-icon-button rounded-end"
      aria-label="Очистить период"
      @click="clear"
      title="Очистить выбранный период"
    >
      <IconX
        :size="18"
        aria-hidden="true"
      />
    </button>
    <div
      :id="id + '-calendar'"
      class="dropdown-menu p-0"
      role="dialog"
      :aria-labelledby="id + '-label'"
    >
      <div ref="calendar">
      </div>
    </div>
  </div>
  <div
    v-if="error"
    class="text-danger small mt-1"
    role="alert"
  >
    {{ error }}
    <button
      type="button"
      class="btn btn-sm ms-2"
      title="Повторить загрузку календаря выбора периода"
      @click="initialize"
    >
      Повторить
    </button>
  </div>
</template>
