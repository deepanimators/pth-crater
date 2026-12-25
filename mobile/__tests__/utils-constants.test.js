import {formatMoney, trim, pick, capitalize} from '@/constants/helper';
import {hasValue, hasLength, isEmpty, hasObjectLength, isBooleanTrue, hasTextLength, toObject} from '@/constants/global';
import {internalSearch} from '@/utils/search';

describe('formatMoney (minor units, mobile)', () => {
  const inr = {precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '₹'};
  it('divides by 100 and groups thousands', () => {
    expect(formatMoney(12345678, inr)).toMatchObject({symbol: '₹', money: '123,456.78'});
    expect(formatMoney(0, inr).money).toBe('0.00');
    expect(formatMoney(-250000, inr).money).toBe('-2,500.00');
  });
  it('defaults to $ and honours swap_currency_symbol / precision / separators', () => {
    expect(formatMoney(500)).toMatchObject({symbol: '$', money: '5.00'});
    expect(formatMoney(123456, {...inr, swap_currency_symbol: true, thousand_separator: '.', decimal_separator: ','})).toMatchObject({money: '1.234,56', swap_currency_symbol: true});
    expect(formatMoney(12300, {...inr, precision: 0}).money).toBe('123');
  });
});

describe('constants helpers', () => {
  it('trim only trims strings', () => expect(trim({a: ' x ', b: 3, c: null})).toEqual({a: 'x', b: 3, c: null}));
  it('pick', () => expect(pick({a: 1, b: 2}, ['a', 'z'])).toEqual({a: 1, z: undefined}));
  it('capitalize', () => expect(capitalize('hELLO')).toBe('Hello'));
  it('value predicates', () => {
    expect(hasValue(0)).toBe(true);
    expect(hasValue(null)).toBe(false);
    expect(hasLength([])).toBeFalsy();
    expect(isEmpty([])).toBe(true);
    expect(isEmpty([1])).toBe(false);
    expect(hasObjectLength({})).toBeFalsy();
    expect(hasObjectLength({a: 1})).toBe(true);
    expect(isBooleanTrue('YES')).toBe(true);
    expect(isBooleanTrue('NO')).toBeFalsy();
    expect(hasTextLength('')).toBe(false);
    expect(toObject([{id: 1, v: 'a'}])).toBeDefined();
  });
});

describe('internalSearch', () => {
  const items = [{name: 'Acme Ltd', num: 42}, {name: 'Globex', num: 7}, {fullItem: {name: 'Hidden Co'}}];
  it('is case-insensitive and supports numbers and fullItem', () => {
    expect(internalSearch({items, search: 'ACME', searchFields: ['name']})).toHaveLength(1);
    expect(internalSearch({items, search: '42', searchFields: ['num']})).toHaveLength(1);
    expect(internalSearch({items, search: 'hidden', searchFields: ['name']})).toHaveLength(1);
  });
  it('empty items -> []', () => expect(internalSearch({items: null, search: 'a', searchFields: ['name']})).toEqual([]));
});
