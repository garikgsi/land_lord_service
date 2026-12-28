export interface NotificationDeliveryWindow {
  start: string;
  end: string;
  enabled: boolean;
  weekdays: number[];
  excludeHolidays: boolean;
}
