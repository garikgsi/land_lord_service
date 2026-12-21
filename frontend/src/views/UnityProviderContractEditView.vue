<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import CardTabLabel from '../components/ui/CardTabLabel.vue';
import UnityProviderContractMeters from '../components/UnityProviderContractMeters.vue';
import MeterSelect from '../components/MeterSelect.vue';
import FormBackButton from '../components/ui/FormBackButton.vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router';
import ReferenceSelect from '../components/ui/ReferenceSelect.vue';
import TextInput from '../components/ui/TextInput.vue';
import useApi, { ApiError } from '../use/api';
import useCreateNavigation from '../use/createNavigation';
import { dateError } from '../use/meterValidation';
import { useAuthStore } from '../store/auth';
import type { Unity } from '../types/models/Unity';
import type { NamedRecord } from '../types/models/NamedRecord';
import type { UnityProviderContract } from '../types/models/UnityProviderContract';
import { DATA_SAVED_MESSAGE } from '../messages';

const route = useRoute();
const router = useRouter();
const tabs = computed(() => [
  { id: 'main' as const, label: 'Общее' },
  { id: 'meters' as const, label: 'Счетчики' },
].map((tab) => ({
  ...tab,
  active: activeTab.value === tab.id,
  tabIndex: activeTab.value === tab.id ? 0 : -1,
})));
const activeTab = computed(() => editing.value && route.query.tab === 'meters' ? 'meters' : 'main');
const meterActionBusy = ref(false);

function selectTab(tab: typeof tabs.value[number]['id']) {
  return router.replace({ query: { ...route.query, tab } });
}

async function tabKeydown(event: KeyboardEvent) {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;

  event.preventDefault();
  const list = event.currentTarget;
  const tab = event.key === 'Home' ? 'main'
    : event.key === 'End' || activeTab.value === 'main' ? 'meters' : 'main';

  await selectTab(tab);
  await nextTick();

  if (list instanceof HTMLElement) list.querySelector<HTMLElement>('[aria-selected="true"]')?.focus();
}

const auth = useAuthStore();
const { api, errorText } = useApi();
const { returnTarget, returnAfterCreate, returnAfterSave } = useCreateNavigation();
const record = ref<UnityProviderContract>();
const objectRoute = computed(() =>
  returnTarget(objectId.value ? '/objects/' + objectId.value + '?tab=utilities' : '/objects'),
);
const editing = computed(() => !!route.params.id);
const hasTabs = computed(() => editing.value && !!record.value);
const generalPanel = computed(() => hasTabs.value
  ? { role: 'tabpanel', 'aria-labelledby': 'supplier-contract-main-tab' }
  : {},
);
const objectId = ref<number | null>(Number(route.query.objectId) || null);
const providerId = ref<number | null>(Number(route.query.unityProviderId) || null);
const initialProvider = ref<NamedRecord>();
const contractNum = ref('');
const contractDate = ref('');
const expiryDate = ref('');
const indefinite = ref(true);
const displayedExpiryDate = computed({
  get: () => indefinite.value ? '' : expiryDate.value,
  set: (value: string) => {
    expiryDate.value = value;
  },
});
const isSuspended = ref(false);
const unityId = ref<number | null>(null);
const meterDeadline = ref('');
const meterId = ref<number | null>(null);
const initialUnity = ref<NamedRecord>();
const selectedUnity = ref<Unity>();
const unityLoading = ref(false);
const showMeter = computed(() => !editing.value && !!selectedUnity.value?.useMeter);
let unityController: AbortController | undefined;
const meterDisabled = computed(
  () => disabled.value || unityLoading.value || !auth.canInstallMeters,
);
const relationDisabled = computed(
  () => disabled.value || (!!record.value?.meters.length && !auth.canInstallMeters),
);
const initialObject = ref<NamedRecord>();
const original = ref('');
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const errors = ref<Record<string, string>>({});
const payload = computed(() => ({
  objectId: objectId.value,
  unityProviderId: providerId.value,
  contractNum: contractNum.value.trim() || null,
  contractDate: contractDate.value || null,
  expiryDate: indefinite.value ? null : expiryDate.value,
  isSuspended: isSuspended.value,
  unityIds: unityId.value ? [unityId.value] : [],
  ...(!editing.value && {
    meterId: meterId.value,
    nextVerificationDate: meterId.value ? meterDeadline.value : null,
  }),
}));
const expiryError = computed(() => indefinite.value ? '' : dateError(expiryDate.value));
const contractDateError = computed(() => {
  if (!contractDate.value) return '';

  const error = dateError(contractDate.value);

  if (error) return error;

  return !indefinite.value && !expiryError.value && contractDate.value > expiryDate.value
    ? 'Дата договора позже окончания.'
    : '';
});
const disabled = computed(() => !auth.canManageRentalRegistry || saving.value || meterActionBusy.value);
const canSave = computed(
  () =>
    !loading.value &&
    !unityLoading.value &&
    !disabled.value &&
    !!objectId.value &&
    !!providerId.value &&
    !!unityId.value &&
    !expiryError.value &&
    !contractDateError.value &&
    (!meterId.value || !dateError(meterDeadline.value)) &&
    !Object.values(errors.value).some(Boolean) &&
    JSON.stringify(payload.value) !== original.value,
);
const title = computed(() =>
  editing.value
    ? 'Договор поставщика ' + (record.value?.contractNum ?? '')
    : 'Добавить договор поставщика',
);
const saveLabel = computed(() =>
  saving.value ? 'Сохраняем…' : editing.value ? 'Сохранить' : 'Создать',
);

function clearErrorsFromInput(event: Event) {
  if (event.target instanceof HTMLInputElement && event.target.type === 'checkbox') return;

  clearErrors();
}

function clearErrors() {
  errors.value = {};
}

function assign(value: UnityProviderContract) {
  record.value = value;
  objectId.value = value.object.id;
  providerId.value = value.unityProvider.id;
  initialObject.value = value.object;
  initialProvider.value = value.unityProvider;
  contractNum.value = value.contractNum ?? '';
  contractDate.value = value.contractDate ?? '';
  indefinite.value = value.expiryDate === null;
  expiryDate.value = value.expiryDate ?? '';
  isSuspended.value = value.isSuspended;
  unityId.value = value.unities.length === 1 ? value.unities[0].id : null;
  initialUnity.value = value.unities.length === 1 ? value.unities[0] : undefined;
  original.value = JSON.stringify(payload.value);
}

async function load() {
  try {
    if (editing.value)
      assign(await api<UnityProviderContract>('/api/unity-provider-contracts/' + route.params.id));
    else {
      if (objectId.value)
        initialObject.value = await api<NamedRecord>('/api/objects/' + objectId.value);

      if (providerId.value)
        initialProvider.value = await api<NamedRecord>('/api/unity-providers/' + providerId.value);
    }

    await loadUnity();
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

function unityChanged() {
  meterId.value = null;
  clearErrors();
  void loadUnity();
}

async function loadUnity() {
  unityController?.abort();
  selectedUnity.value = undefined;

  if (!unityId.value) {
    unityLoading.value = false;

    return;
  }

  const current = new AbortController();

  unityController = current;
  unityLoading.value = true;

  try {
    const unity = await api<Unity>('/api/unities/' + unityId.value, { signal: current.signal });

    if (!current.signal.aborted) selectedUnity.value = unity;
  } catch (e) {
    if (!current.signal.aborted) {
      error.value = errorText(e);
      errors.value.unityIds = 'Не удалось загрузить коммуникацию.';
    }
  } finally {
    if (!current.signal.aborted) unityLoading.value = false;
  }
}

async function save() {
  if (!canSave.value) return;

  saving.value = true;
  error.value = '';

  try {
    const value = await api<UnityProviderContract>(
      '/api/unity-provider-contracts' + (editing.value ? '/' + (record.value?.id ?? route.params.id) : ''),
      { method: editing.value ? 'PUT' : 'POST', body: JSON.stringify(payload.value) },
    );

    showNotice(DATA_SAVED_MESSAGE);
    saving.value = false;

    if (!editing.value) {
      await returnAfterCreate(objectRoute.value);

      return;
    }

    assign(value);
    await returnAfterSave();
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) errors.value = e.errors;
  } finally {
    saving.value = false;
  }
}

const meterUtility = computed(() => {
  const utility = record.value?.unities.length === 1 ? record.value.unities[0] : undefined;

  return selectedUnity.value?.id === utility?.id && selectedUnity.value?.useMeter ? utility : undefined;
});

onBeforeRouteLeave(() => !auth.user || (!saving.value && !meterActionBusy.value));
onMounted(load);
onBeforeUnmount(() => unityController?.abort());
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Поставщик, коммуникации и сроки действия договора.
      </p>
    </div>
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
    v-else
    class="card"
  >
    <div v-if="hasTabs"
         class="card-header">
      <div
        class="nav nav-tabs card-header-tabs"
        role="tablist"
        aria-label="Разделы карточки договора поставщика"
        @keydown="tabKeydown"
      >
        <button
          v-for="tab in tabs"
          :id="'supplier-contract-' + tab.id + '-tab'"
          :key="tab.id"
          class="nav-link"
          :class="{ active: tab.active }"
          type="button"
          role="tab"
          :aria-selected="tab.active"
          :aria-controls="'supplier-contract-' + tab.id + '-panel'"
          :tabindex="tab.tabIndex"
          @click="selectTab(tab.id)"
        >
          <CardTabLabel :icon="tab.id"
                        :label="tab.label" />
        </button>
      </div>
    </div>
    <form
      v-show="activeTab === 'main' || !record"
      id="supplier-contract-main-panel"
      v-bind="generalPanel"
      class="card-body"
      novalidate
      @submit.prevent="save"
      @input="clearErrorsFromInput"
      @change="clearErrors"
    >
      <div class="row g-3 align-items-start">
        <div class="col-12 col-md-6">
          <ReferenceSelect
            id="supplier-contract-object"
            v-model="objectId"
            label="Объект"
            endpoint="/api/objects"
            :initial="initialObject"
            :disabled="relationDisabled"
            :error="errors.objectId"
            @update:model-value="clearErrors"
          />
        </div>
        <div class="col-12 col-md-6">
          <ReferenceSelect
            id="supplier-contract-provider"
            v-model="providerId"
            label="Поставщик"
            endpoint="/api/unity-providers"
            :initial="initialProvider"
            :disabled="relationDisabled"
            :error="errors.unityProviderId"
            @update:model-value="clearErrors"
          />
        </div>
        <div class="col-12 col-md-6 col-lg-3">
          <TextInput
            id="supplier-contract-number"
            v-model="contractNum"
            label="Номер"
            :readonly="disabled"
            :error="errors.contractNum"
            maxlength="255"
          />
        </div>
        <div class="col-12 col-md-6 col-lg-3">
          <TextInput
            id="supplier-contract-date"
            v-model="contractDate"
            label="Дата договора"
            type="date"
            :readonly="disabled"
            :error="errors.contractDate"
            :validation-error="contractDateError"
          />
        </div>
        <div class="col-12 col-md-6 col-lg-3 form-checkbox-field">
          <label class="d-flex align-items-center gap-2 mb-0">
            <input
              v-model="indefinite"
              type="checkbox"
              class="form-check-input m-0"
              :disabled="disabled"
            />
            <span class="form-check-label">
              Бессрочный
            </span>
          </label>
        </div>
        <div class="col-12 col-md-6 col-lg-3">
          <TextInput
            id="supplier-contract-expiry"
            v-model="displayedExpiryDate"
            label="Действует до"
            type="date"
            :required="!indefinite"
            :disabled="indefinite"
            :readonly="disabled"
            :error="errors.expiryDate"
            :validation-error="expiryError"
          />
        </div>
        <div class="col-12 col-md-6 col-lg-4">
          <ReferenceSelect
            id="supplier-contract-unity"
            v-model="unityId"
            label="Коммуникация"
            endpoint="/api/unities"
            :initial="initialUnity"
            :disabled="relationDisabled"
            :error="errors.unityIds"
            @update:model-value="unityChanged"
          />
        </div>
        <div
          v-if="showMeter"
          class="col-12 col-md-6 col-lg-4"
        >
          <MeterSelect
            id="supplier-contract-meter"
            v-model="meterId"
            v-model:deadline="meterDeadline"
            :deadline-error="errors.nextVerificationDate"
            :utility-id="unityId"
            :disabled="meterDisabled"
            :error="errors.meterId"
            @update:model-value="clearErrors"
          />
        </div>
        <div class="col-12 col-md-6 col-lg-4 form-checkbox-field">
          <label class="d-flex align-items-center gap-2 mb-0">
            <input
              v-model="isSuspended"
              type="checkbox"
              class="form-check-input m-0"
              :disabled="disabled"
            />
            <span class="form-check-label">
              Договор приостановлен
            </span>
          </label>
        </div>
      </div>
      <div class="d-flex flex-wrap gap-2 mt-4">
        <button
          v-if="auth.canManageRentalRegistry"
          class="btn btn-primary"
          type="submit"
          :disabled="!canSave"
          :title="saveLabel"
        >
          {{ saveLabel }}
        </button>
        <FormBackButton :to="objectRoute" />
      </div>
    </form>
    <div
      v-if="record"
      v-show="activeTab === 'meters'"
      id="supplier-contract-meters-panel"
      role="tabpanel"
      aria-labelledby="supplier-contract-meters-tab"
    >
      <UnityProviderContractMeters
        :contract="record"
        :utility-id="meterUtility?.id"
        :disabled="saving"
        @updated="record = $event"
        @busy="meterActionBusy = $event"
      />
      <div class="card-body d-flex">
        <FormBackButton :to="objectRoute" />
      </div>
    </div>
  </section>
</template>
