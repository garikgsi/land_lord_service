import type { DashboardWidgetName } from '../models/UserPreferences';

export interface DashboardWidgetProps {
  name: DashboardWidgetName;
  title: string;
  description?: string;
}
