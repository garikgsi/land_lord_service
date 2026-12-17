export interface Notification {
  id: number;
  kind: string;
  title: string;
  message: string;
  taskPath?: string | null;
  sourcePath: string | null;
  dueDate: string | null;
  createdAt: string;
  readAt: string | null;
}

export interface NotificationCount {
  unreadCount: number;
}

export interface NotificationRow extends Notification {
  dateLabel: string;
  dueLabel: string;
  statusLabel: string;
  statusColor: string;
  unread: boolean;
}
