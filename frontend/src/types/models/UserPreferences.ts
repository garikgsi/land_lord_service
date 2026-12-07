export type DashboardWidgetName = 'debt-report' | 'accrual-report' | 'contracts';
export type Theme = 'light' | 'dark';

type DashboardPreferenceKey = `dashboard.${DashboardWidgetName}`;
export type UserPreferenceValues = Partial<Record<DashboardPreferenceKey, boolean>> & { theme?: Theme };
export type UserPreferenceKey = keyof UserPreferenceValues;

export interface UserPreferences {
  values: UserPreferenceValues;
}
