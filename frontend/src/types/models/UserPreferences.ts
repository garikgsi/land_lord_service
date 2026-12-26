export type DashboardWidgetName = 'debt-report' | 'accrual-report' | 'object-tax-accruals' | 'contracts' | 'meter-verifications';
export type Theme = 'light' | 'dark';

type DashboardPreferenceKey = `dashboard.${DashboardWidgetName}`;
export type UserPreferenceValues = Partial<
  Record<DashboardPreferenceKey | `object-tax.${number}.expanded` | `table.${string}.show-deleted`, boolean> &
  Record<`table.${string}.hidden-columns`, string[]> &
  Record<`table.${string}.sort`, string> &
  Record<`table.${string}.page-size`, number> &
  { theme: Theme }
>;
export type UserPreferenceKey = keyof UserPreferenceValues;

export interface UserPreferences {
  values: UserPreferenceValues;
}
