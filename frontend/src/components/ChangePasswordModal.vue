<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { offerPasswordSave } from '../use/loginForm';
import { useAuthStore } from '../store/auth';
import useApi, { ApiError } from '../use/api';
import type { ApiErrors } from '../types/use/Api';
import FormModal from './ui/FormModal.vue';
import ModalFormActions from './ui/ModalFormActions.vue';
import ReportNotice from './ui/ReportNotice.vue';

const emit = defineEmits<{ close: [] }>();
const auth = useAuthStore();
const router = useRouter();
const { errorText } = useApi();

const currentPassword = ref('');
const newPassword = ref('');
const confirmPassword = ref('');
const fieldErrors = ref<ApiErrors>({});
const error = ref('');
const saving = ref(false);
const canSave = computed(() => !!(currentPassword.value && newPassword.value && confirmPassword.value));

const currentPasswordDescription = computed(() =>
  fieldErrors.value.currentPassword ? 'profile-current-password-error' : undefined,
);
const newPasswordDescription = computed(() =>
  fieldErrors.value.newPassword ? 'profile-new-password-error' : 'profile-new-password-hint',
);
const confirmPasswordDescription = computed(() =>
  fieldErrors.value.confirmPassword ? 'profile-confirm-password-error' : undefined,
);

function clearNewPasswordErrors() {
  delete fieldErrors.value.newPassword;
  delete fieldErrors.value.confirmPassword;
}

async function save() {
  if (saving.value || !canSave.value) return;

  error.value = '';
  fieldErrors.value = {};

  if (newPassword.value !== confirmPassword.value) {
    fieldErrors.value.confirmPassword = 'Пароли не совпадают.';

    return;
  }

  saving.value = true;

  try {
    const email = auth.user?.email;
    const changed = await auth.changePassword(currentPassword.value, newPassword.value, confirmPassword.value);

    emit('close');

    if (changed) {
      if (email) await offerPasswordSave(email, newPassword.value);

      await router.replace({ path: '/login', query: { reset: '1', redirect: '/profile' } });
    }
  } catch (failure) {
    if (failure instanceof ApiError && Object.keys(failure.errors).length) {
      fieldErrors.value = failure.errors;
    } else {
      error.value = errorText(failure);
    }
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <FormModal
    title="Изменить свой пароль"
    compact
    :busy="saving"
    @close="emit('close')"
  >
    <form @submit.prevent="save">
      <div class="modal-body">
        <ReportNotice
          v-if="error"
          :message="error"
        />
        <div class="mb-3">
          <label
            for="profile-current-password"
            class="form-label"
          >
            Текущий пароль
          </label>
          <input
            id="profile-current-password"
            v-model="currentPassword"
            type="password"
            autocomplete="current-password"
            class="form-control"
            :class="{ 'is-invalid': fieldErrors.currentPassword }"
            :aria-invalid="!!fieldErrors.currentPassword"
            :aria-describedby="currentPasswordDescription"
            :disabled="saving"
            maxlength="4096"
            required
            autofocus
            @input="delete fieldErrors.currentPassword"
          />
          <div
            v-if="fieldErrors.currentPassword"
            id="profile-current-password-error"
            class="invalid-feedback"
            role="alert"
          >
            {{ fieldErrors.currentPassword }}
          </div>
        </div>
        <div class="mb-3">
          <label
            for="profile-new-password"
            class="form-label"
          >
            Новый пароль
          </label>
          <input
            id="profile-new-password"
            v-model="newPassword"
            type="password"
            autocomplete="new-password"
            class="form-control"
            :class="{ 'is-invalid': fieldErrors.newPassword }"
            :aria-invalid="!!fieldErrors.newPassword"
            :aria-describedby="newPasswordDescription"
            :disabled="saving"
            minlength="10"
            maxlength="4096"
            required
            @input="clearNewPasswordErrors"
          />
          <div
            v-if="fieldErrors.newPassword"
            id="profile-new-password-error"
            class="invalid-feedback"
            role="alert"
          >
            {{ fieldErrors.newPassword }}
          </div>
          <div
            v-else
            id="profile-new-password-hint"
            class="form-hint"
          >
            Не менее 10 символов.
          </div>
        </div>
        <div>
          <label
            for="profile-confirm-password"
            class="form-label"
          >
            Повторите новый пароль
          </label>
          <input
            id="profile-confirm-password"
            v-model="confirmPassword"
            type="password"
            autocomplete="new-password"
            class="form-control"
            :class="{ 'is-invalid': fieldErrors.confirmPassword }"
            :aria-invalid="!!fieldErrors.confirmPassword"
            :aria-describedby="confirmPasswordDescription"
            :disabled="saving"
            maxlength="4096"
            required
            @input="delete fieldErrors.confirmPassword"
          />
          <div
            v-if="fieldErrors.confirmPassword"
            id="profile-confirm-password-error"
            class="invalid-feedback"
            role="alert"
          >
            {{ fieldErrors.confirmPassword }}
          </div>
        </div>
      </div>
      <ModalFormActions
        :saving="saving"
        :can-save="canSave"
        @close="emit('close')"
      />
    </form>
  </FormModal>
</template>
