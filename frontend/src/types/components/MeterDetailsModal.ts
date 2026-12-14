import type { RouteLocationRaw } from 'vue-router';

export interface MeterDetailsModalProps {
  meterId: number;
  cardTo?: RouteLocationRaw;
}
