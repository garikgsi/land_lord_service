import type { Colorable } from './Colorable';

export interface LandLord extends Colorable {
  isDeleted?: boolean;
  id: number;
  name: string;
}
