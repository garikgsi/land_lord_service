import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { parseQuery } from 'vue-router';
import { workspaceHelpUrl } from '../src/router/workspaceHelp.ts';

function help(address) {
  const [path, search = ''] = address.split('?');

  return workspaceHelpUrl({ path, query: parseQuery(search) });
}

test('workspace pages link to existing guide headings without passing record or filter data', async () => {
  const guide = await readFile(new URL('../public/help/users.html', import.meta.url), 'utf8');
  const headings = new Set([...guide.matchAll(/<h[1-6] id="([^"]+)"/g)].map((match) => match[1]));
  const cases = [
    ['/', 'workspace-dashboard'],
    ['/admin/users', 'users'],
    ['/admin/users/new', 'invitation'],
    ['/admin/users/33', 'editing'],
    ['/objects/land-lords/8', 'objects'],
    ['/objects/1?tab=spaces', 'spaces'],
    ['/objects/1?tab=expenses', 'object-property'],
    ['/objects/1?tab=egrn', 'object-egrn'],
    ['/objects/1?tab=utilities', 'supplier-contracts'],
    ['/objects/1?tab=providers', 'supplier-contracts'],
    ['/contracts', 'contracts'],
    ['/contracts/new?objectId=2', 'contract-lifecycle'],
    ['/contracts/24?tab=history', 'contract-lifecycle'],
    ['/contracts/24?tab=meters', 'meters'],
    ['/contracts/24?tab=accruals', 'rent-accruals'],
    ['/contracts/24/accruals/7', 'rent-accruals'],
    ['/renters/3?tab=contacts', 'renter-contacts'],
    ['/renters/3/contacts/new', 'renter-contacts'],
    ['/renters/3/contacts/12', 'renter-contacts'],
    ['/meters', 'meter-registry'],
    ['/meters/2/readings/4', 'meter-readings'],
    ['/meters/2/verifications/new', 'meter-verifications'],
    ['/settings/notification-types/-1', 'notification-settings'],
    ['/catalogues/contract-types/new', 'ownerships-and-contract-types'],
    ['/object-expenses', 'object-property'],
    ['/accruals?search=example', 'accrual-reports'],
    ['/notifications/10', 'notifications'],
    ['/calendar/', 'calendar'],
    ['/profile', 'profile'],
    ['/missing', 'guide'],
  ];

  for (const [address, anchor] of cases) {
    assert.equal(help(address), '/help/users.html#' + anchor, address);
    assert.ok(headings.has(anchor), anchor);
  }
});

test('changing only the tab updates help and an unsupported tab keeps the page topic', () => {
  const route = { path: '/meters/2', query: { tab: 'readings' } };

  assert.equal(workspaceHelpUrl(route), '/help/users.html#meter-readings');
  route.query.tab = 'verifications';
  assert.equal(workspaceHelpUrl(route), '/help/users.html#meter-verifications');
  route.query.tab = 'https://example.com/';
  assert.equal(workspaceHelpUrl(route), '/help/users.html#meters');
  assert.equal(help('/meters/2?tab=readings&tab=verifications'), '/help/users.html#meters');
});
