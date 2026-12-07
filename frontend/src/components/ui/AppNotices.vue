<script setup lang="ts">
import { onMounted, onScopeDispose, ref, shallowRef, watch } from 'vue';
import {
  IconAlertCircle,
  IconAlertTriangle,
  IconCircleCheck,
  IconInfoCircle,
} from '@tabler/icons-vue';
import useEvent from '../../use/event';
import type { ActiveNotice, Notice } from '../../types/use/Notice';

const duration = 5000;
const events = useEvent();
const notices = shallowRef<ActiveNotice[]>([]);
const target = shallowRef<HTMLElement>(document.body);
const region = ref<HTMLElement | null>(null);
const timers = new Map<number, number>();
const icons = {
  success: IconCircleCheck,
  info: IconInfoCircle,
  warning: IconAlertTriangle,
  danger: IconAlertCircle,
};
const liveRoles = {
  success: 'status',
  info: 'status',
  warning: 'status',
  danger: 'alert',
} as const;
let sequence = 0;

function dismiss(id: number) {
  window.clearTimeout(timers.get(id));
  timers.delete(id);
  notices.value = notices.value.filter((notice) => notice.id !== id);
}

function show(notice: Notice) {
  const id = ++sequence;

  notices.value = [{ ...notice, id }, ...notices.value];

  if (notice.tone !== 'danger') {
    timers.set(id, window.setTimeout(() => dismiss(id), duration));
  }
}

function selectTarget() {
  target.value =
    Array.from(document.querySelectorAll<HTMLDialogElement>('dialog:modal')).at(-1) ??
    document.body;
}

// Native modal dialogs block interaction with elements outside the dialog.
const observer = new MutationObserver(selectTarget);

onMounted(() => {
  observer.observe(document.body, {
    attributeFilter: ['open'],
    subtree: true,
  });
  selectTarget();
});

// Reopen the popover after it moves into or out of the active dialog.
watch(
  [target, notices],
  () => {
    const element = region.value;

    if (!element?.showPopover) return;

    const opened = element.matches(':popover-open');

    if (notices.value.length && !opened) element.showPopover();

    if (!notices.value.length && opened) element.hidePopover();
  },
  { flush: 'post' },
);

events.on('notice', show);
onScopeDispose(() => {
  events.off('notice', show);
  observer.disconnect();
  timers.forEach((timer) => window.clearTimeout(timer));
});
</script>

<template>
  <Teleport :to="target">
    <div
      ref="region"
      v-show="notices.length"
      class="app-notices"
      popover="manual"
      :style="{ '--notice-duration': duration + 'ms' }"
      @click.stop
    >
      <article
        v-for="notice in notices"
        :key="notice.id"
        class="alert app-notice"
        :class="'alert-' + notice.tone"
      >
        <div class="d-flex align-items-start gap-2">
          <component
            :is="icons[notice.tone]"
            class="app-notice-icon"
            :size="22"
            aria-hidden="true"
          />
          <div
            class="flex-grow-1 text-body text-break"
            :role="liveRoles[notice.tone]"
          >
            {{ notice.text }}
          </div>
          <button
            v-if="notice.action?.available.value"
            type="button"
            class="btn btn-sm alert-action"
            :title="notice.action.title"
            @click="notice.action.run()"
          >
            {{ notice.action.label }}
          </button>
          <button
            type="button"
            class="btn-close"
            aria-label="Закрыть уведомление"
            title="Закрыть уведомление"
            @click="dismiss(notice.id)"
          >
          </button>
        </div>
        <div
          v-if="notice.tone !== 'danger'"
          class="progress progress-sm app-notice-progress"
          aria-hidden="true"
        >
          <div
            class="progress-bar"
            :class="'bg-' + notice.tone"
          >
          </div>
        </div>
      </article>
    </div>
  </Teleport>
</template>

<style scoped>
.app-notices {
  position: fixed;
  z-index: 1200;
  inset: calc(env(safe-area-inset-top) + 0.75rem) calc(env(safe-area-inset-right) + 0.75rem) auto auto;
  width: min(38rem, calc(100% - env(safe-area-inset-left) - env(safe-area-inset-right) - 1.5rem));
  max-height: calc(100dvh - env(safe-area-inset-top) - env(safe-area-inset-bottom) - 1.5rem);
  margin: 0;
  padding: 0;
  overflow: auto;
  border: 0;
  background: transparent;
  color: inherit;
  pointer-events: none;
}

.app-notice {
  margin: 0 0 0.5rem;
  padding: 0.875rem 1rem;
  overflow: hidden;
  box-shadow: var(--tblr-box-shadow);
  pointer-events: auto;
}

.app-notice-icon,
.app-notice .btn-close {
  flex: none;
}

.app-notice-icon {
  color: var(--tblr-alert-variant-color);
}

.app-notice-progress {
  position: absolute;
  inset: auto 0 0;
  border-radius: 0;
}

.app-notice-progress .progress-bar {
  width: 100%;
  transform-origin: left;
  animation: notice-progress var(--notice-duration) linear both;
}

@keyframes notice-progress {
  from {
    transform: scaleX(0);
  }

  to {
    transform: scaleX(1);
  }
}
</style>
