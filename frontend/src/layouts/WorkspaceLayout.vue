<script setup lang="ts">
import ReportNotice from '../components/ui/ReportNotice.vue';
import Badge from '../components/ui/Badge.vue';
import AndroidDownloadLink from '../components/ui/AndroidDownloadLink.vue';
import useEvent from '../use/event';
import useBrowserEvents from '../use/browserEvents';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router';
import {
  IconBooks,
  IconBell,
  IconCalendarMonth,
  IconChevronDown,
  IconBuildingEstate,
  IconHelpCircle,
  IconHome,
  IconMenu2,
  IconMoon,
  IconSearch,
  IconX,
} from '@tabler/icons-vue';
import TomSelect from 'tom-select';
import { useAuthStore } from '../store/auth';
import { useRolesStore } from '../store/roles';
import { useServiceSettingsStore } from '../store/serviceSettings';
import { useNotificationsStore } from '../store/notifications';
import { useUserPreferencesStore } from '../store/userPreferences';
import type { Theme } from '../types/models/UserPreferences';
import { useCalendarTasksStore } from '../store/calendarTasks';
import UserAvatar from '../components/UserAvatar.vue';
import { sections } from '../router';
import { workspaceHelpUrl } from '../router/workspaceHelp';
import useApi from '../use/api';

const auth = useAuthStore();
const roles = useRolesStore();
const settings = useServiceSettingsStore();
const notifications = useNotificationsStore();
const calendarTasks = useCalendarTasksStore();
const preferences = useUserPreferencesStore();
const darkTheme = ref(false);

watch(() => auth.user?.id ?? null, preferences.bindUser, { immediate: true });
watch(() => preferences.values.theme, (theme) => {
  if (theme) applyTheme(theme);
});

function applyTheme(theme: Theme) {
  darkTheme.value = theme === 'dark';
  document.documentElement.dataset.bsTheme = theme;

  try {
    localStorage.setItem('landlord-theme', theme);
  } catch {
    // Applying the saved theme does not require browser storage.
  }
}

function toggleTheme() {
  const theme = darkTheme.value ? 'light' : 'dark';

  applyTheme(theme);
  preferences.set('theme', theme);
}

const roleLoadError = ref('');
const workspaceReady = ref(false);

const { api, errorText } = useApi();

const visibleSections = computed(() =>
  sections
    .filter(
      (section) =>
        !section.hiddenFromNavigation &&
        (!section.admin || auth.isAdmin) &&
        (!section.notificationSettings || auth.canManageNotificationTypes),
    )
    .map((section) => ({
      ...section,
      active: currentSection.value?.path === section.path,
      ariaCurrent: currentSection.value?.path === section.path ? ('page' as const) : undefined,
      hasUnread: section.path === '/notifications' && notifications.unreadCount > 0,
      hasCalendarTasks: section.path === '/calendar' && calendarTasks.pendingCount > 0,
      ariaLabel: section.path === '/calendar' ? calendarTasks.accessibleLabel : undefined,
    })),
);
const route = useRoute();
const router = useRouter();
const helpUrl = computed(() => workspaceHelpUrl(route));
const showPrototypeNotice = computed(
  () =>
    !route.meta.dashboard &&
    !route.meta.notificationSettings &&
    !route.meta.admin &&
    !route.meta.rentalRegistry &&
    !route.meta.notifications &&
    !route.meta.meterRegistry &&
    !route.path.startsWith('/admin') &&
    route.path !== '/profile' &&
    route.path !== '/calendar',
);
const viewKey = computed(() =>
  route.meta.rentalRegistry || route.meta.notifications || route.meta.meterRegistry
    ? route.path
    : undefined,
);
const sidebarOpen = ref(false);
const sidebarElement = ref<HTMLElement | null>(null);
const sidebarToggle = ref<HTMLButtonElement | null>(null);
const searchElement = ref<HTMLSelectElement | null>(null);
const connection = ref<'connecting' | 'ready' | 'error'>('connecting');
const currentSection = computed(
  () =>
    sections
      .filter(
        (section) =>
          section.path === route.path ||
          (section.path !== '/' && route.path.startsWith(section.path + '/')),
      )
      .sort((left, right) => right.path.length - left.path.length)[0],
);
const primarySections = computed(() =>
  visibleSections.value.filter((section) => !section.group && !section.notificationSettings),
);
const bottomSections = computed(() =>
  visibleSections.value.filter((section) => section.notificationSettings || section.group === 'settings'),
);
const catalogueSections = computed(() =>
  visibleSections.value.filter((section) => section.group === 'catalogues'),
);
const cataloguesActive = computed(() => catalogueSections.value.some((section) => section.active));
const cataloguesOpen = ref(cataloguesActive.value);

function cataloguesToggled(event: Event) {
  cataloguesOpen.value = (event.target as HTMLDetailsElement).open;
}

const apiLinkClass = computed(() =>
  connection.value === 'ready' ? 'text-success' : 'text-danger',
);
let notificationTimer: ReturnType<typeof setInterval> | undefined;

async function refreshCalendarTasks() {
  if (!auth.user || !navigator.onLine) return;

  await calendarTasks.refresh();
}

watch(() => auth.user?.id, () => {
  calendarTasks.reset();
  void refreshCalendarTasks();
}, { immediate: true });

async function refreshWorkspace() {
  if (!auth.user || !navigator.onLine) return;

  await Promise.allSettled([settings.refresh(), notifications.refresh(), preferences.refresh(), refreshCalendarTasks()]);
}

let connectionTimer: ReturnType<typeof setInterval> | undefined;

function connectionLost() {
  connection.value = 'error';
}

const breadcrumbTitle = computed(() =>
  route.path.startsWith('/spaces/')
    ? 'Помещения'
    : route.path.startsWith('/unity-provider-contracts')
      ? 'Договоры поставщиков'
      : route.path === '/profile'
        ? 'Мой профиль'
        : (currentSection.value?.title ?? 'Страница не найдена'),
);
let searchControl: TomSelect | undefined;
const events = useEvent();
const { isDesktop } = useBrowserEvents();
const closeDesktopNavigation = (matches: boolean) => {
  if (matches) void setSidebarOpen(false);
};

async function loadRoles() {
  roleLoadError.value = '';

  try {
    await roles.load();
  } catch (error) {
    roleLoadError.value = errorText(error);
  }
}

async function signOut() {
  try {
    await auth.logout();
  } catch {
    /* Local session has already been cleared. */
  }

  await router.replace('/login');
}

async function checkConnection() {
  if (!navigator.onLine) {
    connectionLost();

    return;
  }

  try {
    const body = await api<unknown>('/api/healthz', { signal: AbortSignal.timeout(5000) }, false);

    connection.value =
      navigator.onLine &&
      typeof body === 'object' &&
      body !== null &&
      'status' in body &&
      body.status === 'ok'
        ? 'ready'
        : 'error';
  } catch {
    connection.value = 'error';
  }
}

async function setSidebarOpen(open: boolean) {
  sidebarOpen.value = open;
  document.body.classList.toggle('navigation-open', open);
  await nextTick();

  if (open) sidebarElement.value?.querySelector<HTMLAnchorElement>('nav a')?.focus();
  else if (!isDesktop()) sidebarToggle.value?.focus();
}

const removeNavigationListener = router.afterEach((to) => {
  if (
    catalogueSections.value.some(
      (section) => to.path === section.path || to.path.startsWith(section.path + '/'),
    )
  ) {
    cataloguesOpen.value = true;
  }

  void setSidebarOpen(false);
});

onMounted(() => {
  applyTheme(preferences.values.theme ?? (document.documentElement.dataset.bsTheme === 'dark' ? 'dark' : 'light'));
  events.on('desktop-layout-changed', closeDesktopNavigation);

  if (searchElement.value) {
    searchControl = new TomSelect(searchElement.value, {
      options: visibleSections.value.map((section) => ({
        value: section.path,
        text: section.title,
      })),
      placeholder: 'Найти раздел',
      maxItems: 1,
      create: false,
      onChange: (value: string | string[]) => {
        if (typeof value === 'string' && value) {
          void router.push(value);
          searchControl?.clear(true);
          searchControl?.blur();
        }
      },
    });
    searchElement.value.setAttribute('aria-hidden', 'true');
    searchControl.control_input.setAttribute('aria-label', 'Найти раздел');
  }

  events.on('browser-online', checkConnection);
  events.on('browser-offline', connectionLost);
  connectionTimer = setInterval(checkConnection, 30000);
  void checkConnection();
  void Promise.allSettled([loadRoles(), settings.refresh()]).then(() => {
    workspaceReady.value = true;
  });
  void notifications.refresh().catch(() => {});
  notificationTimer = setInterval(refreshWorkspace, 30000);
  events.on('calendar-events-changed', refreshCalendarTasks);
  events.on('browser-focus', refreshWorkspace);
  events.on('browser-online', refreshWorkspace);
  events.on('browser-online', preferences.retry);
});

onBeforeUnmount(() => {
  clearInterval(connectionTimer);
  clearInterval(notificationTimer);
  calendarTasks.reset();
  events.off('calendar-events-changed', refreshCalendarTasks);
  events.off('browser-focus', refreshWorkspace);
  events.off('browser-online', refreshWorkspace);
  events.off('browser-online', preferences.retry);
  preferences.bindUser(null);
  events.off('browser-online', checkConnection);
  events.off('browser-offline', connectionLost);
  removeNavigationListener();
  events.off('desktop-layout-changed', closeDesktopNavigation);
  searchControl?.destroy();
  document.body.classList.remove('navigation-open');
});
</script>

<template>
  <a
    class="skip-link"
    href="#main-content"
  >
    Перейти к содержимому
  </a>
  <div
    class="workspace"
    @keydown.esc="setSidebarOpen(false)"
  >
    <button
      v-if="sidebarOpen"
      class="sidebar-backdrop"
      aria-label="Закрыть меню"
      @click="setSidebarOpen(false)"
    >
    </button>
    <aside
      id="workspace-navigation"
      ref="sidebarElement"
      class="workspace-sidebar"
      :class="{ 'is-open': sidebarOpen }"
      aria-label="Навигация"
    >
      <RouterLink
        class="workspace-brand"
        to="/"
        @click="setSidebarOpen(false)"
      >
        <span class="brand-symbol">
          <IconBuildingEstate
            :size="25"
            stroke="1.7"
          />
        </span>
        <span>
          Land Lord
          <span class="brand-service">
            Service
          </span>
        </span>
      </RouterLink>
      <nav class="workspace-nav">
        <RouterLink
          v-for="section in primarySections"
          :key="section.path"
          :to="section.path"
          class="workspace-nav-link"
          :class="{ active: section.active }"
          :aria-current="section.ariaCurrent"
          :aria-label="section.ariaLabel"
        >
          <component
            :is="section.icon"
            class="workspace-nav-icon"
            stroke="1.7"
            aria-hidden="true"
          />
          <span>
            {{ section.title }}
          </span>
          <Badge
            v-if="section.hasUnread"
            class="workspace-counter ms-auto"
            color="red"
            pill
            size="small"
          >
            {{ notifications.countLabel }}
          </Badge>
          <Badge
            v-else-if="section.hasCalendarTasks"
            class="workspace-counter ms-auto"
            color="red"
            pill
            size="small"
            aria-hidden="true"
          >
            {{ calendarTasks.pendingCount }}
          </Badge>
        </RouterLink>
        <details
          class="workspace-nav-group"
          :open="cataloguesOpen"
          @toggle="cataloguesToggled"
        >
          <summary
            class="workspace-nav-link"
            :class="{ active: cataloguesActive }"
          >
            <IconBooks
              class="workspace-nav-icon"
              stroke="1.7"
              aria-hidden="true"
            />
            <span class="flex-fill">
              Справочники
            </span>
            <IconChevronDown
              class="catalogues-chevron"
              :size="16"
              aria-hidden="true"
            />
          </summary>
          <RouterLink
            v-for="section in catalogueSections"
            :key="section.path"
            :to="section.path"
            class="workspace-nav-link workspace-nav-child"
            :class="{ active: section.active }"
            :aria-current="section.ariaCurrent"
          >
            <span>
              {{ section.title }}
            </span>
          </RouterLink>
        </details>
        <RouterLink
          v-for="section in bottomSections"
          :key="section.path"
          :to="section.path"
          class="workspace-nav-link"
          :class="{ active: section.active }"
          :aria-current="section.ariaCurrent"
        >
          <component
            :is="section.icon"
            class="workspace-nav-icon"
            stroke="1.7"
            aria-hidden="true"
          />
          <span>
            {{ section.title }}
          </span>
        </RouterLink>
      </nav>
      <div
        class="sidebar-account"
        v-if="auth.user"
      >
        <RouterLink
          to="/profile"
          class="text-break"
        >
          {{ auth.user.email }}
        </RouterLink>
        <button
          class="btn w-100 mt-2"
          @click="signOut"
        >
          Выйти
        </button>
      </div>
      <div class="sidebar-footer">
        <div class="sidebar-footer-mark">
          <IconBuildingEstate
            :size="19"
            stroke="1.5"
          />
        </div>
        <div>
          Управление недвижимостью
          <small>
            Аренда и эксплуатация
          </small>
        </div>
      </div>
    </aside>

    <div
      class="workspace-body"
      :inert="sidebarOpen"
    >
      <header class="workspace-header">
        <div class="d-flex align-items-center gap-3">
          <button
            ref="sidebarToggle"
            class="btn btn-icon navigation-toggle"
            aria-label="Открыть меню"
            aria-controls="workspace-navigation"
            :aria-expanded="sidebarOpen"
            title="Открыть меню разделов"
            @click="setSidebarOpen(!sidebarOpen)"
          >
            <IconX
              v-if="sidebarOpen"
              :size="22"
            />
            <IconMenu2
              v-else
              :size="22"
            />
          </button>
          <nav
            class="header-breadcrumb"
            aria-label="Хлебные крошки"
          >
            <RouterLink
              to="/"
              class="header-breadcrumb-home"
              aria-label="Главная страница"
              title="На главную"
            >
              <IconHome
                :size="20"
                stroke="1.7"
                aria-hidden="true"
              />
            </RouterLink>
            <template v-if="!route.meta.dashboard">
              <span
                class="header-breadcrumb-separator"
                aria-hidden="true"
              >
                /
              </span>
              <template v-if="cataloguesActive">
                <span class="header-breadcrumb-group">
                  Справочники
                </span>
                <span
                  class="header-breadcrumb-group header-breadcrumb-separator"
                  aria-hidden="true"
                >
                  /
                </span>
              </template>
              <strong aria-current="page">
                {{ breadcrumbTitle }}
              </strong>
            </template>
          </nav>
        </div>
        <div class="d-flex align-items-center gap-3">
          <a
            :href="helpUrl"
            class="btn btn-icon flex-shrink-0 workspace-help"
            target="_blank"
            rel="noopener"
            aria-label="Справка по текущему разделу (в новой вкладке)"
            title="Открыть справку по текущему разделу в новой вкладке"
          >
            <IconHelpCircle
              :size="21"
              stroke="1.7"
              aria-hidden="true"
            />
          </a>
          <div class="navigation-search">
            <IconSearch
              :size="18"
              stroke="1.7"
            />
            <select
              ref="searchElement"
              aria-label="Найти раздел"
            >
              <option value="">
              </option>
            </select>
          </div>
          <RouterLink
            to="/calendar"
            class="btn btn-icon position-relative flex-shrink-0"
            :aria-label="calendarTasks.accessibleLabel"
            :title="calendarTasks.accessibleLabel"
          >
            <IconCalendarMonth
              :size="21"
              stroke="1.7"
              aria-hidden="true"
            />
            <Badge
              v-if="calendarTasks.pendingCount"
              class="workspace-counter badge-notification"
              color="red"
              pill
              size="small"
              aria-hidden="true"
            >
              {{ calendarTasks.pendingCount }}
            </Badge>
          </RouterLink>
          <RouterLink
            to="/notifications"
            class="btn btn-icon position-relative flex-shrink-0"
            :aria-label="notifications.accessibleLabel"
            title="Уведомления"
          >
            <IconBell
              :size="21"
              stroke="1.7"
            />
            <Badge
              v-if="notifications.unreadCount"
              class="workspace-counter badge-notification"
              aria-hidden="true"
              color="red"
              pill
              size="small"
            >
              {{ notifications.countLabel }}
            </Badge>
          </RouterLink>
          <RouterLink
            v-if="auth.user"
            to="/profile"
            class="profile-link"
            aria-label="Мой профиль"
            :title="auth.user.email"
          >
            <UserAvatar
              :url="auth.user.avatarUrl"
              :first-name="auth.user.firstName"
              :last-name="auth.user.lastName"
            />
          </RouterLink>
          <button
            class="btn btn-icon theme-toggle"
            aria-label="Тёмная тема"
            :aria-pressed="darkTheme"
            title="Переключить тему"
            @click="toggleTheme"
          >
            <IconMoon
              :size="21"
              stroke="1.7"
            />
          </button>
        </div>
      </header>

      <main
        id="main-content"
        class="workspace-content"
        tabindex="-1"
      >
        <ReportNotice
          v-if="connection === 'error'"
          tone="warning"
          message="Не удалось связаться с сервером."
          action-label="Повторить"
          action-title="Повторить проверку подключения"
          @action="checkConnection"
        />
        <ReportNotice
          v-if="preferences.error"
          tone="warning"
          :message="preferences.error"
          action-label="Повторить"
          action-title="Повторить синхронизацию личных настроек"
          @action="preferences.retry"
        />
        <div
          v-if="showPrototypeNotice"
          class="prototype-notice"
        >
          <Badge>
            Начальный интерфейс
          </Badge>
          <span>
            Рабочие данные пока не подключены
          </span>
        </div>
        <ReportNotice
          v-if="roleLoadError"
          :message="roleLoadError"
          action-label="Повторить загрузку ролей"
          action-title="Повторить загрузку ролей доступа"
          @action="loadRoles"
        />
        <RouterView
          v-else-if="roles.loaded && workspaceReady && preferences.ready"
          :key="viewKey"
        />
        <p
          v-else
          class="text-secondary"
          role="status"
        >
          Загрузка справочников…
        </p>
      </main>

      <footer class="workspace-footer">
        <span>
          Land Lord Service ·
          <a
            href="/help/users.html"
            target="_blank"
            rel="noopener"
          >
            Инструкция
          </a>
          ·
          <a
            :class="apiLinkClass"
            href="/server/api"
            target="_blank"
            rel="noopener"
          >
            API v0.1
          </a>
          <AndroidDownloadLink />
        </span>
      </footer>
    </div>
  </div>
</template>

<style scoped>
.workspace-counter {
  min-inline-size: 1.25rem;
  font-variant-numeric: tabular-nums;
}
</style>
