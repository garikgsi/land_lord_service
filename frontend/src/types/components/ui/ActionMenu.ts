import type { Component } from 'vue';

export interface ActionMenuItem<T extends string> {
  value: T;
  label: string;
  description?: string;
  icon?: Component;
  iconColor?: 'primary' | 'success' | 'danger' | 'secondary' | 'orange';
  disabled?: boolean;
}

export interface ActionMenuProps<T extends string> {
  label: string;
  title?: string;
  variant?: 'primary' | 'secondary' | 'info' | 'outline-secondary' | 'ghost-secondary';
  items: readonly ActionMenuItem<T>[];
  disabled?: boolean;
  floating?: boolean;
  anchorBelow?: boolean;
  iconOnly?: boolean;
}
