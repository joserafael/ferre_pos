import { describe, it, expect, beforeEach, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { setActivePinia, createPinia } from 'pinia'
import { createRouter, createMemoryHistory } from 'vue-router'
import PresupuestosView from '@/views/PresupuestosView.vue'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn()
  }
}))

describe('PresupuestosView Component', () => {
  let router

  const mockListado = {
    items: [
      {
        id: 1,
        codigo: 'ACT00001',
        origen: 'WEB',
        cliente_nombre: 'Juan Pérez',
        nota: 'Entrega hoy',
        tasa_aplicada: 45.0,
        total_items: 1,
        total_usd: 11.6,
        total_ves: 522.0,
        estado: 'ACTIVO',
        tiempo_restante_segundos: 3600,
        creado_en: '2026-12-09 10:00:00',
        expira_en: '2026-12-10 10:00:00'
      },
      {
        id: 2,
        codigo: 'EXP00001',
        origen: 'WEB',
        cliente_nombre: 'María López',
        nota: '',
        tasa_aplicada: 42.0,
        total_items: 2,
        total_usd: 23.2,
        total_ves: 974.4,
        estado: 'ACTIVO',
        tiempo_restante_segundos: 0,
        creado_en: '2026-12-07 10:00:00',
        expira_en: '2026-12-08 10:00:00'
      },
      {
        id: 3,
        codigo: 'FAC00001',
        origen: 'WEB',
        cliente_nombre: 'Carlos Ruiz',
        nota: '',
        tasa_aplicada: 45.0,
        total_items: 1,
        total_usd: 10.0,
        total_ves: 450.0,
        estado: 'FACTURADO',
        numero_factura: 'F-000123',
        tiempo_restante_segundos: 0,
        creado_en: '2026-12-07 10:00:00',
        expira_en: '2026-12-08 10:00:00'
      }
    ],
    resumen: { total: 3, activos: 1, vencidos: 1, facturados: 1 },
    pagination: { total: 3, per_page: 25, current_page: 1, last_page: 1, from: 1, to: 3 }
  }

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/presupuestos', component: PresupuestosView },
        { path: '/pos', component: { template: '<div>POS</div>' } }
      ]
    })

    api.get.mockImplementation((url) => {
      if (url.startsWith('/presupuestos?')) {
        return Promise.resolve({ data: mockListado })
      }
      if (url === '/tasas/activa') {
        return Promise.resolve({ data: { id: 2, tasa_ves: 50.0, fuente: 'BCV Oficial' } })
      }
      if (url === '/presupuestos/EXP00001') {
        return Promise.resolve({
          data: {
            id: 2,
            codigo: 'EXP00001',
            cliente_nombre: 'María López',
            nota: '',
            tasa_aplicada: 42.0,
            estado: 'ACTIVO',
            esta_vencido: true,
            tiempo_restante_segundos: 0,
            creado_en: '2026-12-07 10:00:00',
            expira_en: '2026-12-08 10:00:00',
            items: [
              {
                id: 10,
                producto_id: 101,
                sku: 'MART-01',
                nombre: 'Martillo Carpintero',
                unidad_venta_codigo: 'UND',
                permite_decimales: false,
                exento_iva: false,
                porcentaje_iva: 16,
                cantidad: 1,
                precio_final_usd: 11.6,
                stock_disponible: 10,
                producto_activo: true
              },
              {
                id: 11,
                producto_id: 102,
                sku: 'CLAV-01',
                nombre: 'Clavos 2"',
                unidad_venta_codigo: 'KG',
                permite_decimales: true,
                exento_iva: false,
                porcentaje_iva: 16,
                cantidad: 2,
                precio_final_usd: 5.8,
                stock_disponible: 20,
                producto_activo: true
              }
            ]
          }
        })
      }
      return Promise.resolve({ data: {} })
    })

    api.put.mockResolvedValue({
      messages: 'Presupuesto actualizado con la tasa vigente y reactivado por 24 horas.',
      data: { id: 2, codigo: 'EXP00001', estado_efectivo: 'ACTIVO', puede_facturar: true }
    })
  })

  it('muestra botones de edición para presupuestos activos y vencidos, pero no para facturados', async () => {
    const wrapper = mount(PresupuestosView, {
      global: { plugins: [router] }
    })
    await flushPromises()

    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[0].text()).toContain('✏️ Editar')
    expect(rows[1].text()).toContain('✏️ Editar / Reactivar')
    expect(rows[2].text()).not.toContain('Editar')
  })

  it('permite editar un presupuesto vencido, quitar/agregar productos y guardar con tasa vigente', async () => {
    const wrapper = mount(PresupuestosView, {
      global: { plugins: [router] }
    })
    await flushPromises()

    const editBtn = wrapper.findAll('button').find((b) => b.text().includes('Editar / Reactivar'))
    await editBtn.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Editar Presupuesto #EXP00001')
    expect(wrapper.text()).toContain('REACTIVACIÓN Y ACTUALIZACIÓN DE TASA')
    expect(wrapper.text()).toContain('Bs. 50.0000')

    // Quitar el segundo producto (Clavos 2")
    const removeBtns = wrapper.findAll('button[title="Quitar producto"]')
    expect(removeBtns).toHaveLength(2)
    await removeBtns[1].trigger('click')
    expect(wrapper.findAll('button[title="Quitar producto"]')).toHaveLength(1)

    // Agregar un producto nuevo mediante ProductAutocomplete
    const autocomplete = wrapper.findComponent({ name: 'ProductAutocomplete' })
    autocomplete.vm.$emit('select', {
      id: 103,
      sku: 'DEST-01',
      nombre: 'Destornillador Estrella',
      unidad_venta_codigo: 'UND',
      permite_decimales: 0,
      exento_iva: 0,
      porcentaje_iva: 16,
      precio_venta_usd: 5.0,
      stock_disponible: 15,
      activo: 1
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Destornillador Estrella')

    const guardarBtn = wrapper.findAll('button').find((b) => b.text().includes('Guardar y Reactivar'))
    await guardarBtn.trigger('click')
    await flushPromises()

    expect(api.put).toHaveBeenCalledWith('/presupuestos/EXP00001', {
      cliente_nombre: 'María López',
      nota: '',
      actualizar_tasa: true,
      items: [
        { producto_id: 101, cantidad: 1 },
        { producto_id: 103, cantidad: 1 }
      ]
    })
  })
})
