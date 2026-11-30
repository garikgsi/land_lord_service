import type { ColorOption } from '../types/components/ui/ColorInput';

export const defaultEntityColor = '#c6cdf6';

export const colorPalette: readonly ColorOption[] = [
  { name: 'white', label: 'Молочный', value: '#fbf7ef', previousValue: '#ffffff' },
  { name: 'dark', label: 'Серый', value: '#cbd1da', previousValue: '#182433' },
  { name: 'blue', label: 'Синий', value: '#afccec', previousValue: '#206bc4' },
  { name: 'azure', label: 'Лазурный', value: '#bce2fa', previousValue: '#4299e1' },
  { name: 'indigo', label: 'Индиго', value: defaultEntityColor, previousValue: '#4263eb' },
  { name: 'purple', label: 'Фиолетовый', value: '#ddc5ed', previousValue: '#ae3ec9' },
  { name: 'pink', label: 'Розовый', value: '#f3c4d9', previousValue: '#d6336c' },
  { name: 'red', label: 'Красный', value: '#eebcb5', previousValue: '#d63939' },
  { name: 'orange', label: 'Оранжевый', value: '#f6cfac', previousValue: '#f76707' },
  { name: 'yellow', label: 'Жёлтый', value: '#f7e6aa', previousValue: '#f59f00' },
  { name: 'lime', label: 'Лаймовый', value: '#ddeaaf', previousValue: '#74b816' },
  { name: 'green', label: 'Зелёный', value: '#bdddc2', previousValue: '#2fb344' },
  { name: 'teal', label: 'Бирюзовый', value: '#afe1cf', previousValue: '#0ca678' },
  { name: 'cyan', label: 'Голубой', value: '#b6dfe3', previousValue: '#17a2b8' },
];

export function entityColor(value?: string | null): string {
  if (!value) return defaultEntityColor;

  const hex = value.toLowerCase();

  return colorPalette.find((option) => option.previousValue === hex)?.value ?? hex;
}
