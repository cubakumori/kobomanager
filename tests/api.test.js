import { describe, it, expect, vi, beforeEach } from 'vitest'
import api, { setUnauthorizedHandler, setTotpEnrollHandler } from '../src/services/api'

// Respuesta de error simulada sin red: un adapter de axios que rechaza como lo haría el servidor.
function failWith(status, code, config = {}) {
  return api.get('/x', {
    ...config,
    adapter: (cfg) => Promise.reject({ config: cfg, response: { status, data: { error: { code } } } }),
  })
}

describe('interceptor de respuesta', () => {
  const onUnauthorized = vi.fn()
  const onEnroll = vi.fn()
  beforeEach(() => {
    onUnauthorized.mockClear()
    onEnroll.mockClear()
    setUnauthorizedHandler(onUnauthorized)
    setTotpEnrollHandler(onEnroll)
  })

  it('un 401 avisa al manejador de sesión caducada y propaga el error', async () => {
    await expect(failWith(401, 'AUTH_INVALID_TOKEN')).rejects.toBeTruthy()
    expect(onUnauthorized).toHaveBeenCalledTimes(1)
  })
  it('skipAuthRedirect silencia el 401 esperado (login fallido, sondeo de sesión)', async () => {
    await expect(failWith(401, 'AUTH_INVALID_CREDENTIALS', { skipAuthRedirect: true })).rejects.toBeTruthy()
    expect(onUnauthorized).not.toHaveBeenCalled()
  })
  it('un 403 corriente no cierra la sesión', async () => {
    await expect(failWith(403, 'AUTH_INSUFFICIENT_PERMISSIONS')).rejects.toBeTruthy()
    expect(onUnauthorized).not.toHaveBeenCalled()
  })
  it('TOTP_ENROLL_REQUIRED lleva a activar el 2FA', async () => {
    await expect(failWith(403, 'TOTP_ENROLL_REQUIRED')).rejects.toBeTruthy()
    expect(onEnroll).toHaveBeenCalledTimes(1)
    expect(onUnauthorized).not.toHaveBeenCalled()
  })
})
