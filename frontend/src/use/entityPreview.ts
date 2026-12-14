const entityPaths = {
  '/contracts': 'rental',
  '/unity-provider-contracts': 'utility',
  '/objects': 'object',
  '/spaces': 'space',
  '/meters': 'meter',
  '/renters': 'renter',
  '/objects/land-lords': 'landLord',
  '/catalogues/unity-providers': 'unityProvider',
} as const;

type EntityPreviewKind = typeof entityPaths[keyof typeof entityPaths];

export interface EntityPreviewTarget {
  kind: EntityPreviewKind;
  id: number;
}

export function entityPreviewTarget(path: string): EntityPreviewTarget | undefined {
  const match = /^(.+)\/([1-9]\d*)\/?$/.exec(path);

  if (!match || !Object.hasOwn(entityPaths, match[1])) return undefined;

  const id = Number(match[2]);

  if (!Number.isSafeInteger(id)) return undefined;

  return { kind: entityPaths[match[1] as keyof typeof entityPaths], id };
}
