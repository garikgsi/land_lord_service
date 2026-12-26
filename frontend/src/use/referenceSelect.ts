import type { ReferenceCreationKind } from '../types/components/ui/ReferenceSelect';

export function referenceCreationKind(endpoint: string): ReferenceCreationKind | null {
  const path = endpoint.split('?')[0];

  if (/^\/api\/objects\/\d+\/unity-providers$/.test(path)) return 'object-provider';

  if (path === '/api/unity-providers') return 'contractors';

  const kind = path?.replace('/api/', '');

  return [
    'meters',
    'land-lords',
    'renters',
    'unities',
    'contractors',
    'ownerships',
    'contract-types',
    'taxes',
  ].includes(kind ?? '')
    ? (kind as ReferenceCreationKind)
    : null;
}
