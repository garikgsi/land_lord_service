<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import useCreateNavigation from '../use/createNavigation';
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRoute, onBeforeRouteLeave } from 'vue-router';
import UnityForm from '../components/UnityForm.vue';
import ContractorForm from '../components/ContractorForm.vue';
import useApi from '../use/api';
import { useAuthStore } from '../store/auth';
import type { FormState } from '../types/components/FormState';
import type { Contractor } from '../types/models/Contractor';
import type { Unity } from '../types/models/Unity';
import type { UtilityRegistryProps } from '../types/forms/Meter';

const props = defineProps<UtilityRegistryProps>();
const { returnAfterCreate, returnAfterSave } = useCreateNavigation();
const route = useRoute();
const auth = useAuthStore();
const { api, errorText } = useApi();
const record = ref<Unity | Contractor>();
const form = ref<FormState | null>(null);
const loading = ref(true);
const error = ref('');
const editing = computed(() => !!route.params.id);
const base = computed(() => '/catalogues/' + props.kind);
const isUnity = computed(() => props.kind === 'unities');
const title = computed(() =>
  editing.value
    ? (record.value?.name ?? 'Загрузка…')
    : isUnity.value
      ? 'Добавить коммуникацию'
      : 'Добавить поставщика',
);
const unityRecord = computed(() =>
  record.value && 'useMeter' in record.value ? record.value : undefined,
);
const providerRecord = computed(() =>
  record.value && !('useMeter' in record.value) ? record.value : undefined,
);

async function load() {
  try {
    if (editing.value)
      record.value = await api<Unity | Contractor>('/api/' + props.kind + '/' + route.params.id);
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

async function saved(value: Unity | Contractor) {
  record.value = value;

  if (!editing.value) await returnAfterCreate(base.value);
  else await returnAfterSave();
}

onBeforeRouteLeave(() => !auth.user || !form.value?.saving);
onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Параметры записи, доступной в коммунальных договорах и формах.
      </p>
    </div>
    <RouterLink
      :to="base"
      class="btn"
    >
      К списку
    </RouterLink>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
  />
  <p
    v-if="loading"
    role="status"
  >
    Загрузка…
  </p>
  <section
    v-else-if="!editing || record"
    class="card"
  >
    <UnityForm
      v-if="isUnity"
      ref="form"
      :initial="unityRecord"
      @saved="saved"
      @cancel="$router.push(base)"
    />
    <ContractorForm
      v-else
      ref="form"
      :initial="providerRecord"
      @saved="saved"
      @cancel="$router.push(base)"
    />
  </section>
</template>
