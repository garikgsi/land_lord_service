<script setup lang="ts">
import { computed, ref } from 'vue';
import TextInput from './ui/TextInput.vue';
import useApi from '../use/api';
import { dateError } from '../use/meterValidation';
import type { Meter } from '../types/models/Meter';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import type { MeterSelectProps } from '../types/components/MeterSelect';

const props = defineProps<MeterSelectProps>();
const model = defineModel<number | null>({ default: null });
const deadline = defineModel<string>('deadline', { default: '' });
const loadError = ref('');
const { api, errorText } = useApi();
const showDeadline = computed(() => !props.useStoredDeadline && !!model.value && model.value !== props.initial?.id);
const endpoint = computed(
  () => '/api/meters?state=uninstalled&utilityId=' + (props.utilityId ?? 0),
);
const disabled = computed(() => props.disabled || !props.utilityId);

async function selectMeter(id: number | null) {
  model.value = id;
  deadline.value = '';
  loadError.value = '';

  if (!id || !showDeadline.value) return;

  try {
    const meter = await api<Meter>('/api/meters/' + id);

    if (model.value === id && !deadline.value) deadline.value = meter.nextVerificationDate;
  } catch (e) {
    if (model.value === id) loadError.value = errorText(e);
  }
}
</script>

<template>
  <ReferenceSelect
    :key="endpoint"
    :id="id"
    :model-value="model"
    @update:model-value="selectMeter"
    :label="label ?? 'Со счетчиком'"
    :endpoint="endpoint"
    :initial="initial"
    :disabled="disabled"
    :error="error"
    :required="false"
    :placeholder="placeholder ?? 'Без счетчика'"
  />
  <div v-if="showDeadline"
       class="mt-2">
    <TextInput
      :id="id + '-deadline'"
      v-model="deadline"
      label="Дата следующей поверки"
      type="date"
      required
      :disabled="disabled"
      :error="deadlineError || loadError"
      :validation-error="dateError(deadline)"
      @input="loadError = ''"
    />
  </div>
</template>
