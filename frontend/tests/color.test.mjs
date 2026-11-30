import test from 'node:test';
import assert from 'node:assert/strict';
import { colorPalette, defaultEntityColor, entityColor } from '../src/store/colors.ts';
import useColor from '../src/use/color.ts';

const { isColor, colorStyle } = useColor();

test('only null or six-digit hex colours are accepted', () => {
  assert.deepEqual([null, '#123aBC', '#123', '', 'red', '#ffffff; color:red'].map(isColor), [
    true,
    true,
    false,
    false,
    false,
    false,
  ]);
});

test('unset colour leaves the entity default intact', () => {
  assert.deepEqual(colorStyle(null), {});
});

test('colour picker text contrasts with bright and dark swatches', () => {
  assert.deepEqual(['#ffffff', '#000000', '#ffff00', '#4263eb'].map(colorStyle), [
    { backgroundColor: '#ffffff', color: '#000000' },
    { backgroundColor: '#000000', color: '#ffffff' },
    { backgroundColor: '#ffff00', color: '#000000' },
    { backgroundColor: '#4263eb', color: '#ffffff' },
  ]);
});

test('old and new palette choices have the same pastel background and readable dark text', () => {
  for (const option of colorPalette) {
    assert.equal(entityColor(option.previousValue.toUpperCase()), option.value);
    assert.equal(entityColor(option.value), option.value);
    assert.equal(colorStyle(option.value).color, '#000000');
  }

  assert.equal(entityColor(null), defaultEntityColor);
  assert.equal(entityColor('#123456'), '#123456');
  assert.equal(new Set(colorPalette.map((option) => option.value)).size, colorPalette.length);
});
