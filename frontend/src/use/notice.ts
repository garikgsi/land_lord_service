import useEvent from './event';
import type { NoticeAction, NoticeTone } from '../types/use/Notice';

export function showNotice(text: string, tone: NoticeTone = 'success', action?: NoticeAction) {
  if (text.trim()) useEvent().emit('notice', { text, tone, action });
}
