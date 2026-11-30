import { colorPalette } from '../store/colors.ts';
import useColor from './color.ts';

const namedColors = new Set(['secondary', ...colorPalette.map((option) => option.name)]);

export default function useBadge() {
  const { isColor } = useColor();

  function baseColor(color?: string | null): string {
    if (color?.startsWith('#') && isColor(color)) return color;

    const name = color && namedColors.has(color) ? color : 'azure';

    return 'var(--tblr-' + name + ')';
  }

  return { baseColor };
}
