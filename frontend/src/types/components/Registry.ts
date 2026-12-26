export interface RegistryProps {
  kind: 'objects' | 'land-lords';
}

export interface RegistryTableRow {
  isDeleted?: boolean;
  id: number;
  name: string;
  address: string;
  square: string;
  landLord: string;
  landLordId: number | null;
  landLordColor: string;
  landLordColorLabel: string;
  path: string;
}

export type RentalObjectTab = 'main' | 'spaces' | 'utilities' | 'expenses' | 'egrn';
