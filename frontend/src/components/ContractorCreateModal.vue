<script setup lang="ts">
import { computed, ref } from 'vue';
import FormModal from './ui/FormModal.vue';
import ContractorForm from './ContractorForm.vue';
import type { FormState } from '../types/components/FormState';
import type { Contractor } from '../types/models/Contractor';

const emit = defineEmits<{ created: [record: Contractor]; close: [] }>();
const form = ref<FormState | null>(null);
const busy = computed(() => form.value?.saving ?? false);

function close() {
  if (!busy.value) emit('close');
}
</script>

<template>
  <FormModal
    title="Добавить поставщика коммунальных услуг"
    wide
    :busy="busy"
    @close="close"
  >
    <ContractorForm
      ref="form"
      modal
      @saved="emit('created', $event)"
      @cancel="close"
    />
  </FormModal>
</template>
