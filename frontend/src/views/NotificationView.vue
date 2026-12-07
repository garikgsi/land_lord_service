<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import useApi from '../use/api';
import { useNotificationsStore } from '../store/notifications';
import type { Notification } from '../types/models/Notification';

const route = useRoute();
const { api, errorText } = useApi();
const notifications = useNotificationsStore();
const record = ref<Notification>();
const loading = ref(true);
const error = ref('');
const completionError = ref('');
const title = computed(() => record.value?.title ?? 'Уведомление');
const createdLabel = computed(() =>
  record.value ? new Date(record.value.createdAt).toLocaleString('ru-RU') : '',
);
const dueLabel = computed(() =>
  record.value?.dueDate
    ? new Date(record.value.dueDate + 'T00:00:00').toLocaleDateString('ru-RU')
    : '',
);
const saving = ref(false);
let controller: AbortController | undefined;

async function complete() {
  if (!record.value || record.value.readAt || saving.value) return;

  completionError.value = '';
  saving.value = true;

  try {
    record.value = await notifications.markCompleted(record.value.id);
  } catch (e) {
    completionError.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  error.value = '';

  try {
    const result = await api<Notification>('/api/notifications/' + route.params.id, {
      signal: current.signal,
    });

    if (current.signal.aborted) return;

    record.value = result;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

onMounted(load);
onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <div class="page-heading d-block d-md-flex">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Сообщение и связанная с ним запись.
      </p>
    </div>
    <RouterLink
      to="/notifications"
      class="btn"
    >
      К списку
    </RouterLink>
  </div>
  <p
    v-if="loading"
    role="status"
  >
    Загрузка…
  </p>
  <ReportNotice
    v-else-if="error"
    :message="error"
    action-label="Повторить"
    action-title="Повторить загрузку уведомления"
    @action="load"
  />
  <section
    v-else-if="record"
    class="card"
  >
    <div class="card-body">
      <ReportNotice
        v-if="completionError"
        :message="completionError"
      />
      <p class="text-secondary">
        Получено: {{ createdLabel }}
      </p>
      <p v-if="dueLabel">
        Дата исполнения: {{ dueLabel }}
      </p>
      <p class="notification-message">
        {{ record.message }}
      </p>
      <div class="d-flex flex-wrap align-items-center gap-2">
        <button
          v-if="!record.readAt"
          type="button"
          class="btn btn-primary"
          :disabled="saving"
          @click="complete"
        >
          Отметить выполненным
        </button>
        <span
          v-else
          class="text-success"
          role="status"
        >
          Выполнено
        </span>
        <RouterLink
          v-if="record.sourcePath"
          :to="record.sourcePath"
          class="btn"
          title="Открыть связанную с уведомлением запись"
        >
          Перейти к записи
        </RouterLink>
      </div>
    </div>
  </section>
</template>
