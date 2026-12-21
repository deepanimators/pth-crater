/**
 * Compare two version strings. Returns 1, 0, -1 (or NaN if a string is not a version).
 * Understands `v` prefixes and semver pre-releases (1.0.0-beta.1 < 1.0.0).
 */
export default function(v1, v2, options) {
  const lexicographical = options && options.lexicographical;
  const zeroExtend = options && options.zeroExtend;

  const split = v => {
    const clean = String(v).trim().replace(/^[vV]/, '').split('+')[0];
    const i = clean.indexOf('-');
    return i === -1
      ? {core: clean, pre: null}
      : {core: clean.slice(0, i), pre: clean.slice(i + 1)};
  };

  const a = split(v1);
  const b = split(v2);
  let v1parts = a.core.split('.');
  let v2parts = b.core.split('.');

  function isValidPart(x) {
    return (lexicographical ? /^\d+[A-Za-z]*$/ : /^\d+$/).test(x);
  }

  if (!v1parts.every(isValidPart) || !v2parts.every(isValidPart)) {
    return NaN;
  }

  if (zeroExtend !== false) {
    while (v1parts.length < v2parts.length) v1parts.push('0');
    while (v2parts.length < v1parts.length) v2parts.push('0');
  }

  if (!lexicographical) {
    v1parts = v1parts.map(Number);
    v2parts = v2parts.map(Number);
  }

  for (let i = 0; i < v1parts.length; ++i) {
    if (v2parts.length == i) {
      return 1;
    }

    if (v1parts[i] == v2parts[i]) {
      continue;
    } else if (v1parts[i] > v2parts[i]) {
      return 1;
    } else {
      return -1;
    }
  }

  if (v1parts.length != v2parts.length) {
    return -1;
  }

  // equal cores: a pre-release sorts before the final release
  if (a.pre === b.pre) {
    return 0;
  }
  if (a.pre === null) {
    return 1;
  }
  if (b.pre === null) {
    return -1;
  }
  return a.pre < b.pre ? -1 : 1;
}
