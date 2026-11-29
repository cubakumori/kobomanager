import { describe, it, expect, vi, beforeEach } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'

vi.mock('../src/services/api', () => ({
  default: { post: vi.fn(), get: vi.fn(), delete: vi.fn() },
}))
const syncOnLogin = { value: false }
vi.mock('../src/composables/appConfig', () => ({
  useSyncOnLogin: () => ({ syncOnLogin }),
}))

import api from '../src/services/api'
import { useAuthStore, apiError } from '../src/stores/auth'

const DATA_CACHES = ['km-api', 'km-att', 'km-att-pub']

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  syncOnLogin.value = false
  localStorage.clear()
  // Preferencias con datos potencialmente personales (se purgan) e inocuas (se conservan).
  localStorage.setItem('km.view.12', '{"search":"Juan Pérez"}')
  localStorage.setItem('km.filter.12', '{}')
  localStorage.setItem('km.cols.12', '["nombre"]')
  localStorage.setItem('km.theme', 'dark')
  window.caches = { delete: vi.fn().mockResolvedValue(true) }
})

function expectPurged() {
  expect(localStorage.getItem('km.view.12')).toBeNull()
  expect(localStorage.getItem('km.filter.12')).toBeNull()
  expect(localStorage.getItem('km.cols.12')).toBe('["nombre"]')
  expect(localStorage.getItem('km.theme')).toBe('dark')
  expect(window.caches.delete.mock.calls.map((c) => c[0]).sort()).toEqual(DATA_CACHES)
}

describe('login', () => {
  it('abre sesión y purga lo que dejó la sesión anterior', async () => {
    api.post.mockResolvedValue({ data: { data: { id: 1, role: 'admin', locale: 'es' } } })
    const auth = useAuthStore()
    const user = await auth.login('a@b.org', 'x')
    expect(user.id).toBe(1)
    expect(auth.isAuthenticated).toBe(true)
    expect(auth.isAdmin).toBe(true)
    expect(api.post).toHaveBeenCalledWith('/auth/login', { email: 'a@b.org', password: 'x' }, { skipAuthRedirect: true })
    expectPurged()
  })
  it('con 2FA devuelve el reto y NO abre sesión', async () => {
    api.post.mockResolvedValue({ data: { data: { totp_required: true, challenge: 'ch' } } })
    const auth = useAuthStore()
    expect(await auth.login('a@b.org', 'x')).toEqual({ totp_required: true, challenge: 'ch' })
    expect(auth.isAuthenticated).toBe(false)
  })
  it('lanza la sincronización en segundo plano solo si el ajuste está activo', async () => {
    api.post.mockResolvedValue({ data: { data: { id: 1, role: 'viewer', locale: 'es' } } })
    await useAuthStore().login('a@b.org', 'x')
    expect(api.post).not.toHaveBeenCalledWith('/forms/sync-stale')
    syncOnLogin.value = true
    await useAuthStore().login('a@b.org', 'x')
    expect(api.post).toHaveBeenCalledWith('/forms/sync-stale')
  })
})

describe('cierre de sesión', () => {
  it('logout limpia usuario y datos locales', async () => {
    api.post.mockResolvedValue({})
    const auth = useAuthStore()
    auth.user = { id: 1 }
    await auth.logout()
    expect(auth.user).toBeNull()
    expect(api.post).toHaveBeenCalledWith('/auth/logout')
    expectPurged()
  })
  it('logout sin red limpia igualmente y no propaga el error', async () => {
    api.post.mockRejectedValue(new Error('Network Error'))
    const auth = useAuthStore()
    auth.user = { id: 1 }
    await expect(auth.logout()).resolves.toBeUndefined()
    expect(auth.user).toBeNull()
    expectPurged()
  })
  it('clear() (sesión caducada, 401) purga lo mismo que el logout', () => {
    const auth = useAuthStore()
    auth.user = { id: 1 }
    auth.clear()
    expect(auth.user).toBeNull()
    expectPurged()
  })
})

describe('fetchMe', () => {
  it('un fallo deja la sesión resuelta como anónima', async () => {
    api.get.mockRejectedValue({ response: { status: 401 } })
    const auth = useAuthStore()
    expect(await auth.fetchMe()).toBeNull()
    expect(auth.checked).toBe(true)
    expect(auth.loading).toBe(false)
  })
})

describe('apiError', () => {
  it('prefiere la traducción del código, luego el mensaje del backend, luego el genérico', () => {
    const translated = apiError({ response: { data: { error: { code: 'KOBO_TIMEOUT', message: 'crudo' } } } })
    expect(translated).not.toBe('crudo')
    expect(translated).not.toBe('errors.KOBO_TIMEOUT')
    expect(apiError({ response: { data: { error: { code: 'ZZ_DESCONOCIDO', message: 'crudo' } } } })).toBe('crudo')
    expect(apiError({}, 'respaldo')).toBe('respaldo')
    expect(apiError({})).toBeTruthy()
  })
})
