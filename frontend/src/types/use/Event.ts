import type { Notice } from './Notice';

export type AppEvents = {
  notice: Notice;
  'session-expired': void;
  'contract-accruals-changed': symbol;
  'calendar-events-changed': void;
  'browser-online': void;
  'browser-offline': void;
  'browser-focus': void;
  'desktop-layout-changed': boolean;
};
