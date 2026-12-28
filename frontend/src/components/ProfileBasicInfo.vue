<script setup lang="ts">
import { computed, nextTick, reactive, ref } from 'vue';
import { IconBriefcase, IconClock, IconPencil, IconPhone, IconUser } from '@tabler/icons-vue';
import PhoneInput from './ui/PhoneInput.vue';
import { DATA_SAVED_MESSAGE } from '../messages';
import { useAuthStore } from '../store/auth';
import type { User } from '../types/models/User';
import useApi, { ApiError } from '../use/api';
import { showNotice } from '../use/notice';
import useValidation from '../use/validation';
import { userFormPayload } from '../userForm';
import type { ApiErrors } from '../types/use/Api';

const auth = useAuthStore();
const { api, errorText } = useApi();
const validation = useValidation();
const editing = ref(false);
const saving = ref(false);
const editButton = ref<HTMLButtonElement | null>(null);
const firstNameInput = ref<HTMLInputElement | null>(null);
const formError = ref('');
const fieldErrors = ref<ApiErrors>({});
const form = reactive({ firstName: '', lastName: '', phone: '', position: '' });
const details = computed(() => [
  { label: 'Имя и фамилия', value: [auth.user?.firstName, auth.user?.lastName].filter(Boolean).join(' '), icon: IconUser },
  { label: 'Должность', value: auth.user?.position, icon: IconBriefcase },
  { label: 'Телефон', value: auth.user?.phone, icon: IconPhone },
  { label: 'Часовой пояс', value: '+3 МСК', icon: IconClock },
]);

async function beginEdit() {
  if (!auth.user || !auth.isAdmin) return;

  Object.assign(form, {
    firstName: auth.user.firstName ?? '',
    lastName: auth.user.lastName ?? '',
    phone: auth.user.phone ?? '',
    position: auth.user.position ?? '',
  });
  formError.value = '';
  fieldErrors.value = {};
  editing.value = true;
  await nextTick();
  firstNameInput.value?.focus();
}

async function closeEditor() {
  editing.value = false;
  await nextTick();
  editButton.value?.focus();
}

async function save() {
  if (!auth.user || !auth.isAdmin || saving.value) return;

  fieldErrors.value = validation.userProfile({ ...form, email: auth.user.email });
  formError.value = '';

  if (Object.keys(fieldErrors.value).length) return;

  const path = '/api/admin/users/' + auth.user.id;

  saving.value = true;

  try {
    const current = await api<User>(path);
    const updated = await api<User>(path, {
      method: 'PUT',
      body: JSON.stringify(userFormPayload({ ...current, ...form })),
    });

    if (auth.user?.id === updated.id) auth.user = updated;

    showNotice(DATA_SAVED_MESSAGE);
    await closeEditor();
  } catch (cause) {
    if (cause instanceof ApiError) fieldErrors.value = cause.errors;

    formError.value = errorText(cause);
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <section class="card">
    <div class="card-header">
      <h2 class="card-title fw-semibold">
        Основные данные
      </h2>
      <div
        v-if="auth.isAdmin && !editing"
        class="card-actions"
      >
        <button
          ref="editButton"
          type="button"
          class="btn btn-icon btn-ghost-secondary"
          aria-label="Редактировать основные данные"
          title="Редактировать основные данные"
          @click="beginEdit"
        >
          <IconPencil :size="18" />
        </button>
      </div>
    </div>

    <div
      v-if="!editing"
      class="card-body"
    >
      <dl class="d-grid gap-3 mb-0">
        <div
          v-for="item in details"
          :key="item.label"
          class="d-flex align-items-start gap-3"
        >
          <component
            :is="item.icon"
            :size="19"
            class="text-secondary mt-1 flex-shrink-0"
            aria-hidden="true"
          />
          <div class="text-break">
            <dt class="small text-secondary fw-normal">
              {{ item.label }}
            </dt>
            <dd class="fw-medium mb-0">
              {{ item.value || '—' }}
            </dd>
          </div>
        </div>
      </dl>
      <p
        v-if="!auth.isAdmin"
        class="small text-secondary mb-0 mt-3"
      >
        Изменить данные может администратор.
      </p>
    </div>

    <form
      v-else
      novalidate
      @submit.prevent="save"
      @input="fieldErrors = {}"
    >
      <fieldset
        class="card-body"
        :disabled="saving"
      >
        <div
          v-if="formError"
          class="alert alert-danger"
          role="alert"
        >
          {{ formError }}
        </div>
        <div class="row g-3">
          <div class="col-sm-6">
            <label
              for="profile-first-name"
              class="form-label"
            >
              Имя
            </label>
            <input
              id="profile-first-name"
              ref="firstNameInput"
              v-model="form.firstName"
              class="form-control"
              :class="{ 'is-invalid': fieldErrors.firstName }"
              :aria-invalid="Boolean(fieldErrors.firstName)"
              aria-describedby="profile-first-name-error"
              autocomplete="given-name"
              maxlength="100"
              required
            />
            <div
              id="profile-first-name-error"
              class="invalid-feedback"
            >
              {{ fieldErrors.firstName }}
            </div>
          </div>
          <div class="col-sm-6">
            <label
              for="profile-last-name"
              class="form-label"
            >
              Фамилия
            </label>
            <input
              id="profile-last-name"
              v-model="form.lastName"
              class="form-control"
              autocomplete="family-name"
              maxlength="100"
            />
          </div>
          <div class="col-12">
            <label
              for="profile-position"
              class="form-label"
            >
              Должность
            </label>
            <input
              id="profile-position"
              v-model="form.position"
              class="form-control"
              autocomplete="organization-title"
              maxlength="160"
            />
          </div>
          <div class="col-12">
            <label
              for="profile-phone"
              class="form-label"
            >
              Телефон
            </label>
            <PhoneInput
              id="profile-phone"
              v-model="form.phone"
              :error="fieldErrors.phone"
            />
          </div>
        </div>
      </fieldset>
      <div class="card-footer d-flex flex-wrap justify-content-between gap-2">
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="saving"
        >
          Сохранить
        </button>
        <button
          type="button"
          class="btn btn-outline-secondary"
          :disabled="saving"
          @click="closeEditor"
        >
          Отмена
        </button>
      </div>
    </form>
  </section>
</template>
