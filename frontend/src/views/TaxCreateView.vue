<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import TaxForm from '../components/TaxForm.vue';
import FormBackButton from '../components/ui/FormBackButton.vue';
import { DATA_SAVED_MESSAGE } from '../messages';
import { useAuthStore } from '../store/auth';
import type { TaxList } from '../types/models/Tax';
import useApi from '../use/api';
import useCreateNavigation from '../use/createNavigation';
import { showNotice } from '../use/notice';

const auth = useAuthStore();
const { api, errorText } = useApi();
const { returnAfterCreate } = useCreateNavigation();
const endpoint = '/api/taxes';
const backTo = { name: 'taxes' };
const form = ref<InstanceType<typeof TaxForm> | null>(null);
const canCreate = ref(false);
const loading = ref(true);
const error = ref('');
let controller: AbortController | undefined;

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const types = await api<TaxList>(endpoint, { signal: current.signal });

    if (current.signal.aborted) return;

    canCreate.value = types.canCreateTypes;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

async function saved() {
  showNotice(DATA_SAVED_MESSAGE);
  await returnAfterCreate(backTo);
}

onBeforeRouteLeave(() => !auth.user || !form.value?.saving);
onMounted(load);
onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        Добавить тип начисления
      </h1>
    </div>
  </div>
  <section class="card">
    <div
      v-if="loading"
      class="card-body text-secondary"
      role="status"
    >
      Загрузка…
    </div>
    <TaxForm
      v-else-if="!error && canCreate"
      ref="form"
      :endpoint="endpoint"
      :back-to="backTo"
      @saved="saved"
    />
    <div
      v-else
      class="card-body"
    >
      <div
        v-if="error"
        class="alert alert-danger"
        role="alert"
      >
        {{ error }}
      </div>
      <p v-else>
        Добавлять типы начислений могут бухгалтер, директор, администратор и суперадминистратор.
      </p>
      <div class="d-flex flex-wrap gap-2">
        <button
          v-if="error"
          type="button"
          class="btn"
          @click="load"
        >
          Повторить
        </button>
        <FormBackButton :to="backTo" />
      </div>
    </div>
  </section>
</template>
