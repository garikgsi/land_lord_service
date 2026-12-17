<script setup lang="ts">
import { formatDate, formatDateTime } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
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
const readError = ref('');
const sourceLabel = computed(() => record.value?.sourcePath?.startsWith('/contracts/') ? 'Открыть договор' : 'Перейти к записи');
const title = computed(() => record.value?.title ?? 'Уведомление');
const createdLabel = computed(() =>
  record.value ? formatDateTime(record.value.createdAt) : '',
);
const dueLabel = computed(() =>
  record.value?.dueDate ? formatDate(record.value.dueDate) : '',
);
const saving = ref(false);
let controller: AbortController | undefined;

async function readNotification() {
  if (!record.value || record.value.readAt || saving.value) return;

  readError.value = '';
  saving.value = true;

  try {
    record.value = await notifications.markRead(record.value.id);
  } catch (e) {
    readError.value = errorText(e);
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

watch(() => route.params.id, load, { immediate: true });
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
        v-if="readError"
        :message="readError"
      />
      <p class="text-secondary">
        Получено: {{ createdLabel }}
      </p>
      <p v-if="dueLabel">
        Дата события: {{ dueLabel }}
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
          @click="readNotification"
        >
          Отметить прочитанным
        </button>
        <span
          v-else
          class="text-success"
          role="status"
        >
          Прочитано
        </span>
        <RouterLink
          v-if="record.sourcePath"
          :to="record.sourcePath"
          class="btn"
          title="Открыть связанную с уведомлением запись"
        >
          {{ sourceLabel }}
        </RouterLink>
        <RouterLink v-if="record.taskPath"
                    :to="record.taskPath"
                    class="btn">
          Открыть задачу
        </RouterLink>
      </div>
    </div>
  </section>
</template>
