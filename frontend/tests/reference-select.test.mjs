import assert from 'node:assert/strict';
import test from 'node:test';
import { referenceCreationKind } from '../src/use/referenceSelect.ts';

test('the contractor catalogue and its supplier alias use the same creation form', () => {
  assert.equal(referenceCreationKind('/api/contractors'), 'contractors');
  assert.equal(referenceCreationKind('/api/contractors?query=ИФНС'), 'contractors');
  assert.equal(referenceCreationKind('/api/unity-providers'), 'contractors');
  assert.equal(referenceCreationKind('/api/objects/1/unity-providers'), 'object-provider');
});
