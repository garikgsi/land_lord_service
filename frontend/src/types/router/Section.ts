import type { Component } from 'vue';

export interface Section {
  path: string;
  title: string;
  icon: Component;
  hiddenFromNavigation?: boolean;
  admin?: boolean;
  notificationSettings?: boolean;
  group?: 'catalogues' | 'settings';
}
