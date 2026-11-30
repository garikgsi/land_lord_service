import type { RouteLocationRaw } from 'vue-router';

export interface DetailField {
  label: string;
  value: string;
  to?: RouteLocationRaw;
  entityColor?: string;
}

export interface DetailsGridProps {
  fields: readonly DetailField[];
}
