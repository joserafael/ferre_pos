import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { setActivePinia, createPinia } from 'pinia'
import { createRouter, createMemoryHistory } from 'vue-router'
import MainLayout from '@/layouts/MainLayout.vue'
import { useAuthStore } from '@/stores/authStore'
import { useTasaStore } from '@/stores/tasaStore'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn().mockResolvedValue({ data: null }),
    post: vi.fn().mockResolvedValue({ data: null })
  }
}))

describe('MainLayout Component', () => {
  let router

  beforeEach(() => {
    setActivePinia(createPinia())
    router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: { template: '<div>Home</div>' } },
        { path: '/pos', name: 'pos', component: { template: '<div>POS</div>' } },
        { path: '/presupuestos', name: 'presupuestos', component: { template: '<div>Presupuestos</div>' } },
        { path: '/ventas', component: { template: '<div>Ventas</div>' } },
        { path: '/caja', component: { template: '<div>Caja</div>' } },
        { path: '/dashboard', component: { template: '<div>Dashboard</div>' } },
        { path: '/productos', component: { template: '<div>Productos</div>' } },
        { path: '/categorias', component: { template: '<div>Categorias</div>' } },
        { path: '/inventario', component: { template: '<div>Inventario</div>' } },
        { path: '/cajeros', component: { template: '<div>Cajeros</div>' } },
        { path: '/login', name: 'login', component: { template: '<div>Login</div>' }, meta: { guest: true } }
      ]
    })
    router.beforeEach((to) => {
      const authStore = useAuthStore()
      if (to.meta.guest && authStore.isAuthenticated) {
        return { name: 'pos' }
      }
    })
  })

  it('muestra la tasa BCV activa en la barra superior', async () => {
    const tasaStore = useTasaStore()
    tasaStore.setTasaActiva({ tasa_ves: 43.25, fuente: 'BCV Oficial' })

    const wrapper = mount(MainLayout, {
      global: {
        plugins: [router],
        stubs: ['router-view']
      }
    })

    expect(wrapper.text()).toContain('43.25')
    expect(wrapper.text()).toContain('BCV')
  })

  it('muestra las opciones de administración solo si el usuario es ADMIN', async () => {
    const authStore = useAuthStore()
    authStore.token = 'jwt.admin.token'
    authStore.usuario = { id: 1, nombre: 'Admin Master', rol: 'ADMIN' }

    const wrapper = mount(MainLayout, {
      global: {
        plugins: [router],
        stubs: ['router-view']
      }
    })

    expect(wrapper.text()).toContain('Presupuestos Web')
    expect(wrapper.text()).toContain('Dashboard Bimonetario')
    expect(wrapper.text()).toContain('Compras & Kardex')
    expect(wrapper.text()).toContain('Cajeros & Histórico')
    expect(wrapper.text()).toContain('Admin Master')
  })

  it('oculta módulos de administración cuando el usuario es CAJERO', async () => {
    const authStore = useAuthStore()
    authStore.token = 'jwt.cajero.token'
    authStore.usuario = { id: 2, nombre: 'Cajero Turno Mañana', rol: 'CAJERO' }

    const wrapper = mount(MainLayout, {
      global: {
        plugins: [router],
        stubs: ['router-view']
      }
    })

    // El cajero ve Punto de Venta y Mis Ventas Realizadas
    expect(wrapper.text()).toContain('Punto de Venta (POS)')
    expect(wrapper.text()).toContain('Mis Ventas Realizadas')

    // No debe ver los módulos exclusivos de Admin
    expect(wrapper.text()).not.toContain('Presupuestos Web')
    expect(wrapper.text()).not.toContain('Dashboard Bimonetario')
    expect(wrapper.text()).not.toContain('Compras & Kardex')
    expect(wrapper.text()).not.toContain('Cajeros & Histórico')
  })

  it('redirige directamente a /login al hacer clic en Cerrar Sesión sin mostrar Administrador', async () => {
    const authStore = useAuthStore()
    authStore.token = 'jwt.cajero.token'
    authStore.usuario = { id: 2, nombre: 'Jose Rafael Camejo', rol: 'CAJERO' }

    await router.push('/pos')
    await router.isReady()

    const wrapper = mount(MainLayout, {
      global: {
        plugins: [router],
        stubs: ['router-view']
      }
    })

    const logoutBtn = wrapper.findAll('button').find((b) => b.text().includes('Cerrar Sesión'))
    await logoutBtn.trigger('click')
    await new Promise((resolve) => setTimeout(resolve, 0))

    expect(authStore.isAuthenticated).toBe(false)
    expect(router.currentRoute.value.name).toBe('login')
    expect(wrapper.text()).not.toContain('Administrador')
  })
})
