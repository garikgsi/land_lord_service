import type { Component } from 'vue';

export interface DashboardCardHeadingProps {
  icon: Component;
  title: string;
  iconColor?: 'green' | 'red' | 'secondary';
}
