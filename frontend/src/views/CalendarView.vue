<script setup lang="ts">
import { RouterLink, useRoute } from 'vue-router';
import { formatDate, formatDateTime } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { IconAlertCircle, IconCheck, IconPlus } from '@tabler/icons-vue';
import FullCalendar, {
  type CalendarOptions,
  type EventSourceFuncInfo,
  type EventInput,
} from '@fullcalendar/vue3';
import dayGridPlugin from '@fullcalendar/vue3/daygrid';
import interactionPlugin from '@fullcalendar/vue3/interaction';
import listPlugin from '@fullcalendar/vue3/list';
import themePlugin from '@fullcalendar/vue3/themes/classic';
import ruLocale from '@fullcalendar/vue3/locales/ru';
import '@fullcalendar/vue3/skeleton.css';
import '@fullcalendar/vue3/themes/classic/theme.css';
import '@fullcalendar/vue3/themes/classic/palette.css';
import Badge from '../components/ui/Badge.vue';
import EntityPreviewBadge from '../components/ui/EntityPreviewBadge.vue';
import ColorInput from '../components/ui/ColorInput.vue';
import DataTableFilters from '../components/ui/DataTableFilters.vue';
import FormModal from '../components/ui/FormModal.vue';
import { useCalendarTasksStore } from '../store/calendarTasks';
import { entityColor } from '../store/colors';
import { useServiceSettingsStore } from '../store/serviceSettings';
import type {
  CalendarEmployee,
  CalendarEmployees,
  CalendarEvent,
  CalendarEventCategory,
  CalendarScope,
  CalendarScopeId,
  CalendarScopes,
  ContractCalendar,
  OverdueCalendarTask,
  PersonalCalendarForm,
} from '../types/api/ContractCalendar';
import useApi from '../use/api';
import useColor from '../use/color';
import useEvent from '../use/event';
import { isCalendarEventCompleted } from '../use/calendarEvent';

type CompletionFilter = 'all' | 'completed' | 'pending';

const categories = {
  'contract-renewal': { label: 'Продление договора', color: entityColor('#206bc4') },
  'contract-indexation': { label: 'Индексация', color: entityColor('#ae3ec9') },
  'contract-termination': { label: 'Расторжение договора', color: entityColor('#d63939') },
  'meter-verification': { label: 'Поверка счётчика', color: entityColor('#f59f00') },
  'meter-reading': { label: 'Передача показаний', color: entityColor('#0ca678') },
  'contract-signing': { label: 'Подписание договора', color: entityColor('#4263eb') },
  'object-tax-accrual': { label: 'Начислить по имуществу', color: entityColor('#7048e8') },
  'object-tax-payment': { label: 'Оплатить по имуществу', color: entityColor('#c2255c') },
  other: { label: 'Другие напоминания', color: entityColor('#182433') },
  personal: { label: 'Личные события', color: entityColor('#17a2b8') },
};
const calendarCategories: Record<Exclude<CalendarScopeId, 'all'>, CalendarEventCategory[]> = {
  lawyer: ['contract-renewal', 'contract-indexation', 'contract-termination', 'contract-signing'],
  technician: ['meter-verification', 'meter-reading'],
  accountant: ['object-tax-accrual', 'object-tax-payment'],
  personal: ['personal'],
};
const statuses = {
  pending: '',
  completed: 'Выполнено',
  submitted: 'Показания переданы',
  'submitted-late': 'Показания переданы с просрочкой',
};
const settings = useServiceSettingsStore();
const { api, errorText } = useApi();
const { colorStyle } = useColor();
const browserEvents = useEvent();
const calendar = ref<InstanceType<typeof FullCalendar> | null>(null);
const selected = ref<CalendarEvent>();
const route = useRoute();
const linkedDate = computed(() => {
  const date = route.query.date;

  return typeof date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(date)
    && Number.isFinite(Date.parse(date)) ? date : undefined;
});
const linkedEventId = computed(() => {
  const event = route.query.event;

  if (typeof event !== 'string') return;

  if (/^[1-9]\d*$/.test(event)) return 'role-' + event;

  return /^(role|personal)-[1-9]\d*$/.test(event) ? event : undefined;
});
let requestedEventId = linkedEventId.value;
const calendarTasks = useCalendarTasksStore();
const moscowCalendarDate = new Intl.DateTimeFormat('sv-SE', {
  timeZone: 'Europe/Moscow',
  year: 'numeric',
  month: '2-digit',
  day: '2-digit',
});
const overdueMenu = ref<HTMLDetailsElement | null>(null);
const overdueCount = computed(() => calendarTasks.overdueTasks.length);
const overdueLinks = computed(() => calendarTasks.overdueTasks.map((task) => ({
  ...task,
  deadline: formatDate(task.date),
  to: { path: '/calendar', query: { date: task.date, event: task.id } },
})));
const personalForm = ref<PersonalCalendarForm>();
const scopes = ref<CalendarScope[]>([]);
const activeScope = ref<CalendarScopeId>();
const completionFilter = ref<CompletionFilter>('pending');
const defaultScope = computed(() => scopes.value.find(({ id }) => id === 'all')?.id ?? scopes.value[0]?.id);
const filtered = computed(() => activeScope.value !== defaultScope.value || completionFilter.value !== 'pending');
const scopeError = ref('');
const scopesLoading = ref(false);
const canAssign = ref(false);
const employees = ref<CalendarEmployee[]>([]);
const employeesLoading = ref(false);
const employeesError = ref('');
const statusColor = computed(() => selected.value?.status === 'submitted-late' ? 'orange' : 'green');
const overdueAlertTitle = computed(() =>
  selected.value?.responsible ? 'Ваше поручение ещё не выполнено!' : 'Задача не выполнена в срок!',
);
const assignmentDetails = computed(() => {
  const item = selected.value;

  if (!item) return '';

  const [date, time] = formatDateTime(item.createdAt, 'Europe/Moscow').split(' ');
  const createdAt = time ? date + ' в ' + time.slice(0, 5) : '';

  if (item.createdByName) return ['Задачу поставил', item.createdByName, createdAt].filter(Boolean).join(' ');

  return createdAt ? 'Задача поставлена ' + createdAt : '';
});
const error = ref('');
const actionError = ref('');
const saving = ref(false);
const dueLabel = computed(() =>
  selected.value ? formatDate(selected.value.start) : '',
);
const completionPath = computed(() => {
  const item = selected.value;

  if (item?.status !== 'pending') return;

  if (item.roleEventId && item.scope) return '/api/calendar/' + item.scope + '/events/' + item.roleEventId + '/complete';

  if (item.personalEventId && item.canComplete) return '/api/calendar/personal/events/' + item.personalEventId + '/complete';
});
const eventDateHeading = computed(() => selected.value?.personalEventId ? 'Дедлайн' : 'Срок исполнения');
const showResponsible = computed(() => canAssign.value && !personalForm.value?.id);
const personalModalTitle = computed(() => personalForm.value?.id ? 'Изменить событие' : 'Новое событие');
const completionLabel = computed(() => {
  const completion = selected.value?.completion;

  if (!completion) return '';

  const actor = completion.userName ?? 'Пользователь № ' + completion.userId;

  return actor + ' · ' + formatDateTime(completion.completedAt);
});
const legend = computed(() => {
  const scope = activeScope.value;

  if (!scope) return [];

  const visible = scope === 'all'
    ? scopes.value.flatMap(({ id }) => id === 'all' ? [] : calendarCategories[id])
    : calendarCategories[scope];

  return visible
    .filter((key) => key !== 'meter-reading' || settings.meterReadingsEnabled)
    .map((key) => ({ key, ...categories[key] }));
});
let controller: AbortController | undefined;
let scopeController: AbortController | undefined;
let employeesController: AbortController | undefined;

async function loadScopes() {
  if (scopesLoading.value) return;

  const current = new AbortController();

  scopeController = current;
  scopesLoading.value = true;
  scopeError.value = '';

  try {
    const response = await api<CalendarScopes>('/api/calendar/scopes', { signal: current.signal });

    if (current.signal.aborted) return;

    scopes.value = response.items;
    canAssign.value = response.canAssign;
    activeScope.value = defaultScope.value;
  } catch (e) {
    if (!current.signal.aborted) scopeError.value = errorText(e);
  } finally {
    if (!current.signal.aborted) scopesLoading.value = false;
  }
}

function isOverdue(item: CalendarEvent, today = moscowCalendarDate.format(new Date())): boolean {
  return item.start.slice(0, 10) < today && !isCalendarEventCompleted(item.status);
}

async function events(info: EventSourceFuncInfo): Promise<EventInput[]> {
  controller?.abort();
  const scope = activeScope.value;

  if (!scope) return [];

  const current = new AbortController();

  controller = current;
  error.value = '';

  try {
    const query = new URLSearchParams({
      start: info.startStr.slice(0, 10),
      end: info.endStr.slice(0, 10),
    });
    const { items } = await api<ContractCalendar>(
      '/api/calendar/' + scope + '/events?' + query,
      { signal: current.signal },
    );

    if (current.signal.aborted || scope !== activeScope.value) return [];

    const date = linkedDate.value;

    if (requestedEventId && date && info.startStr.slice(0, 10) <= date && date < info.endStr.slice(0, 10)) {
      selected.value = items.find((item) => item.id === requestedEventId && item.start === date);
      requestedEventId = undefined;

      if (!selected.value) error.value = 'Задача не найдена или недоступна.';
    }

    if (selected.value && !saving.value) {
      const updated = items.find((item) => item.id === selected.value?.id);

      if (updated) selected.value = updated;
    }

    const visibleItems = completionFilter.value === 'all'
      ? items
      : items.filter(({ status }) => isCalendarEventCompleted(status) === (completionFilter.value === 'completed'));
    const eventsPerDay = new Map<string, number>();

    for (const item of visibleItems) {
      eventsPerDay.set(item.start, (eventsPerDay.get(item.start) ?? 0) + 1);
    }

    const today = moscowCalendarDate.format(new Date());

    return visibleItems.map((item) => {
      const label = item.calendarLabel ?? { text: item.summary ?? item.title };
      const color = item.personalEventId && item.color ? entityColor(item.color) : categories[item.category].color;

      const overdue = isOverdue(item, today);

      return {
        id: item.id,
        title: [label.text, label.communication, label.objectName].filter(Boolean).join(' '),
        start: item.start,
        allDay: item.allDay,
        className: overdue ? 'calendar-event-overdue' : undefined,
        color,
        contrastColor: colorStyle(color).color,
        extendedProps: {
          item,
          label,
          spacious: eventsPerDay.get(item.start) === 1,
          overdue,
        },
      };
    });
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);

    return [];
  }
}

function openLinkedTask(date: string, id: string) {
  requestedEventId = id;
  actionError.value = '';
  resetFilters();
  calendar.value?.getApi().gotoDate(date);
  retry();
}

function closeOverdueMenu(restoreFocus = false) {
  const menu = overdueMenu.value;

  if (!menu?.open) return;

  menu.open = false;

  if (restoreFocus) menu.querySelector('summary')?.focus();
}

function leaveOverdueMenu(event: FocusEvent) {
  if (!(event.relatedTarget instanceof Node) || !overdueMenu.value?.contains(event.relatedTarget)) {
    closeOverdueMenu();
  }
}

function selectOverdueTask(event: MouseEvent, task: OverdueCalendarTask) {
  if (event.button !== 0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;

  closeOverdueMenu(true);

  if (linkedDate.value === task.date && linkedEventId.value === task.id) {
    openLinkedTask(task.date, task.id);
  }
}

function retry() {
  calendar.value?.getApi().refetchEvents();
}

function resetFilters() {
  activeScope.value = defaultScope.value;
  completionFilter.value = 'pending';
}

function retryLoad() {
  if (scopeError.value) void loadScopes();
  else retry();
}

function eventCategoryLabel(item: CalendarEvent): string {
  return item.responsible ? 'Поручение' : categories[item.category].label;
}

function eventTitle(item: CalendarEvent, title: string): string {
  return [eventCategoryLabel(item), title, statusLabel(item)]
    .filter(Boolean)
    .join(' · ');
}

function statusLabel(item: CalendarEvent): string {
  return item.status ? statuses[item.status] : '';
}

async function complete() {
  const path = completionPath.value;

  if (!path || saving.value) return;

  saving.value = true;
  actionError.value = '';

  try {
    await api<CalendarEvent>(path, { method: 'PUT' });
    selected.value = undefined;
    browserEvents.emit('calendar-events-changed');
    retry();
  } catch (e) {
    actionError.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

async function loadEmployees() {
  if (!canAssign.value || employeesLoading.value) return;

  const current = new AbortController();

  employeesController = current;
  employeesLoading.value = true;
  employeesError.value = '';

  try {
    const response = await api<CalendarEmployees>('/api/calendar/employees', { signal: current.signal });

    if (!current.signal.aborted) employees.value = response.items;
  } catch (e) {
    if (!current.signal.aborted) employeesError.value = errorText(e);
  } finally {
    if (!current.signal.aborted) employeesLoading.value = false;
  }
}

function openPersonal(item?: CalendarEvent, date?: string) {
  if (saving.value) return;

  const initialDate = calendar.value?.getApi().getDate() ?? new Date();

  selected.value = undefined;
  actionError.value = '';
  personalForm.value = {
    id: item?.personalEventId,
    title: item?.title ?? '',
    date: item?.start ?? date ?? initialDate.toLocaleDateString('sv-SE'),
    description: item?.description ?? '',
    color: item?.color ?? null,
    responsibleId: null,
  };

  if (!item && canAssign.value) void loadEmployees();
}

async function savePersonal() {
  const form = personalForm.value;

  if (!form || saving.value) return;

  saving.value = true;
  actionError.value = '';

  try {
    const path = '/api/calendar/personal/events';

    await api<CalendarEvent>(form.id ? path + '/' + form.id : path, {
      method: form.id ? 'PUT' : 'POST',
      body: JSON.stringify({
        title: form.title,
        description: form.description,
        date: form.date,
        color: form.color ?? '',
        responsibleId: form.responsibleId,
      }),
    });
    personalForm.value = undefined;
    browserEvents.emit('calendar-events-changed');

    if (activeScope.value === 'personal' || activeScope.value === 'all') retry();
    else activeScope.value = 'all';
  } catch (e) {
    actionError.value = errorText(e);
  } finally {
    saving.value = false;
  }
}

// The hash router can open a different task while FullCalendar stays mounted.
watch([linkedDate, linkedEventId], ([date, id]) => {
  if (date && id) openLinkedTask(date, id);
  else requestedEventId = undefined;
});

watch([activeScope, completionFilter], ([scope], [previousScope]) => {
  if (scope !== previousScope) {
    selected.value = undefined;
    personalForm.value = undefined;
    calendar.value?.getApi().removeAllEvents();
  }

  retry();
});
watch(() => settings.meterReadingsEnabled, retry);
onMounted(() => {
  void loadScopes();
  browserEvents.on('browser-focus', retry);
});
onBeforeUnmount(() => {
  browserEvents.off('browser-focus', retry);
  controller?.abort();
  scopeController?.abort();
  employeesController?.abort();
});

const calendarDateFormat: CalendarOptions['popoverFormat'] = ({ date }) =>
  formatDate(date.marker.toISOString());
const calendarOptions: CalendarOptions = {
  plugins: [themePlugin, dayGridPlugin, listPlugin, interactionPlugin],
  locale: ruLocale,
  initialView: 'dayGridMonth',
  initialDate: linkedDate.value,
  height: 'auto',
  headerToolbar: {
    left: 'prev,next today',
    center: 'title',
    right: 'dayGridMonth,listMonth',
  },
  listText: 'Список',
  listDayAltFormat: calendarDateFormat,
  popoverFormat: calendarDateFormat,
  noEventsText: 'Событий пока нет',
  dayMaxEvents: 3,
  eventDisplay: 'block',
  eventInteractive: true,
  toolbarClass: 'calendar-toolbar',
  viewClass: ({ view }) => 'calendar-view-' + view.type,
  moreLinkClass: 'calendar-more',
  dayCellClass: 'calendar-day-cell',
  dateClick({ allDay, dateStr }) {
    if (allDay) openPersonal(undefined, dateStr);
  },
  eventClass: ({ event, view }) =>
    view.type === 'dayGridMonth' && event.extendedProps.spacious
      ? 'calendar-event calendar-event-spacious'
      : 'calendar-event',
  eventClick({ event }) {
    actionError.value = '';
    selected.value = event.extendedProps.item;
  },
  events,
};
</script>

<template>
  <div class="page-heading">
    <h1>
      Календарь
    </h1>
  </div>
  <div
    v-if="overdueCount"
    class="alert alert-danger"
    role="status"
  >
    <IconAlertCircle
      class="alert-icon"
      aria-hidden="true"
    />
    <div class="alert-heading mb-0">
      У вас {{ overdueCount }} неисполненных задач за прошлые месяцы!
    </div>
  </div>
  <ReportNotice
    v-if="scopeError || error"
    :message="scopeError || error"
    action-label="Повторить"
    action-title="Повторить загрузку событий календаря"
    @action="retryLoad"
  />
  <p
    v-if="scopesLoading"
    role="status"
  >
    Загрузка…
  </p>
  <section
    v-if="activeScope"
    class="card calendar-surface"
  >
    <ul
      v-if="legend.length"
      class="list-unstyled d-flex flex-wrap align-items-center gap-2 column-gap-sm-3 mb-3 calendar-legend"
      aria-label="Группы событий"
    >
      <li
        v-for="group in legend"
        :key="group.key"
        class="legend"
        :style="{ '--tblr-legend-color': group.color, '--tblr-legend-gap': '0.4rem' }"
      >
        <span
          class="legend-dot"
          style="--tblr-legend-size: 0.75rem"
          aria-hidden="true"
        >
        </span>
        {{ group.label }}
      </li>
    </ul>
    <div class="mb-3">
      <DataTableFilters
        :reset="filtered && !saving"
        @reset="resetFilters"
      >
        <div>
          <label
            for="calendar-scope"
            class="form-label"
          >
            Календарь
          </label>
          <select
            id="calendar-scope"
            v-model="activeScope"
            class="form-select"
            :disabled="saving"
          >
            <option
              v-for="scope in scopes"
              :key="scope.id"
              :value="scope.id"
            >
              {{ scope.label }}
            </option>
          </select>
        </div>
        <div>
          <label
            for="calendar-completion"
            class="form-label"
          >
            Показывать выполненные
          </label>
          <select
            id="calendar-completion"
            v-model="completionFilter"
            class="form-select"
            :disabled="saving"
          >
            <option value="all">
              Все
            </option>
            <option value="completed">
              Только выполненные
            </option>
            <option value="pending">
              Только невыполненные
            </option>
          </select>
        </div>
        <template #actions>
          <button
            type="button"
            class="btn btn-primary"
            aria-label="Добавить событие"
            @click="openPersonal()"
          >
            <IconPlus
              :size="16"
              aria-hidden="true"
            />
            Событие
          </button>
          <details
            v-if="overdueCount"
            ref="overdueMenu"
            class="dropdown"
            @focusout="leaveOverdueMenu"
            @keydown.esc.stop.prevent="closeOverdueMenu(true)"
          >
            <summary class="btn btn-danger dropdown-toggle calendar-overdue-toggle">
              Просроченные
            </summary>
            <div
              class="dropdown-menu dropdown-menu-end show calendar-overdue-menu"
              data-bs-popper="static"
            >
              <RouterLink
                v-for="task in overdueLinks"
                :key="task.id"
                :to="task.to"
                class="dropdown-item d-block"
                @click="selectOverdueTask($event, task)"
              >
                <span class="d-block">
                  {{ task.title }}
                </span>
                <span class="d-block small text-secondary">
                  {{ task.deadline }}
                </span>
              </RouterLink>
            </div>
          </details>
          <button
            v-else
            type="button"
            class="btn btn-danger dropdown-toggle"
            disabled
          >
            Просроченные
          </button>
        </template>
      </DataTableFilters>
    </div>
    <FullCalendar
      ref="calendar"
      :options="calendarOptions"
    >
      <template #eventContent="{ event }">
        <span
          class="calendar-event-content"
          :title="eventTitle(event.extendedProps.item, event.title)"
        >
          <span class="visually-hidden">
            {{ eventCategoryLabel(event.extendedProps.item) }}.
            <template v-if="event.extendedProps.overdue">
              Просрочено.
            </template>
          </span>
          <span class="calendar-event-title">
            <template v-if="event.extendedProps.label.communication">
              {{ event.extendedProps.label.text }}{{ ' ' }}<em>
                {{ event.extendedProps.label.communication }}
              </em><template v-if="event.extendedProps.label.objectName">
                {{ ' ' }}{{ event.extendedProps.label.objectName }}
              </template>
            </template>
            <template v-else>
              {{ event.title }}
            </template>
          </span>
          <IconCheck
            v-if="statusLabel(event.extendedProps.item)"
            class="calendar-event-check"
            :size="14"
            aria-hidden="true"
          />
          <span class="visually-hidden">
            {{ statusLabel(event.extendedProps.item) }}
          </span>
        </span>
      </template>
    </FullCalendar>
  </section>
  <FormModal
    v-if="selected"
    :title="eventCategoryLabel(selected)"
    :busy="saving"
    @close="selected = undefined"
  >
    <div class="modal-body">
      <div
        v-if="isOverdue(selected)"
        class="alert alert-danger"
        role="status"
      >
        <IconAlertCircle
          class="alert-icon"
          aria-hidden="true"
        />
        <div
          class="alert-heading"
          :class="{ 'mb-0': !assignmentDetails }"
        >
          {{ overdueAlertTitle }}
        </div>
        <div
          v-if="assignmentDetails"
          class="alert-description"
        >
          {{ assignmentDetails }}
        </div>
      </div>
      <div
        v-else-if="statusLabel(selected)"
        class="d-flex flex-wrap align-items-center gap-2 mb-3"
      >
        <Badge :color="statusColor">
          {{ statusLabel(selected) }}
        </Badge>
        <span
          v-if="completionLabel"
          class="text-secondary"
        >
          {{ completionLabel }}
        </span>
      </div>
      <p class="h3 mb-2">
        {{ selected.summary ?? selected.title }}
      </p>
      <p
        v-if="selected.description && selected.description !== selected.summary"
        class="notification-message mb-3"
      >
        {{ selected.description }}
      </p>
      <p class="text-secondary mb-3">
        {{ eventDateHeading }}
        <time
          class="text-body fw-semibold ms-1"
          :datetime="selected.start"
        >
          {{ dueLabel }}
        </time>
      </p>
      <p
        v-if="selected.responsible"
        class="text-secondary mb-3"
      >
        Ответственный
        <span class="text-body fw-semibold ms-1">
          {{ selected.responsible.name }}
        </span>
      </p>
      <div
        v-if="selected.links.length"
        class="d-flex flex-wrap gap-2"
      >
        <EntityPreviewBadge
          v-for="link in selected.links"
          :key="link.path"
          :to="link.path"
          wrap
        >
          {{ link.label }}
        </EntityPreviewBadge>
      </div>
      <ReportNotice
        v-if="actionError"
        :message="actionError"
      />
    </div>
    <div class="modal-footer justify-content-between">
      <button
        v-if="completionPath"
        type="button"
        class="btn btn-primary me-auto"
        :disabled="saving"
        @click="complete"
      >
        <IconCheck :size="16" />
        Отметить выполненным
      </button>
      <button
        v-if="selected.personalEventId && selected.canEdit"
        type="button"
        class="btn btn-primary me-auto"
        @click="openPersonal(selected)"
      >
        Изменить
      </button>
      <button
        type="button"
        class="btn ms-auto"
        :disabled="saving"
        @click="selected = undefined"
      >
        Закрыть
      </button>
    </div>
  </FormModal>
  <FormModal
    v-if="personalForm"
    :title="personalModalTitle"
    :busy="saving"
    compact
    @close="personalForm = undefined"
  >
    <form @submit.prevent="savePersonal">
      <div class="modal-body">
        <ReportNotice
          v-if="actionError"
          :message="actionError"
        />
        <label
          for="personal-event-title"
          class="form-label"
        >
          Событие
        </label>
        <input
          id="personal-event-title"
          v-model.trim="personalForm.title"
          class="form-control mb-3"
          required
          maxlength="255"
          :disabled="saving"
        />
        <label
          for="personal-event-description"
          class="form-label"
        >
          Описание
        </label>
        <textarea
          id="personal-event-description"
          v-model="personalForm.description"
          class="form-control mb-3"
          rows="3"
          :disabled="saving"
        >
</textarea>
        <label
          for="personal-event-date"
          class="form-label"
        >
          Дедлайн
        </label>
        <input
          id="personal-event-date"
          v-model="personalForm.date"
          type="date"
          class="form-control mb-3"
          required
          :disabled="saving"
        />
        <ColorInput
          id="personal-event-color"
          v-model="personalForm.color"
          label="Цвет"
          :default-color="categories.personal.color"
          :disabled="saving"
        />
        <div
          v-if="showResponsible"
          class="mt-3"
        >
          <label
            for="personal-event-responsible"
            class="form-label"
          >
            Ответственный
          </label>
          <select
            id="personal-event-responsible"
            v-model="personalForm.responsibleId"
            class="form-select"
            :disabled="saving || employeesLoading"
          >
            <option :value="null">
              Я
            </option>
            <option
              v-for="employee in employees"
              :key="employee.id"
              :value="employee.id"
            >
              {{ employee.name }}
            </option>
          </select>
          <ReportNotice
            v-if="employeesError"
            :message="employeesError"
            action-label="Повторить"
            @action="loadEmployees"
          />
        </div>
      </div>
      <div class="modal-footer justify-content-between">
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="saving"
        >
          Сохранить
        </button>
        <button
          type="button"
          class="btn"
          :disabled="saving"
          @click="personalForm = undefined"
        >
          Закрыть
        </button>
      </div>
    </form>
  </FormModal>
</template>

<style scoped>
.calendar-surface :deep(.data-table-filter-actions) {
  flex-wrap: wrap;
  block-size: auto;
}

.calendar-overdue-toggle {
  min-block-size: var(--table-filter-height);
}

.calendar-overdue-toggle::-webkit-details-marker {
  display: none;
}

.calendar-overdue-menu {
  inline-size: min(22rem, calc(100vw - 3rem));
  max-block-size: min(20rem, 45vh);
  overflow-y: auto;
}

.calendar-overdue-menu .dropdown-item {
  white-space: normal;
  overflow-wrap: anywhere;
}

.calendar-legend {
  font-size: 0.875rem;
}

.calendar-surface :deep(.calendar-toolbar) {
  flex-wrap: wrap;
  gap: 0.75rem;
}

.calendar-surface :deep(.calendar-day-cell),
.calendar-surface :deep(.calendar-event) {
  cursor: pointer;
}

.calendar-event-content {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.25rem;
  min-width: 0;
  padding: 0.25rem;
  white-space: normal;
}

.calendar-surface :deep(.calendar-event-overdue) {
  border: 3px solid var(--tblr-danger);
}

.calendar-event-title {
  min-width: 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.calendar-event-check {
  flex-shrink: 0;
}

.calendar-event-spacious .calendar-event-content {
  padding-block: 0.5rem;
}

@media (min-width: 768px) {
  .calendar-event-content {
    padding-inline: 0.5rem;
  }

  .calendar-surface :deep(.calendar-event-spacious) {
    margin-inline: 0.25rem;
  }
}
</style>
