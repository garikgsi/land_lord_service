<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import FormBackButton from '../components/ui/FormBackButton.vue';
import useCreateNavigation from '../use/createNavigation';
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRoute, onBeforeRouteLeave } from 'vue-router';
import TextInput from '../components/ui/TextInput.vue';
import IntInput from '../components/ui/IntInput.vue';
import ReferenceSelect from '../components/ui/ReferenceSelect.vue';
import useApi, { ApiError } from '../use/api';
import { useAuthStore } from '../store/auth';
import { useRolesStore } from '../store/roles';
import {
  contractNotificationEvents,
  type ContractNotificationEvent,
  type NotificationType,
} from '../types/models/NotificationType';
import { DATA_SAVED_MESSAGE } from '../messages';

const { returnAfterCreate, returnAfterSave } = useCreateNavigation();
const listPath = '/settings/notification-types';
const route = useRoute();
const auth = useAuthStore();
const rolesStore = useRolesStore();
const { api, errorText } = useApi();
const record = ref<NotificationType>();
const creating = computed(() => !route.params.id);
const custom = computed(() => creating.value || !!record.value?.contractTypeId);
const contractTypeId = ref<number | null>(null);
const event = ref<ContractNotificationEvent | ''>('');
const contractType = computed(() => {
  const value = record.value;

  return value?.contractTypeId && value.contractTypeName
    ? { id: value.contractTypeId, name: value.contractTypeName }
    : undefined;
});
const name = ref('');
const days = ref('');
const roles = ref<string[]>([]);
const isActive = ref(true);
const original = ref('');
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const errors = ref<Record<string, string>>({});
const repeating = computed(() => record.value?.timing === 'repeat');
const dayLabel = computed(() => (repeating.value ? 'Повторять через, дней' : 'За сколько дней'));
const title = computed(() => creating.value ? 'Новое уведомление' : record.value?.name ?? 'Настройки уведомления');
const readOnly = computed(() => saving.value || !auth.isAdmin);
const payload = computed(() => ({
  name: name.value.trim(),
  days: Number(days.value),
  roles: roles.value,
  isActive: isActive.value,
  ...(custom.value ? { contractTypeId: contractTypeId.value, event: event.value || null } : {}),
}));
const dayError = computed(() =>
  /^\d+$/.test(days.value) &&
  Number(days.value) <= 2147483647 &&
  (!repeating.value || Number(days.value) >= 1)
    ? ''
    : repeating.value
      ? 'Укажите целое число дней от 1 до 2147483647.'
      : 'Укажите неотрицательное целое число дней.',
);
const canSave = computed(
  () =>
    !loading.value &&
    !saving.value &&
    auth.isAdmin &&
    (!custom.value || !!(contractTypeId.value && event.value)) &&
    !!name.value.trim() &&
    !dayError.value &&
    !Object.values(errors.value).some(Boolean) &&
    JSON.stringify(payload.value) !== original.value,
);
const saveLabel = computed(() => (saving.value ? 'Сохраняем…' : 'Сохранить'));

function assign(value: NotificationType) {
  record.value = value;
  name.value = value.name;
  days.value = String(value.days);
  roles.value = [...value.roles];
  isActive.value = value.isActive;
  contractTypeId.value = value.contractTypeId;
  event.value = value.event ?? '';
  original.value = JSON.stringify(payload.value);
}

function clearErrorsFromInput(event: Event) {
  if (event.target instanceof HTMLInputElement && event.target.type === 'checkbox') return;

  clearErrors();
}

function clearErrors() {
  errors.value = {};
}

async function load() {
  try {
    await rolesStore.load();

    if (!creating.value) assign(await api<NotificationType>('/api/notification-types/' + route.params.id));
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

async function save() {
  if (!canSave.value) return;

  saving.value = true;
  error.value = '';

  try {
    assign(
      await api<NotificationType>(creating.value ? '/api/notification-types' : '/api/notification-types/' + route.params.id, {
        method: creating.value ? 'POST' : 'PUT',
        body: JSON.stringify(payload.value),
      }),
    );
    showNotice(DATA_SAVED_MESSAGE);
    saving.value = false;

    if (creating.value) await returnAfterCreate(listPath);
    else await returnAfterSave();
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) errors.value = e.errors;
  } finally {
    saving.value = false;
  }
}

onBeforeRouteLeave(() => !auth.user || !saving.value);
onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Срок предупреждения и получатели уведомления. Изменения применятся при следующей генерации.
      </p>
    </div>
    <RouterLink
      :to="listPath"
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
    v-else-if="rolesStore.loaded && (record || creating)"
    class="card"
  >
    <form
      class="card-body"
      novalidate
      @submit.prevent="save"
      @input="clearErrorsFromInput"
      @change="clearErrors"
    >
      <div class="row g-3 align-items-start">
        <div class="col-12 col-md-8">
          <TextInput
            id="notification-type-name"
            v-model="name"
            label="Наименование"
            required
            :readonly="readOnly"
            :error="errors.name"
            maxlength="255"
          />
        </div>
        <div class="col-12 col-md-4">
          <IntInput
            id="notification-type-days"
            v-model="days"
            :label="dayLabel"
            required
            :readonly="readOnly"
            :error="errors.days"
            :validation-error="dayError"
          />
        </div>
      </div>
      <div
        v-if="custom"
        class="row g-3 mt-1"
      >
        <div class="col-12 col-md-6">
          <ReferenceSelect
            id="notification-contract-type"
            v-model="contractTypeId"
            label="Тип договора"
            endpoint="/api/contract-types"
            :initial="contractType"
            :allow-create="false"
            :disabled="readOnly"
            :error="errors.contractTypeId"
            @update:model-value="clearErrors"
          />
        </div>
        <div class="col-12 col-md-6">
          <label
            for="notification-contract-event"
            class="form-label required"
          >
            Событие
          </label>
          <select
            id="notification-contract-event"
            v-model="event"
            class="form-select"
            :class="{ 'is-invalid': errors.event }"
            :disabled="readOnly"
            required
          >
            <option
              value=""
              disabled
            >
              Выберите событие
            </option>
            <option
              v-for="(label, code) in contractNotificationEvents"
              :key="code"
              :value="code"
            >
              {{ label }}
            </option>
          </select>
          <div
            v-if="errors.event"
            class="invalid-feedback"
          >
            {{ errors.event }}
          </div>
        </div>
      </div>
      <fieldset class="mt-4">
        <legend class="form-label">
          Кого уведомлять
        </legend>
        <div class="d-flex flex-wrap gap-3">
          <label
            v-for="role in rolesStore.items"
            :key="role.code"
            class="form-check"
          >
            <input
              v-model="roles"
              type="checkbox"
              :value="role.code"
              class="form-check-input"
              :disabled="readOnly"
            />
            <span class="form-check-label">
              {{ role.label }}
            </span>
          </label>
        </div>
        <div
          v-if="errors.roles"
          class="invalid-feedback d-block"
        >
          {{ errors.roles }}
        </div>
      </fieldset>
      <div class="hr-text">
        Состояние
      </div>
      <label class="form-check">
        <input
          v-model="isActive"
          type="checkbox"
          class="form-check-input"
          :disabled="readOnly"
        />
        <span class="form-check-label">
          Уведомления включены
        </span>
      </label>
      <div class="d-flex flex-wrap gap-2 mt-4">
        <button
          v-if="auth.isAdmin"
          type="submit"
          class="btn btn-primary"
          :disabled="!canSave"
          :title="saveLabel"
        >
          {{ saveLabel }}
        </button>
        <FormBackButton :to="listPath" />
      </div>
    </form>
  </section>
</template>
