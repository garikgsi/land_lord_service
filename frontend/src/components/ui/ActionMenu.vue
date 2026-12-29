<script setup lang="ts" generic="T extends string">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { CSSProperties } from 'vue';
import { IconDotsVertical } from '@tabler/icons-vue';
import type { ActionMenuProps } from '../../types/components/ui/ActionMenu';

const props = defineProps<ActionMenuProps<T>>();
const emit = defineEmits<{ select: [action: T] }>();
const root = ref<HTMLElement | null>(null);
const trigger = ref<HTMLButtonElement | null>(null);
const open = ref(false);
const menu = ref<HTMLElement | null>(null);
const menuStyle = ref<CSSProperties>();
const menuTarget = ref<HTMLElement | string>('body');
const triggerClass = computed(() => [props.variant && 'btn-' + props.variant, props.iconOnly ? 'btn-icon' : 'dropdown-toggle']);
const menuItems = computed(() =>
  props.items.map((item) => ({
    ...item,
    iconClass: [item.iconColor && 'text-' + item.iconColor, item.disabled && 'opacity-50'],
  })),
);
const enabledMenuItem = '[role="menuitem"]:not(:disabled)';
const inactive = computed(() => props.disabled || !props.items.some((item) => !item.disabled));

watch(inactive, (value) => {
  if (value) open.value = false;
});

function floatingPosition(anchor: DOMRect, bounds: DOMRect): CSSProperties {
  const edge = 8;
  const base = { position: 'fixed', bottom: 'auto', zIndex: 1080 } as const;

  if (props.anchorBelow) {
    const width = Math.max(0, anchor.right - edge);
    const height = Math.max(0, document.documentElement.clientHeight - anchor.bottom);

    return {
      ...base,
      top: anchor.bottom + 'px',
      left: 'auto',
      right: document.documentElement.clientWidth - anchor.right + 'px',
      margin: 0,
      minWidth: `min(var(--tblr-dropdown-min-width), ${width}px)`,
      maxWidth: width + 'px',
      maxHeight: height + 'px',
      overflow: 'auto',
    };
  }

  const gap = 4;
  const top =
    anchor.bottom + bounds.height + gap <= window.innerHeight
      ? anchor.bottom + gap
      : Math.max(edge, anchor.top - bounds.height - gap);

  return {
    ...base,
    top: top + 'px',
    left: Math.max(edge, Math.min(anchor.right - bounds.width, window.innerWidth - bounds.width - edge)) + 'px',
    right: 'auto',
  };
}

async function toggle() {
  if (inactive.value) return;

  open.value = !open.value;

  if (open.value) {
    if (props.floating) menuTarget.value = root.value?.closest('dialog') ?? 'body';

    await nextTick();

    if (props.floating && trigger.value && menu.value) {
      menuStyle.value = floatingPosition(
        trigger.value.getBoundingClientRect(),
        menu.value.getBoundingClientRect(),
      );

      await nextTick();
    }

    menu.value?.querySelector<HTMLButtonElement>(enabledMenuItem)?.focus({ preventScroll: true });
  }
}

function closeOutside(event: PointerEvent) {
  if (
    event.target instanceof Node &&
    !root.value?.contains(event.target) &&
    !menu.value?.contains(event.target)
  )
    open.value = false;
}

function select(value: T) {
  const item = props.items.find((candidate) => candidate.value === value);

  if (inactive.value || !item || item.disabled) return;

  open.value = false;
  trigger.value?.focus();
  emit('select', value);
}

function keydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault();
    open.value = false;
    trigger.value?.focus();

    return;
  }

  if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;

  event.preventDefault();

  if (!open.value) {
    void toggle();

    return;
  }

  const items = [...(menu.value?.querySelectorAll<HTMLButtonElement>(enabledMenuItem) ?? [])];

  if (!items.length) return;

  const current = items.indexOf(document.activeElement as HTMLButtonElement);
  const index =
    event.key === 'Home'
      ? 0
      : event.key === 'End'
        ? items.length - 1
        : (current + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;

  items[index]?.focus();
}

function closeOnMove(event: Event) {
  if (props.floating && !(event.target instanceof Node && menu.value?.contains(event.target)))
    open.value = false;
}

onMounted(() => {
  if (typeof window === 'undefined') return;

  document.addEventListener('pointerdown', closeOutside);
  window.addEventListener('scroll', closeOnMove, true);
  window.addEventListener('resize', closeOnMove);
});
onBeforeUnmount(() => {
  if (typeof window === 'undefined') return;

  document.removeEventListener('pointerdown', closeOutside);
  window.removeEventListener('scroll', closeOnMove, true);
  window.removeEventListener('resize', closeOnMove);
});
</script>

<template>
  <div
    ref="root"
    class="dropdown"
    @keydown="keydown"
  >
    <button
      ref="trigger"
      type="button"
      class="btn"
      :class="triggerClass"
      :title="title ?? label"
      :aria-label="label"
      :disabled="inactive"
      :aria-expanded="open"
      aria-haspopup="menu"
      @click="toggle"
    >
      <template v-if="iconOnly">
        <slot name="icon">
          <IconDotsVertical
            :size="28"
            :stroke-width="2.5"
            aria-hidden="true"
          />
        </slot>
      </template>
      <slot
        v-else
        name="trigger"
      >
        {{ label }}
      </slot>
    </button>
    <Teleport
      v-if="open"
      :to="menuTarget"
      :disabled="!floating"
    >
      <div
        ref="menu"
        class="dropdown-menu dropdown-menu-end show"
        :class="{ 'dropdown-menu-anchored': anchorBelow }"
        :style="menuStyle"
        role="menu"
        :aria-label="label"
        @keydown.stop="keydown"
      >
        <button
          v-for="item in menuItems"
          :key="item.value"
          type="button"
          class="dropdown-item"
          role="menuitem"
          :disabled="item.disabled"
          :title="item.description ?? item.label"
          @click="select(item.value)"
        >
          <component
            :is="item.icon"
            v-if="item.icon"
            class="dropdown-item-icon"
            :class="item.iconClass"
            aria-hidden="true"
          />
          <span>
            {{ item.label }}
            <span
              v-if="item.description"
              class="d-block small"
            >
              {{ item.description }}
            </span>
          </span>
        </button>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.dropdown-menu-anchored .dropdown-item {
  white-space: normal;
  overflow-wrap: anywhere;
}

.btn-icon {
  min-block-size: 3rem;
}
</style>
