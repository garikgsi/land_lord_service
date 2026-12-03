/** Compare exact decimal strings without rounding or binary floating point. */
export function compareDecimal(left: string, right: string): number {
  const [leftWhole = '0', leftFraction = ''] = left.trim().replace(',', '.').split('.');
  const [rightWhole = '0', rightFraction = ''] = right.trim().replace(',', '.').split('.');
  const scale = Math.max(leftFraction.length, rightFraction.length);
  const leftUnits = BigInt(leftWhole + leftFraction.padEnd(scale, '0'));
  const rightUnits = BigInt(rightWhole + rightFraction.padEnd(scale, '0'));

  if (leftUnits === rightUnits) return 0;

  return leftUnits < rightUnits ? -1 : 1;
}

/** Add non-negative decimal strings without rounding or binary floating point. */
export function addDecimal(left: string, right: string): string {
  const [leftWhole, leftFraction = ''] = left.split('.');
  const [rightWhole, rightFraction = ''] = right.split('.');
  const scale = Math.max(leftFraction.length, rightFraction.length);
  const sum =
    BigInt(leftWhole + leftFraction.padEnd(scale, '0')) +
    BigInt(rightWhole + rightFraction.padEnd(scale, '0'));
  const digits = sum.toString().padStart(scale + 1, '0');

  return scale ? digits.slice(0, -scale) + '.' + digits.slice(-scale) : digits;
}

/** Current space plus the unreserved area available for an increase. */
export function signedAreaLimit(current: string, remaining: string): string {
  return remaining.startsWith('-') ? current : addDecimal(current, remaining);
}
