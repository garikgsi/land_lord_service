import type { ContractType } from '../models/ContractType';
import type { NamedRecord } from '../models/NamedRecord';
import type { NamedRegistryKind } from './NamedRegistry';

export interface NamedCatalogueFormProps {
  initial?: NamedRecord | ContractType;
  modal?: boolean;
  kind: NamedRegistryKind;
}
