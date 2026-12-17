<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { App } from '@capacitor/app';
import { PushNotifications } from '@capacitor/push-notifications';
import type { PluginListenerHandle } from '@capacitor/core';
import { useAuthStore } from '../../store/auth';
import { useNotificationsStore } from '../../store/notifications';
import useApi from '../../use/api';
import { androidSession } from '../../use/androidSession';
import { fetchAndroidRelease, newerAndroidRelease } from '../../use/androidRelease';
import type { AndroidRelease } from '../../types/models/AndroidRelease';
import FormModal from './FormModal.vue';

const auth = useAuthStore();
const notifications = useNotificationsStore();
const router = useRouter();
const { api } = useApi();
const update = ref<AndroidRelease | null>(null);
const ask = ref(false);
const listeners: PluginListenerHandle[] = [];
const devicePath = '/api/notifications/device';
let checkedAt = 0;
let ready = false;
let registration = 0;

async function checkVersion() {
  if (Date.now() - checkedAt < 15 * 60 * 1000) return;

  checkedAt = Date.now();
  const release = await fetchAndroidRelease(AbortSignal.timeout(10000));
  const info = await App.getInfo();

  update.value = newerAndroidRelease(release, info.build);
}

async function register(askNow = false) {
  const user = auth.user;
  const version = ++registration;

  ask.value = false;

  if (!ready || !androidSession || !user) return;

  const status = await androidSession.pushStatus();

  if (!status.configured || version !== registration) return;

  const permission = askNow
    ? await PushNotifications.requestPermissions()
    : await PushNotifications.checkPermissions();

  if (version !== registration || user !== auth.user) return;

  if (permission.receive === 'granted' && (askNow || status.enabled)) {
    await PushNotifications.register();
  } else {
    ask.value = !askNow && permission.receive === 'prompt' && !sessionStorage.getItem('lls.push.later');
    await api(devicePath, { method: 'DELETE' });
  }
}

function later() {
  sessionStorage.setItem('lls.push.later', '1');
  ask.value = false;
}

function resume() {
  void checkVersion().catch(() => undefined);
  void register().catch(() => undefined);
}

watch(() => auth.user, () => {
  void register().catch(() => undefined);
});

onMounted(async () => {
  listeners.push(await PushNotifications.addListener('pushNotificationActionPerformed', (event) => {
    const id = event.notification.data?.notificationId;

    if (typeof id === 'string' && /^[1-9][0-9]*$/.test(id)) {
      void router.push('/notifications/' + id);
    }
  }));
  listeners.push(await PushNotifications.addListener('registration', ({ value }) => {
    if (auth.user) {
      void api(devicePath, { method: 'PUT', body: JSON.stringify({ token: value }) })
        .catch(() => undefined);
    }
  }));
  listeners.push(await PushNotifications.addListener('pushNotificationReceived', () => {
    if (auth.user) void notifications.refresh().catch(() => undefined);
  }));
  listeners.push(await App.addListener('resume', resume));
  ready = true;
  resume();
});

onBeforeUnmount(() => {
  ready = false;
  registration++;

  for (const listener of listeners) void listener.remove();
});
</script>

<template>
  <FormModal v-if="update"
             :title="'Доступна версия ' + update.versionName"
             compact
             @close="update = null">
    <div class="modal-body">
      {{ update.releaseNotes }}
    </div>
    <div class="modal-footer">
      <button type="button"
              class="btn"
              @click="update = null">
        Позже
      </button>
      <a class="btn btn-primary"
         :href="update.apkUrl"
         target="_blank"
         rel="noopener"
         @click="update = null">
        Скачать APK
      </a>
    </div>
  </FormModal>
  <FormModal v-else-if="ask"
             title="Напоминания по договорам"
             compact
             @close="later">
    <div class="modal-body">
      Разрешите уведомления о продлении, индексации и неподписанных договорах.
      Без разрешения непрочитанные напоминания придут по почте.
    </div>
    <div class="modal-footer">
      <button type="button"
              class="btn"
              @click="later">
        Позже
      </button>
      <button type="button"
              class="btn btn-primary"
              @click="register(true).catch(later)">
        Продолжить
      </button>
    </div>
  </FormModal>
</template>
