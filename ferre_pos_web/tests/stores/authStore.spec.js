import { describe, it, expect, beforeEach, vi } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useAuthStore } from '@/stores/authStore'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    post: vi.fn().mockResolvedValue({ data: null })
  }
}))

describe('authStore', () => {
  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
  })

  it('inicia no autenticado cuando localStorage está vacío', () => {
    const auth = useAuthStore()
    expect(auth.token).toBe('')
    expect(auth.usuario).toBeNull()
    expect(auth.isAuthenticated).toBe(false)
    expect(auth.isAdmin).toBe(false)
    expect(auth.isCajero).toBe(false)
  })

  it('reconoce correctamente el rol de ADMIN', () => {
    localStorage.setItem('ferrepos_token', 'jwt.test.token')
    localStorage.setItem(
      'ferrepos_user',
      JSON.stringify({ id: 1, username: 'admin', rol: 'ADMIN', nombre: 'Admin User' })
    )

    const auth = useAuthStore()
    expect(auth.isAuthenticated).toBe(true)
    expect(auth.isAdmin).toBe(true)
    expect(auth.isCajero).toBe(false)
  })

  it('reconoce correctamente el rol de CAJERO', () => {
    localStorage.setItem('ferrepos_token', 'jwt.cajero.token')
    localStorage.setItem(
      'ferrepos_user',
      JSON.stringify({ id: 2, username: 'cajero', rol: 'CAJERO', nombre: 'Cajero User' })
    )

    const auth = useAuthStore()
    expect(auth.isAuthenticated).toBe(true)
    expect(auth.isAdmin).toBe(false)
    expect(auth.isCajero).toBe(true)
  })

  it('logout limpia el estado y remueve los datos de localStorage', async () => {
    localStorage.setItem('ferrepos_token', 'jwt.test.token')
    localStorage.setItem(
      'ferrepos_user',
      JSON.stringify({ id: 1, username: 'admin', rol: 'ADMIN' })
    )

    const auth = useAuthStore()
    expect(auth.isAuthenticated).toBe(true)

    const promise = auth.logout()

    // Debe limpiar el estado local de inmediato (antes de que resuelva la petición HTTP)
    expect(auth.token).toBe('')
    expect(auth.usuario).toBeNull()
    expect(auth.isAuthenticated).toBe(false)
    expect(localStorage.getItem('ferrepos_token')).toBeNull()
    expect(localStorage.getItem('ferrepos_user')).toBeNull()

    await promise
    expect(api.post).toHaveBeenCalledWith('/auth/logout', null, {
      headers: { Authorization: 'Bearer jwt.test.token' }
    })
  })
})

