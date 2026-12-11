<script setup>
import { ref, onMounted } from 'vue'
import api from '@/services/api'
import { useTasaStore } from '@/stores/tasaStore'
import { useAuthStore } from '@/stores/authStore'
import { formatFechaHoraEs } from '@/utils/fecha'
import PaginationBar from '@/components/PaginationBar.vue'
import EmpresaFacturaHeader from '@/components/EmpresaFacturaHeader.vue'

const tasaStore = useTasaStore()
const authStore = useAuthStore()
const ventas = ref([])
const busqueda = ref('')
const estadoFiltro = ref('')
const tipoEmisionFiltro = ref('')
const paginaActual = ref(1)
const porPagina = ref(25)
const paginacion = ref({ total: 0, per_page: 25, current_page: 1, last_page: 1, from: 0, to: 0 })
const cargando = ref(false)
const reintentandoFiscal = ref(false)
const facturaDetalle = ref(null)
const errorMsg = ref('')
const exitoMsg = ref('')
let debounceTimer = null

async function cargarVentas() {
  cargando.value = true
  try {
    const params = new URLSearchParams({
      page: String(paginaActual.value),
      per_page: String(porPagina.value)
    })
    if (busqueda.value.trim()) params.set('q', busqueda.value.trim())
    if (estadoFiltro.value) params.set('estado', estadoFiltro.value)
    if (tipoEmisionFiltro.value) params.set('tipo_emision', tipoEmisionFiltro.value)

    const res = await api.get(`/ventas?${params.toString()}`)
    const data = res.data || {}
    ventas.value = data.items || []
    if (data.pagination) {
      paginacion.value = data.pagination
      paginaActual.value = data.pagination.current_page
    }
  } finally {
    cargando.value = false
  }
}

function buscarVentas() {
  paginaActual.value = 1
  cargarVentas()
}

function alEscribirBusqueda() {
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(buscarVentas, 180)
}

function cambiarPagina(pag) {
  paginaActual.value = pag
  cargarVentas()
}

function cambiarPorPagina(pp) {
  porPagina.value = pp
  buscarVentas()
}

onMounted(cargarVentas)

async function verDetalle(id) {
  const res = await api.get(`/ventas/${id}`)
  facturaDetalle.value = res.data
}

async function anularFactura(venta) {
  errorMsg.value = ''
  exitoMsg.value = ''
  const esFiscalEmitida =
    venta.tipo_emision && venta.tipo_emision !== 'NO_FISCAL' && venta.estado_fiscal === 'EMITIDA'
  const avisoFiscal = esFiscalEmitida
    ? '\n\n⚠️ Esta es una Factura Fiscal SENIAT: se emitirá automáticamente una Nota de Crédito Fiscal antes de reversar el inventario.'
    : ''
  const motivo = window.prompt(
    `¿Confirma anular la factura ${venta.numero_factura} y devolver los productos al Kardex?${avisoFiscal}\nIngrese el motivo de anulación:`,
    'Devolución de cliente en tienda'
  )
  if (!motivo) return

  try {
    const res = await api.post(`/ventas/${venta.id}/anular`, { motivo })
    exitoMsg.value = res.data?.numero_nota_credito_fiscal
      ? `Factura ${venta.numero_factura} anulada. Nota de Crédito Fiscal ${res.data.numero_nota_credito_fiscal} emitida y stock revertido.`
      : `Factura ${venta.numero_factura} anulada y stock revertido en Kardex.`
    facturaDetalle.value = res.data
    await cargarVentas()
  } catch (e) {
    errorMsg.value = e.message
  }
}

async function reintentarEmisionFiscal(venta) {
  errorMsg.value = ''
  exitoMsg.value = ''
  reintentandoFiscal.value = true
  try {
    const res = await api.post(`/ventas/${venta.id}/reintentar-fiscal`)
    facturaDetalle.value = res.data
    if (res.data?.estado_fiscal === 'EMITIDA') {
      exitoMsg.value = `Emisión fiscal completada para ${venta.numero_factura}.`
    } else {
      errorMsg.value =
        res.data?.respuesta_fiscal_raw?.mensaje || 'El reintento fiscal volvió a fallar.'
    }
    await cargarVentas()
  } catch (e) {
    errorMsg.value = e.message
  } finally {
    reintentandoFiscal.value = false
  }
}

function etiquetaTipoEmision(tipo) {
  if (tipo === 'IMPRENTA_DIGITAL') return 'Imprenta Digital'
  if (tipo === 'IMPRESORA_FISCAL') return 'Impresora Fiscal'
  return 'No Fiscal'
}
</script>

<template>
  <div>
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.2rem">
      <div>
        <h2 style="font-size: 1.35rem; font-weight: 800">
          {{ authStore.isAdmin ? 'Historial de Facturas & Multipago' : 'Mis Ventas Realizadas' }}
        </h2>
        <p style="color: var(--text-muted); font-size: 0.85rem">
          {{
            authStore.isAdmin
              ? 'Consulta de ventas con tasa histórica congelada, desglose de pagos mixtos y anulación con reversión de Kardex.'
              : 'Consulta en modo lectura de las ventas emitidas por su usuario en el Punto de Venta.'
          }}
        </p>
      </div>
      <div style="display: flex; gap: 0.5rem; flex-wrap: wrap">
        <input
          v-model="busqueda"
          type="text"
          class="form-control"
          style="min-width: 220px"
          placeholder="🔍 Buscar por Nro. Factura o Cliente..."
          @input="alEscribirBusqueda"
          @keyup.enter="buscarVentas"
        />
        <select v-model="estadoFiltro" class="form-control" style="width: 150px" @change="buscarVentas">
          <option value="">Todos los estados</option>
          <option value="COMPLETADA">COMPLETADA</option>
          <option value="ANULADA">ANULADA</option>
        </select>
        <select v-model="tipoEmisionFiltro" class="form-control" style="width: 175px" @change="buscarVentas">
          <option value="">Todos los modos</option>
          <option value="NO_FISCAL">No Fiscal</option>
          <option value="IMPRENTA_DIGITAL">Imprenta Digital</option>
          <option value="IMPRESORA_FISCAL">Impresora Fiscal</option>
        </select>
        <button class="btn btn-dark" @click="buscarVentas" :disabled="cargando">Buscar</button>
      </div>
    </div>

    <div v-if="exitoMsg" class="badge badge-usd" style="width: 100%; padding: 0.65rem; margin-bottom: 1rem">
      ✓ {{ exitoMsg }}
    </div>
    <div v-if="errorMsg" class="badge badge-danger" style="width: 100%; padding: 0.65rem; margin-bottom: 1rem">
      ⚠️ {{ errorMsg }}
    </div>

    <div class="card">
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Factura</th>
              <th>Modo Fiscal</th>
              <th>Cliente</th>
              <th>Cajero</th>
              <th>Tasa Congelada</th>
              <th>Total USD ($)</th>
              <th>Total Bs.</th>
              <th>Estado</th>
              <th>Fecha</th>
              <th>Acciones</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!ventas.length">
              <td colspan="10" style="text-align: center; color: var(--text-muted)">
                No hay facturas registradas aún. Realice una venta desde el POS.
              </td>
            </tr>
            <tr v-for="v in ventas" :key="v.id">
              <td class="mono">
                <strong>{{ v.numero_factura }}</strong>
                <div v-if="v.numero_control_fiscal" style="font-size: 0.7rem; color: var(--ves-blue)">
                  Ctrl: {{ v.numero_control_fiscal }}
                </div>
                <div v-else-if="v.serial_maquina_fiscal" style="font-size: 0.7rem; color: var(--ves-blue)">
                  MF: {{ v.serial_maquina_fiscal }}
                </div>
              </td>
              <td>
                <span
                  :class="[
                    'badge',
                    v.tipo_emision && v.tipo_emision !== 'NO_FISCAL' ? 'badge-ves' : 'badge-amber'
                  ]"
                >
                  {{ etiquetaTipoEmision(v.tipo_emision) }}
                </span>
                <div v-if="v.estado_fiscal && v.tipo_emision !== 'NO_FISCAL'" style="margin-top: 0.2rem">
                  <span
                    :class="[
                      'badge',
                      v.estado_fiscal === 'EMITIDA'
                        ? 'badge-usd'
                        : v.estado_fiscal === 'ERROR'
                          ? 'badge-danger'
                          : 'badge-amber'
                    ]"
                    style="font-size: 0.65rem"
                  >
                    {{ v.estado_fiscal }}
                  </span>
                </div>
              </td>
              <td>
                <strong>{{ v.cliente_nombre || 'Sin nombre registrado' }}</strong>
                <div class="mono" style="font-size: 0.72rem; color: var(--text-muted)">{{ v.cliente_documento }}</div>
              </td>
              <td>{{ v.usuario_nombre || '—' }}</td>
              <td class="mono">Bs. {{ Number(v.tasa_aplicada).toFixed(4) }}</td>
              <td class="mono">
                <strong style="color: var(--usd-green)">{{ tasaStore.formatUsd(v.total_usd) }}</strong>
              </td>
              <td class="mono">
                <strong style="color: var(--ves-blue)">{{ tasaStore.formatVes(v.total_ves) }}</strong>
              </td>
              <td>
                <span :class="['badge', v.estado === 'COMPLETADA' ? 'badge-usd' : 'badge-danger']">
                  {{ v.estado }}
                </span>
              </td>
              <td style="font-size: 0.8rem">{{ formatFechaHoraEs(v.created_at) }}</td>
              <td style="display: flex; gap: 0.4rem">
                <button class="btn btn-outline btn-sm" @click="verDetalle(v.id)">Ver Detalle</button>
                <button
                  v-if="authStore.isAdmin && v.estado === 'COMPLETADA'"
                  class="btn btn-danger btn-sm"
                  @click="anularFactura(v)"
                >
                  Anular
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <PaginationBar
        :pagination="paginacion"
        :loading="cargando"
        label="facturas"
        @page-change="cambiarPagina"
        @per-page-change="cambiarPorPagina"
      />
    </div>

    <!-- Modal Detalle Completo de Factura y Pagos -->
    <div v-if="facturaDetalle" class="modal-backdrop" @click.self="facturaDetalle = null">
      <div class="modal-box" style="max-width: 720px">
        <div class="modal-header">
          <div>
            <h3>Factura {{ facturaDetalle.numero_factura }}</h3>
            <span :class="['badge', facturaDetalle.estado === 'COMPLETADA' ? 'badge-usd' : 'badge-danger']">
              {{ facturaDetalle.estado }}
            </span>
          </div>
          <button class="btn btn-outline btn-sm" @click="facturaDetalle = null">✕</button>
        </div>

        <div
          style="background: #f8fafc; padding: 0.75rem 1rem; border-radius: 8px; border: 1px dashed #cbd5e1; margin-bottom: 1rem"
        >
          <EmpresaFacturaHeader />
        </div>

        <div class="grid-3" style="margin-bottom: 1rem; font-size: 0.83rem">
          <div>
            <strong>Cédula / RIF:</strong> <span class="mono">{{ facturaDetalle.cliente_documento }}</span><br />
            <strong>Cliente:</strong> {{ facturaDetalle.cliente_nombre || '—' }}<br />
            <span v-if="facturaDetalle.cliente_telefono"><strong>Teléfono:</strong> <span class="mono">{{ facturaDetalle.cliente_telefono }}</span><br /></span>
            <span v-if="facturaDetalle.cliente_email"><strong>Email:</strong> {{ facturaDetalle.cliente_email }}<br /></span>
            <span v-if="facturaDetalle.cliente_direccion"><strong>Dirección:</strong> {{ facturaDetalle.cliente_direccion }}</span>
          </div>
          <div>
            <strong>Tasa Congelada:</strong> <span class="mono">Bs. {{ Number(facturaDetalle.tasa_aplicada).toFixed(4) }}</span><br />
            <strong>Fecha:</strong> {{ formatFechaHoraEs(facturaDetalle.created_at) }}
          </div>
          <div>
            <strong>Vuelto USD:</strong> <span class="mono">{{ tasaStore.formatUsd(facturaDetalle.vuelto_usd) }}</span><br />
            <strong>Vuelto Bs.:</strong> <span class="mono">{{ tasaStore.formatVes(facturaDetalle.vuelto_ves) }}</span>
          </div>
        </div>

        <div
          v-if="facturaDetalle.tipo_emision && facturaDetalle.tipo_emision !== 'NO_FISCAL'"
          style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 0.75rem 0.9rem; margin-bottom: 1rem; font-size: 0.8rem"
        >
          <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.45rem">
            <div>
              <strong>🏛️ Datos Fiscales SENIAT ({{ etiquetaTipoEmision(facturaDetalle.tipo_emision) }})</strong>
              <span
                :class="[
                  'badge',
                  facturaDetalle.estado_fiscal === 'EMITIDA'
                    ? 'badge-usd'
                    : facturaDetalle.estado_fiscal === 'ERROR'
                      ? 'badge-danger'
                      : 'badge-amber'
                ]"
                style="margin-left: 0.4rem"
              >
                {{ facturaDetalle.estado_fiscal }}
              </span>
              <span v-if="facturaDetalle.respuesta_fiscal_raw?.emision?.sandbox" class="badge badge-amber" style="margin-left: 0.3rem">
                SANDBOX
              </span>
            </div>
            <div style="display: flex; gap: 0.4rem">
              <a
                v-if="facturaDetalle.url_pdf_fiscal"
                :href="facturaDetalle.url_pdf_fiscal"
                target="_blank"
                rel="noopener noreferrer"
                class="btn btn-dark btn-sm"
              >
                📄 PDF Fiscal
              </a>
              <button
                v-if="authStore.isAdmin && facturaDetalle.estado_fiscal === 'ERROR' && facturaDetalle.estado === 'COMPLETADA'"
                class="btn btn-primary btn-sm"
                :disabled="reintentandoFiscal"
                @click="reintentarEmisionFiscal(facturaDetalle)"
              >
                {{ reintentandoFiscal ? 'Reintentando...' : '↻ Reintentar Emisión Fiscal' }}
              </button>
            </div>
          </div>

          <div class="grid-3 mono" style="font-size: 0.76rem">
            <div>
              <div v-if="facturaDetalle.numero_factura_fiscal">Factura Fiscal: <strong>{{ facturaDetalle.numero_factura_fiscal }}</strong></div>
              <div v-if="facturaDetalle.numero_control_fiscal">Nro. Control: <strong>{{ facturaDetalle.numero_control_fiscal }}</strong></div>
              <div v-if="facturaDetalle.serial_maquina_fiscal">Serial Máquina: <strong>{{ facturaDetalle.serial_maquina_fiscal }}</strong></div>
              <div v-if="facturaDetalle.numero_nota_credito_fiscal" style="color: var(--danger)">
                Nota Crédito: <strong>{{ facturaDetalle.numero_nota_credito_fiscal }}</strong>
              </div>
            </div>
            <div>
              <div>Base Imponible: <strong>{{ tasaStore.formatVes(facturaDetalle.base_imponible_ves) }}</strong></div>
              <div>Exento (E): <strong>{{ tasaStore.formatVes(facturaDetalle.monto_exento_ves) }}</strong></div>
              <div>IVA (Bs.): <strong>{{ tasaStore.formatVes(facturaDetalle.monto_iva_ves) }}</strong></div>
            </div>
            <div>
              <div>Base IGTF (Bs.): <strong>{{ tasaStore.formatVes(facturaDetalle.base_igtf_ves) }}</strong></div>
              <div>IGTF 3% (Bs.): <strong style="color: #b45309">{{ tasaStore.formatVes(facturaDetalle.monto_igtf_ves) }}</strong></div>
              <div>IGTF 3% (USD): <strong>{{ tasaStore.formatUsd(facturaDetalle.monto_igtf_usd) }}</strong></div>
            </div>
          </div>
        </div>

        <h4 style="font-size: 0.82rem; color: var(--text-muted); margin-bottom: 0.4rem">DETALLE DE PRODUCTOS</h4>
        <div class="table-wrap" style="margin-bottom: 1rem">
          <table class="data-table">
            <thead>
              <tr>
                <th>SKU</th>
                <th>Producto</th>
                <th>Cantidad</th>
                <th>Precio Unit. (USD / Bs.)</th>
                <th>Subtotal (USD / Bs.)</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in facturaDetalle.detalles" :key="d.id">
                <td class="mono">{{ d.sku }}</td>
                <td>{{ d.producto_nombre }}</td>
                <td class="mono"><strong>{{ Number(d.cantidad) }} {{ d.unidad_codigo }}</strong></td>
                <td class="mono">
                  {{ tasaStore.formatUsd(d.precio_unitario_usd) }} / {{ tasaStore.formatVes(d.precio_unitario_ves) }}
                </td>
                <td class="mono">
                  <strong>{{ tasaStore.formatUsd(d.subtotal_usd) }}</strong> / {{ tasaStore.formatVes(d.subtotal_ves) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <h4 style="font-size: 0.82rem; color: var(--text-muted); margin-bottom: 0.4rem">DESGLOSE MULTIPAGO (venta_pagos)</h4>
        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Método de Pago</th>
                <th>Moneda</th>
                <th>Monto Original</th>
                <th>Equivalente USD</th>
                <th>Referencia / Lote</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in facturaDetalle.pagos" :key="p.id">
                <td><strong>{{ p.metodo_nombre }}</strong> ({{ p.metodo_codigo }})</td>
                <td>
                  <span :class="['badge', p.moneda === 'USD' ? 'badge-usd' : 'badge-ves']">{{ p.moneda }}</span>
                </td>
                <td class="mono">
                  {{ p.moneda === 'USD' ? tasaStore.formatUsd(p.monto_original) : tasaStore.formatVes(p.monto_original) }}
                </td>
                <td class="mono"><strong>{{ tasaStore.formatUsd(p.monto_equivalente_usd) }}</strong></td>
                <td class="mono">{{ p.referencia_transaccion || 'Efectivo / Sin Ref.' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>
