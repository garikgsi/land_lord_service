import type { Ref } from 'vue';

export type NoticeTone = 'success' | 'info' | 'warning' | 'danger';

export interface NoticeAction {
  label: string;
  title: string;
  available: Ref<boolean>;
  run: () => void;
}

export interface Notice {
  text: string;
  tone: NoticeTone;
  action?: NoticeAction;
}

export interface ActiveNotice extends Notice {
  id: number;
}

export interface ReportNoticeProps {
  message: string;
  tone?: NoticeTone;
  actionLabel?: string;
  actionTitle?: string;
}
