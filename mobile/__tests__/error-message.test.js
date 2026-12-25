jest.mock('@/utils/notification', () => ({showNotification: jest.fn()}));
const {showNotification} = require('@/utils/notification');
const {handleError} = require('@/utils/error-message');

beforeEach(() => showNotification.mockClear());

describe('handleError (mobile)', () => {
  it('validation errors: shows the first message and returns {key, error}', () => {
    const r = handleError({data: {errors: {email: ['Taken', 'x'], name: ['n']}}});
    expect(r).toEqual({key: 'email', error: 'Taken'});
    expect(showNotification).toHaveBeenCalledWith({message: 'Taken', type: 'error'});
  });
  it('known codes are translated', () => {
    handleError({data: {error: 'address_incomplete'}});
    expect(showNotification.mock.calls[0][0].message).not.toBe('address_incomplete');
    expect(showNotification.mock.calls[0][0].type).toBe('error');
  });
  it('*_attached routes to the in-use messages', () => {
    handleError({data: {error: 'taxes_attached'}});
    expect(showNotification).toHaveBeenCalledTimes(1);
    expect(showNotification.mock.calls[0][0].message).toMatch(/tax/i);
  });
  it('unknown error string and plain message are shown raw', () => {
    handleError({data: {error: 'weird'}});
    handleError({data: {message: 'Server says no'}});
    expect(showNotification.mock.calls.map(c => c[0].message)).toEqual(['weird', 'Server says no']);
  });
  it('never throws on garbage input', () => {
    expect(() => handleError(undefined)).not.toThrow();
    expect(() => handleError({})).not.toThrow();
    expect(showNotification).not.toHaveBeenCalled();
  });
  it('status 0 (network failure) message from the request client is surfaced', () => {
    handleError({status: 0, data: {message: 'Unable to reach the server. Check your connection.'}});
    expect(showNotification).toHaveBeenCalledWith({message: 'Unable to reach the server. Check your connection.', type: 'error'});
  });
});
