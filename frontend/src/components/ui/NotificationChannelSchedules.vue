<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { IconBell, IconChevronRight, IconDeviceMobile, IconMail, IconPencil } from '@tabler/icons-vue';
import FormModal from './FormModal.vue';
import ModalFormActions from './ModalFormActions.vue';
import NotificationScheduleFields from './NotificationScheduleFields.vue';
import ReportNotice from './ReportNotice.vue';
import type { NotificationDeliveryWindow } from '../../types/models/NotificationDeliveryWindow';
import { DATA_SAVED_MESSAGE } from '../../messages';
import useApi from '../../use/api';
import { showNotice } from '../../use/notice';

interface ChannelSchedule {
  channel: string;
  label: string;
  common: NotificationDeliveryWindow;
  personal: NotificationDeliveryWindow | null;
}

interface ScheduleDraft extends ChannelSchedule {
  draft: NotificationDeliveryWindow;
  inherit: boolean;
  timeError: string;
  weekdayError: string;
  endErrorId: string;
}

const props = defineProps<{ personal?: boolean }>();
const rows = ref<ScheduleDraft[]>([]);
const loadError = ref('');
const loading = ref(true);
const editing = ref(false);
const commonEditor = ref<ScheduleDraft | null>(null);
const commonSaveError = ref('');
const saving = ref(false);
const editButton = ref<HTMLButtonElement | null>(null);
const { api, errorText } = useApi();
const path = props.personal ? '/api/me/notification-channels' : '/api/settings/notification-channels';
const title = props.personal ? 'Настройка уведомлений' : 'Расписание уведомлений';
const weekdayOptions = [
  { value: 1, short: 'Пн', label: 'Понедельник' },
  { value: 2, short: 'Вт', label: 'Вторник' },
  { value: 3, short: 'Ср', label: 'Среда' },
  { value: 4, short: 'Чт', label: 'Четверг' },
  { value: 5, short: 'Пт', label: 'Пятница' },
  { value: 6, short: 'Сб', label: 'Суббота' },
  { value: 7, short: 'Вс', label: 'Воскресенье' },
];
const changedRows = computed(() => rows.value.filter(changed));
const canSaveCommon = computed(() => commonEditor.value !== null && changed(commonEditor.value));
const summaries = computed(() => rows.value.map((row) => {
  const window = row.personal ?? row.common;

  return {
    channel: row.channel,
    label: row.label,
    icon: channelIcon(row.channel),
    source: row.personal ? 'Личное расписание' : 'Общее расписание',
    window: window.enabled ? timeLabel(window) : 'Отключено',
    days: daysLabel(window),
  };
}));

function resetDraft(row: ScheduleDraft) {
  row.draft = { ...(row.personal ?? row.common) };
  row.inherit = props.personal === true && row.personal === null;
  row.timeError = '';
  row.weekdayError = '';
}

async function load() {
  loadError.value = '';
  loading.value = true;

  try {
    const { channels } = await api<{ channels: ChannelSchedule[] }>(path);

    rows.value = channels.map((channel) => ({
      ...channel,
      draft: { ...(channel.personal ?? channel.common) },
      inherit: props.personal === true && channel.personal === null,
      timeError: '',
      weekdayError: '',
      endErrorId: 'notification-end-' + channel.channel,
    }));
  } catch (cause) {
    loadError.value = errorText(cause);
  } finally {
    loading.value = false;
  }
}

function channelIcon(channel: string) {
  if (channel === 'push') return IconDeviceMobile;

  if (channel === 'email') return IconMail;

  return IconBell;
}

function channelStyle(channel: string) {
  if (channel === 'push') return { '--channel-color': 'var(--tblr-indigo)' };

  if (channel === 'email') return { '--channel-color': 'var(--tblr-azure)' };

  return { '--channel-color': 'var(--tblr-blue)' };
}

function timeLabel(window: NotificationDeliveryWindow) {
  return window.start + '–' + window.end + ' МСК';
}

function daysLabel(window: NotificationDeliveryWindow) {
  const days = weekdayOptions.filter((option) => window.weekdays.includes(option.value));

  return days.map((day) => day.short).join(', ')
    + (window.excludeHolidays ? ' · Без официальных праздников' : '');
}

function toggleWeekday(row: ScheduleDraft, weekday: number) {
  const selected = row.draft.weekdays;

  row.draft.weekdays = selected.includes(weekday)
    ? selected.filter((day) => day !== weekday)
    : [...selected, weekday].sort((first, second) => first - second);
  row.weekdayError = '';
}

function scheduleForSave(row: ScheduleDraft): NotificationDeliveryWindow | null {
  if (row.inherit) return null;

  // Hidden fields must retain the last saved schedule when turning delivery off.
  const window = row.draft.enabled ? row.draft : row.personal ?? row.common;

  return { ...window, enabled: row.draft.enabled };
}

function changed(row: ScheduleDraft) {
  const saved = props.personal ? row.personal : row.common;
  const schedule = scheduleForSave(row);

  if (!saved || !schedule) return saved !== schedule;

  return schedule.enabled !== saved.enabled
    || schedule.start !== saved.start
    || schedule.end !== saved.end
    || schedule.excludeHolidays !== saved.excludeHolidays
    || schedule.weekdays.length !== saved.weekdays.length
    || schedule.weekdays.some((day) => !saved.weekdays.includes(day));
}

function valid(row: ScheduleDraft) {
  row.timeError = '';
  row.weekdayError = '';

  if (row.inherit || !row.draft.enabled) return true;

  if (row.draft.start >= row.draft.end) {
    row.timeError = 'Время окончания должно быть позже начала.';
  }

  if (!row.draft.weekdays.length) {
    row.weekdayError = 'Выберите хотя бы один день недели.';
  }

  return !row.timeError && !row.weekdayError;
}

function beginEdit() {
  rows.value.forEach(resetDraft);
  editing.value = true;
}

async function closeEditor() {
  rows.value.forEach(resetDraft);
  editing.value = false;
  await nextTick();
  editButton.value?.focus();
}

async function savePersonal() {
  if (!changedRows.value.length || saving.value) return;

  const invalid = changedRows.value.filter((row) => !valid(row));

  if (invalid.length) return;

  const changes = changedRows.value.map((row) => ({
    row,
    channel: row.channel,
    schedule: scheduleForSave(row),
  }));

  saving.value = true;

  try {
    await api(path, {
      method: 'PATCH',
      body: JSON.stringify({ channels: changes.map(({ channel, schedule }) => ({ channel, schedule })) }),
    });

    for (const { row, schedule } of changes) row.personal = schedule;

    showNotice(DATA_SAVED_MESSAGE);
    await closeEditor();
  } catch (cause) {
    showNotice(errorText(cause), 'danger');
  } finally {
    saving.value = false;
  }
}

function beginCommonEdit(row: ScheduleDraft) {
  resetDraft(row);
  commonSaveError.value = '';
  commonEditor.value = row;
}

function closeCommonEditor() {
  commonEditor.value = null;
}

async function saveCommon() {
  const row = commonEditor.value;

  if (!row || saving.value || !canSaveCommon.value || !valid(row)) return;

  const schedule = { ...row.draft };

  saving.value = true;
  commonSaveError.value = '';

  try {
    await api(path + '/' + encodeURIComponent(row.channel), {
      method: 'PUT',
      body: JSON.stringify({ schedule }),
    });
    row.common = schedule;
    closeCommonEditor();
    showNotice(DATA_SAVED_MESSAGE);
  } catch (cause) {
    commonSaveError.value = errorText(cause);
  } finally {
    saving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <section class="card">
    <div class="card-header">
      <h2
        class="card-title fw-semibold"
        :class="{ 'fs-2': !personal }"
      >
        {{ title }}
      </h2>
      <div
        v-if="personal && !editing && rows.length"
        class="card-actions"
      >
        <button
          ref="editButton"
          type="button"
          class="btn btn-icon btn-ghost-secondary"
          aria-label="Редактировать уведомления"
          title="Редактировать уведомления"
          @click="beginEdit"
        >
          <IconPencil :size="18" />
        </button>
      </div>
    </div>

    <div
      v-if="loading"
      class="card-body text-secondary"
      role="status"
    >
      Загружаем расписание…
    </div>
    <div
      v-else-if="loadError"
      class="card-body"
    >
      <ReportNotice
        :message="loadError"
        action-label="Повторить"
        @action="load"
      />
      <button
        type="button"
        class="btn btn-outline-secondary"
        @click="load"
      >
        Повторить загрузку
      </button>
    </div>
    <div
      v-else-if="!personal"
      class="list-group list-group-flush"
    >
      <button
        v-for="row in rows"
        :key="row.channel"
        type="button"
        class="list-group-item list-group-item-action"
        aria-haspopup="dialog"
        @click="beginCommonEdit(row)"
      >
        <span class="list-group-item-media">
          <component
            :is="channelIcon(row.channel)"
            :size="20"
            class="channel-icon"
            :style="channelStyle(row.channel)"
            aria-hidden="true"
          />
        </span>
        <span class="list-group-item-content">
          <span class="list-group-item-title text-wrap fw-medium">
            {{ row.label }}
          </span>
          <span class="list-group-item-description small text-wrap">
            {{ timeLabel(row.common) }} · {{ daysLabel(row.common) }}
          </span>
        </span>
        <IconChevronRight
          class="list-group-item-meta"
          :size="18"
          aria-hidden="true"
        />
      </button>
    </div>
    <template v-else-if="!editing">
      <div class="list-group list-group-flush">
        <div
          v-for="row in summaries"
          :key="row.channel"
          class="list-group-item channel-preview"
        >
          <h3 class="notification-channel-title channel-preview-title text-center mb-0">
            {{ row.label }}
          </h3>
          <component
            :is="row.icon"
            :size="19"
            class="channel-icon"
            :style="channelStyle(row.channel)"
            aria-hidden="true"
          />
          <div class="text-break">
            <div class="small text-secondary">
              {{ row.source }}
            </div>
            <div class="small text-secondary">
              {{ row.days }}
            </div>
          </div>
          <div class="schedule-summary text-end fw-medium">
            {{ row.window }}
          </div>
        </div>
      </div>
    </template>
    <form
      v-else
      @submit.prevent="savePersonal"
    >
      <div class="card-body">
        <p class="text-secondary mb-3">
          При исключении праздников учитываются официальные переносы рабочих дней.
        </p>
        <div
          v-for="row in rows"
          :key="row.channel"
          class="mt-4"
        >
          <fieldset
            :disabled="saving"
            :aria-labelledby="'notification-channel-' + row.channel"
          >
            <h3
              :id="'notification-channel-' + row.channel"
              class="notification-channel-title channel-editor-title mb-3 text-center"
              :style="channelStyle(row.channel)"
            >
              <span class="d-inline-flex align-items-center gap-2">
                <component
                  :is="channelIcon(row.channel)"
                  :size="19"
                  class="channel-icon flex-shrink-0"
                  aria-hidden="true"
                />
                <span>
                  {{ row.label }}
                </span>
              </span>
            </h3>
            <label
              class="form-check form-switch mb-2"
            >
              <input
                v-model="row.inherit"
                class="form-check-input"
                type="checkbox"
                role="switch"
              />
              <span class="form-check-label">
                Использовать общие настройки
              </span>
            </label>
            <p
              v-if="row.inherit"
              class="mb-2 text-secondary"
            >
              {{ timeLabel(row.common) }} · {{ daysLabel(row.common) }}
            </p>
            <div
              v-else
              class="d-flex flex-column gap-3 mb-2"
            >
              <label
                class="form-check form-switch mb-2"
              >
                <input
                  v-model="row.draft.enabled"
                  class="form-check-input"
                  type="checkbox"
                  role="switch"
                />
                <span class="form-check-label">
                  Получать оповещения
                </span>
              </label>
              <NotificationScheduleFields
                v-if="row.draft.enabled"
                v-model="row.draft"
                :days="weekdayOptions"
                :weekday-error="row.weekdayError"
                :time-error="row.timeError"
                :end-error-id="row.endErrorId"
                @toggle-weekday="toggleWeekday(row, $event)"
                @clear-time-error="row.timeError = ''"
              />
            </div>
          </fieldset>
        </div>
      </div>
      <div class="card-footer d-flex flex-wrap justify-content-between gap-2">
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="saving || !changedRows.length"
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

    <FormModal
      v-if="commonEditor"
      :title="commonEditor.label"
      subtitle="Расписание уведомлений"
      :busy="saving"
      @close="closeCommonEditor"
    >
      <form @submit.prevent="saveCommon">
        <fieldset
          class="modal-body"
          :disabled="saving"
        >
          <div
            v-if="commonSaveError"
            class="alert alert-danger"
            role="alert"
          >
            {{ commonSaveError }}
          </div>
          <p class="text-secondary mb-3">
            Время по Москве. При исключении праздников учитываются официальные переносы рабочих дней.
          </p>
          <NotificationScheduleFields
            v-model="commonEditor.draft"
            :days="weekdayOptions"
            :weekday-error="commonEditor.weekdayError"
            :time-error="commonEditor.timeError"
            :end-error-id="commonEditor.endErrorId"
            @toggle-weekday="toggleWeekday(commonEditor, $event)"
            @clear-time-error="commonEditor.timeError = ''"
          />
        </fieldset>
        <ModalFormActions
          :saving="saving"
          :can-save="canSaveCommon"
          @close="closeCommonEditor"
        />
      </form>
    </FormModal>
  </section>
</template>

<style scoped>
.notification-channel-title {
  font-size: 1.125rem;
  font-weight: var(--tblr-font-weight-semibold);
}

.channel-preview {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: .5rem .75rem;
}

.channel-preview-title {
  grid-column: 1 / -1;
}

.channel-editor-title {
  display: grid;
  grid-template-columns: minmax(1rem, 1fr) minmax(0, auto) minmax(1rem, 1fr);
  align-items: center;
  gap: .75rem;
}

.channel-editor-title,
.channel-icon {
  color: color-mix(in oklab, var(--channel-color) 75%, var(--tblr-body-color));
}

.channel-editor-title::before,
.channel-editor-title::after {
  content: '';
  border-block-start: 1px solid color-mix(in oklab, currentColor 45%, transparent);
}

.schedule-summary {
  white-space: nowrap;
}

@media (max-width: 360px) {
  .schedule-summary {
    white-space: normal;
  }
}
</style>
