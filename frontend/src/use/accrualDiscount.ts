import { compareDecimal } from './decimal.ts';

export function normalizeAccrualDecimal(value: string): string {
  return value.trim().replace(',', '.');
}

export function isAccrualDecimal(value: string): boolean {
  return /^[0-9]+(?:\.[0-9]+)?$/.test(normalizeAccrualDecimal(value));
}

function fraction(value: string) {
  const [whole, part = ''] = normalizeAccrualDecimal(value).split('.');

  return {
    units: BigInt(whole + part),
    scale: 10n ** BigInt(part.length),
  };
}

function roundedDecimal(numerator: bigint, denominator: bigint, places: number): string {
  const scale = 10n ** BigInt(places);
  const rounded = (2n * numerator * scale + denominator) / (2n * denominator);
  const whole = rounded / scale;
  const part = (rounded % scale).toString().padStart(places, '0').replace(/0+$/, '');

  return part ? whole + '.' + part : whole.toString();
}

export function amountAfterDiscount(amount: string, percent: string): string {
  if (compareDecimal(percent, '0') === 0) return amount;

  const base = fraction(amount);
  const rate = fraction(percent);
  const remaining = 100n * rate.scale - rate.units;
  const discounted = roundedDecimal(base.units * remaining, base.scale * rate.scale * 100n, 2);

  return compareDecimal(discounted, amount) > 0 ? amount : discounted;
}

export function discountPercent(amount: string, discountedAmount: string): string {
  const base = fraction(amount);
  const discounted = fraction(discountedAmount);

  if (base.units === 0n) return '0';

  const difference = base.units * discounted.scale - discounted.units * base.scale;

  return roundedDecimal(difference * 100n, base.units * discounted.scale, 6);
}

export function discountAmount(amount: string, discountedAmount: string): string {
  const base = fraction(amount);
  const discounted = fraction(discountedAmount);
  const scale = base.scale * discounted.scale;

  return roundedDecimal(
    base.units * discounted.scale - discounted.units * base.scale,
    scale,
    scale.toString().length - 1,
  );
}
