import compareVersion from '@/utils/compare-version';

describe('compareVersion', () => {
  it.each([
    ['1.0.0', '1.0.0', 0],
    ['1.0.1', '1.0.0', 1],
    ['1.0.0', '1.0.1', -1],
    ['1.10.0', '1.9.0', 1],
    ['v2.0.0', '1.9.9', 1],
    ['1.0', '1.0.0', 0],
    ['1.0.0-beta.1', '1.0.0', -1],
    ['1.0.0', '1.0.0-beta.1', 1],
    ['1.0.0+build5', '1.0.0', 0]
  ])('%s vs %s = %s', (a, b, expected) => {
    expect(compareVersion(a, b)).toBe(expected);
  });

  it('returns NaN for non-versions', () => {
    expect(compareVersion('abc', '1.0.0')).toBeNaN();
  });
});
