import axios from 'axios'

export const mfaService = {
  status: () => axios.get('/api/v1/mfa/status'),
  enroll: () => axios.post('/api/v1/mfa/enroll'),
  confirm: (code) => axios.post('/api/v1/mfa/confirm', { code }),
  challenge: (code) => axios.post('/api/v1/mfa/challenge', { code }),
  regenerateRecoveryCodes: (password, code) =>
    axios.post('/api/v1/mfa/recovery-codes', { password, code }),
  disable: (password, code) => axios.post('/api/v1/mfa/disable', { password, code }),
}
