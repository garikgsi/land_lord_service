<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import EmailInput from '../components/ui/EmailInput.vue';
import { computed, ref } from 'vue';
import { RouterLink } from 'vue-router';
import AuthCard from '../components/AuthCard.vue';
import useApi from '../use/api';
import type { MessageResponse } from '../types/use/Api';

const { api, errorText } = useApi();
const email = ref('');
const busy = ref(false);
const error = ref('');

const submitLabel = computed(() => (busy.value ? 'Отправляем…' : 'Отправить ссылку'));

async function submit() {
  busy.value = true;
  error.value = '';

  try {
    const result = await api<MessageResponse>(
      '/api/auth/forgot-password',
      { method: 'POST', body: JSON.stringify({ email: email.value.trim().toLowerCase() }) },
      false,
    );

    showNotice(result.message);
  } catch (e) {
    error.value = errorText(e);
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <AuthCard
    title="Восстановление пароля"
    description="Отправим ссылку на почту вашей учётной записи."
  >
    <ReportNotice
      v-if="error"
      :message="error"
    />
    <form @submit.prevent="submit">
      <label
        class="form-label"
        for="recovery-email"
      >
        Электронная почта
      </label>
      <EmailInput
        id="recovery-email"
        v-model="email"
        autocomplete="email"
        class="mb-4"
        required
        maxlength="254"
        :disabled="busy"
      />
      <button
        class="btn btn-primary w-100"
        :disabled="busy"
        :title="submitLabel"
      >
        {{ submitLabel }}
      </button>
    </form>
    <RouterLink
      class="d-block text-center mt-3"
      to="/login"
    >
      Вернуться ко входу
    </RouterLink>
  </AuthCard>
</template>
