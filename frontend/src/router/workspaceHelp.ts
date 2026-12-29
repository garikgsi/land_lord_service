import type { RouteLocationNormalizedLoaded } from 'vue-router';

const sections = new Map([
  ['/', 'workspace-dashboard'],
  ['/profile', 'profile'],
  ['/calendar', 'calendar'],
  ['/notifications', 'notifications'],
  ['/settings', 'service-settings'],
  ['/settings/notification-types', 'notification-settings'],
  ['/admin/users', 'users'],
  ['/admin/users/new', 'invitation'],
  ['/admin/users/:id', 'editing'],
  ['/objects', 'objects'],
  ['/objects/land-lords', 'objects'],
  ['/object-tax-accruals', 'object-property'],
  ['/object-expenses', 'object-property'],
  ['/catalogues/taxes', 'object-property'],
  ['/catalogues/object-expense-types', 'object-property'],
  ['/catalogues/ownerships', 'ownerships-and-contract-types'],
  ['/catalogues/contract-types', 'ownerships-and-contract-types'],
  ['/catalogues/accrual-types', 'accrual-types'],
  ['/catalogues/unities', 'supplier-contracts'],
  ['/catalogues/unity-providers', 'supplier-contracts'],
  ['/unity-provider-contracts', 'supplier-contracts'],
  ['/renters', 'renters'],
  ['/renters/:id/contacts', 'renter-contacts'],
  ['/contracts', 'contracts'],
  ['/contracts/new', 'contract-lifecycle'],
  ['/contracts/:id', 'contract-lifecycle'],
  ['/contracts/:id/accruals', 'rent-accruals'],
  ['/accruals', 'accrual-reports'],
  ['/payments', 'rent-payments'],
  ['/spaces', 'spaces'],
  ['/meters', 'meter-registry'],
  ['/meters/new', 'meters'],
  ['/meters/:id', 'meters'],
  ['/meters/:id/readings', 'meter-readings'],
  ['/meters/:id/verifications', 'meter-verifications'],
]);

const tabs = new Map([
  ['/objects/:id/spaces', 'spaces'],
  ['/objects/:id/utilities', 'supplier-contracts'],
  ['/objects/:id/meters', 'supplier-contracts'],
  ['/objects/:id/providers', 'supplier-contracts'],
  ['/objects/:id/expenses', 'object-property'],
  ['/objects/:id/egrn', 'object-egrn'],
  ['/renters/:id/contacts', 'renter-contacts'],
  ['/contracts/:id/accruals', 'rent-accruals'],
  ['/contracts/:id/meters', 'meters'],
  ['/spaces/:id/contracts', 'contracts'],
  ['/spaces/:id/meters', 'meters'],
  ['/meters/:id/readings', 'meter-readings'],
  ['/meters/:id/verifications', 'meter-verifications'],
]);

export function workspaceHelpUrl({ path, query }: Pick<RouteLocationNormalizedLoaded, 'path' | 'query'>) {
  const page = path.toLowerCase().replace(/\/$/, '').replace(/\/-?\d+(?=\/|$)/g, '/:id') || '/';
  const parent = page.replace(/\/(?:new|:id)$/, '');
  const tab = typeof query.tab === 'string' ? tabs.get(page + '/' + query.tab) : undefined;
  const anchor = tab ?? sections.get(page) ?? sections.get(parent) ?? 'guide';

  return '/help/users.html#' + anchor;
}
