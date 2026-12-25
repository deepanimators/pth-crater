jest.mock('@/stores', () => ({store: {getState: () => ({}), dispatch: jest.fn()}}));
jest.mock('@/utils/notification', () => ({showNotification: jest.fn()}));
// '@/components' (barrel) pulls in the whole app (pickers, modals...): the leaf components under test do not need it
jest.mock('@/components', () => ({}));
jest.mock('@/navigation', () => ({routes: {}}));
jest.mock('@/navigation/navigation-action', () => ({navigateTo: jest.fn()}));
import React from 'react';
import renderer, {act} from 'react-test-renderer';
import {Text} from '@/components/text';
import {Loading} from '@/components/loading';
import {CurrencyFormat} from '@/components/currency-format';

const textOf = tree =>
  tree
    .root.findAll(n => n.type === 'Text')
    .map(n => [].concat(n.props.children).join(''))
    .join('|');

describe('Text', () => {
  it('renders children and disables font scaling', () => {
    let tree;
    act(() => {
      tree = renderer.create(<Text>Hello</Text>);
    });
    expect(textOf(tree)).toContain('Hello');
    expect(tree.root.findAll(n => n.type === 'Text')[0].props.allowFontScaling).toBe(false);
  });
});

describe('Loading', () => {
  it('renders an ActivityIndicator', () => {
    let tree;
    act(() => {
      tree = renderer.create(<Loading theme={{}} />);
    });
    expect(tree.toJSON()).toBeTruthy();
  });
});

describe('CurrencyFormat (minor units)', () => {
  const inr = {precision: 2, thousand_separator: ',', decimal_separator: '.', symbol: '₹'};
  it('shows symbol + amount divided by 100', () => {
    let tree;
    act(() => {
      tree = renderer.create(<CurrencyFormat amount={1234500} currency={inr} />);
    });
    const out = textOf(tree);
    expect(out).toContain('₹');
    expect(out).toContain('12,345.00');
  });
  it('swapped symbol puts the symbol after the amount', () => {
    let tree;
    act(() => {
      tree = renderer.create(<CurrencyFormat amount={100} currency={{...inr, swap_currency_symbol: true}} preText="Total" />);
    });
    const parts = textOf(tree).split('|');
    expect(parts[0]).toBe('Total');
    expect(parts[1]).toContain('1.00');
    expect(parts[2]).toContain('₹');
  });
});
