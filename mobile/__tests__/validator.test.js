import {getError} from '@/validator';
import {EMAIL_REGEX, URL_REGEX, CRON_REGEX, CHARACTER_ONLY_REGEX} from '@/validator/regex';
import {loginValidator, forgotPasswordValidator} from '@/stores/auth/validator';

describe('validator.getError', () => {
  it('required', () => {
    expect(getError('', ['required'])).toBe('validation.required');
    expect(getError('   ', ['required'])).toBe('validation.required');
    expect(getError('x', ['required'])).toBeNull();
  });

  it('emailFormat', () => {
    expect(getError('a@b.co', ['emailFormat'])).toBeNull();
    expect(getError('a@b', ['emailFormat'])).toBe('validation.email');
    expect(getError('a b@c.com', ['emailFormat'])).toBe('validation.email');
  });

  it('returns the first failing rule', () => {
    expect(getError('', ['required', 'emailFormat'])).toBe('validation.required');
    expect(getError('bad', ['required', 'emailFormat'])).toBe('validation.email');
  });

  it('min/max number and characters', () => {
    expect(getError(0, ['minNumberRequired'], {minNumber: 1})).toBe('validation.minimum_number');
    expect(getError(5, ['maxNumberRequired'], {maxNumber: 3})).toBe('validation.maximum_number');
    expect(getError('abcd', ['maxCharacterRequired'], {maxCharacter: 3})).toBe('validation.maximum_character');
    expect(getError('abc', ['minCharacterRequired'], {minCharacter: 8})).toBe('validation.min_character');
    expect(getError('abc', ['minCharacterRequired'], {minCharacter: 8, message: 'custom'})).toBe('custom');
    expect(getError('abcdefgh', ['minCharacterRequired'], {minCharacter: 8})).toBeNull();
  });

  it('numeric, character-only, url, cron, password compare, array', () => {
    expect(getError('12a', ['isNumberFormat'])).toBe('validation.numeric');
    expect(getError('12.5', ['isNumberFormat'])).toBeNull();
    expect(getError('abc1', ['characterOnlyRequired'])).toBe('validation.character');
    expect(getError('nope', ['urlFormat'])).toBe('validation.url');
    expect(getError('https://example.com', ['urlFormat'])).toBeNull();
    expect(getError('* * * * *', ['cronFormat'])).toBeNull();
    expect(getError('bad cron', ['cronFormat'])).toBe('validation.cron');
    expect(getError('a', ['passwordCompared'], {fieldName: 'b'})).toBe('validation.password_compare');
    expect(getError('a', ['passwordCompared'], {fieldName: 'a'})).toBeNull();
    expect(getError([], ['requiredCheckArray'])).toBe('validation.choose');
    expect(getError([], ['requiredCheckArray'], {message: 'm'})).toBe('m');
    expect(getError(null, ['itemField'])).toBe('validation.choose');
  });
});

describe('regex exports', () => {
  it('compile and behave', () => {
    expect(EMAIL_REGEX.test('first.last@sub.example.com')).toBe(true);
    expect(CHARACTER_ONLY_REGEX.test('abc')).toBe(true);
    expect(CRON_REGEX.test('*/5 * * * *')).toBe(true);
    URL_REGEX.lastIndex = 0;
    expect(URL_REGEX.test('www.example.com')).toBe(true);
  });
});

describe('auth form validators', () => {
  it('loginValidator: username email + password min 8', () => {
    expect(loginValidator({username: '', password: ''})).toEqual({
      username: 'validation.required',
      password: 'validation.required'
    });
    expect(loginValidator({username: 'nope', password: 'short'})).toEqual({
      username: 'validation.email',
      password: 'validation.min_character'
    });
    expect(loginValidator({username: 'a@b.co', password: 'longenough'})).toEqual({
      username: null,
      password: null
    });
  });

  it('forgotPasswordValidator', () => {
    expect(forgotPasswordValidator({email: 'x'}).email).toBe('validation.email');
    expect(forgotPasswordValidator({email: 'a@b.co'}).email).toBeNull();
  });
});
