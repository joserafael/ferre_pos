<script setup>
import { ref, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import api from '@/services/api'
import { useTasaStore } from '@/stores/tasaStore'
import { usePosStore } from '@/stores/posStore'
import PaginationBar from '@/components/PaginationBar.vue'

const router = useRouter()
const tasaStore = useTasaStore()
const posStore = usePosStore()

const presupuestos = ref([])
const resumen = ref({ total: 0, activos: 0, vencidos: 0, facturados: 0 })
const busqueda = ref('')
const estadoFiltro = ref('')
const paginaActual = ref(1)
const porPagina = ref(25)
const paginacion = ref({ total: 0, per_page: 25, current_page: 1, last_page: 1, from: 0, to: 0 })
const cargando = ref(false)
const enviandoCodigo = ref(null)
const detallePresupuesto = ref(null)
const cargandoDetalle = ref(false)
const errorMsg = ref('')
const exitoMsg = ref('')
const ahoraMs = ref(Date.now())
const cargadoEnMs = ref(Date.now())

let debounceTimer = null
let tickerInterval = null

function segundosRestantesEnVivo(p) {
  if (!p || p.estado !== 'ACTIVO') return 0
  const base = Number(p.tiempo_restante_segundos ?? 0)
  if (base <= 0) return 0
  const transcurrido = Math.max(0, Math.floor((ahoraMs.value - cargadoEnMs.value) / 1000))
  return Math.max(0, base - transcurrido)
}

function estadoEnVivo(p) {
  if (!p) return 'ACTIVO'
  if (p.estado === 'FACTURADO') return 'FACTURADO'
  if (p.estado === 'ANULADO') return 'ANULADO'
  return segundosRestantesEnVivo(p) > 0 ? 'ACTIVO' : 'VENCIDO'
}

function formatearTiempoRestante(segundos) {
  if (segundos <= 0) return 'Vencido'
  const horas = Math.floor(segundos / 3600)
  const minutos = Math.floor((segundos % 3600) / 60)
  if (horas > 0) {
    return `${horas}h ${minutos}m restantes`
  }
  return `${Math.max(1, minutos)}m restantes`
}

function badgeClass(estado) {
  if (estado === 'ACTIVO') return 'badge-usd'
  if (estado === 'VENCIDO') return 'badge-danger'
  if (estado === 'FACTURADO') return 'badge-ves'
  return 'badge-amber'
}

async function cargarPresupuestos(limpiarError = true) {
  cargando.value = true
  if (limpiarError) {
    errorMsg.value = ''
  }
  try {
    const params = new URLSearchParams({
      page: String(paginaActual.value),
      per_page: String(porPagina.value)
    })
    if (busqueda.value.trim()) params.set('q', busqueda.value.trim())
    if (estadoFiltro.value) params.set('estado', estadoFiltro.value)

    const res = await api.get(`/presupuestos?${params.toString()}`)
    const data = res.data || {}
    presupuestos.value = data.items || []
    cargadoEnMs.value = Date.now()
    ahoraMs.value = cargadoEnMs.value
    if (data.resumen) {
      resumen.value = data.resumen
    }
    if (data.pagination) {
      paginacion.value = data.pagination
      paginaActual.value = data.pagination.current_page
    }
  } catch (e) {
    errorMsg.value = e.message
  } finally {
    cargando.value = false
  }
}

function filtrarPorEstado(estado) {
  estadoFiltro.value = estado
  paginaActual.value = 1
  cargarPresupuestos()
}

function buscarPresupuestos() {
  paginaActual.value = 1
  cargarPresupuestos()
}

function alEscribirBusqueda() {
  clearTimeout(debounceTimer)
  debounceTimer = setTimeout(buscarPresupuestos, 200)
}

function cambiarPagina(pag) {
  paginaActual.value = pag
  cargarPresupuestos()
}

function cambiarPorPagina(pp) {
  porPagina.value = pp
  buscarPresupuestos()
}

async function verDetalle(presupuesto) {
  errorMsg.value = ''
  cargandoDetalle.value = true
  try {
    const res = await api.get(`/presupuestos/${encodeURIComponent(presupuesto.codigo)}`)
    detallePresupuesto.value = res.data
  } catch (e) {
    errorMsg.value = e.message
  } finally {
    cargandoDetalle.value = false
  }
}

async function enviarAFacturacion(presupuesto) {
  errorMsg.value = ''
  exitoMsg.value = ''

  if (estadoEnVivo(presupuesto) !== 'ACTIVO') {
    errorMsg.value = 'Este presupuesto ya venció (superó las 24 horas) y no puede enviarse a facturación.'
    return
  }

  if (posStore.items.length > 0) {
    const confirmar = window.confirm(
      `El carrito del Punto de Venta ya tiene ${posStore.items.length} producto(s). ¿Desea reemplazarlo con el presupuesto #${presupuesto.codigo}?`
    )
    if (!confirmar) return
  }

  enviandoCodigo.value = presupuesto.codigo
  try {
    const res = await api.post(
      `/presupuestos/${encodeURIComponent(presupuesto.codigo)}/preparar-facturacion`,
      {}
    )
    const { presupuesto: presData, items_pos: itemsPos, advertencias } = res.data || {}
    if (!presData || !Array.isArray(itemsPos) || !itemsPos.length) {
      throw new Error('No se recibieron productos válidos para cargar en el Punto de Venta.')
    }
    posStore.cargarDesdePresupuesto(presData, itemsPos, advertencias || [])
    detallePresupuesto.value = null
    await router.push('/pos')
  } catch (e) {
    const msg = e?.message || 'No se pudo enviar el presupuesto a facturación.'
    await cargarPresupuestos(false)
    errorMsg.value = msg
  } finally {
    enviandoCodigo.value = null
  }
}

onMounted(() => {
  cargarPresupuestos()
  tickerInterval = setInterval(() => {
    ahoraMs.value = Date.now()
  }, 30000)
})

onUnmounted(() => {
  clearTimeout(debounceTimer)
  if (tickerInterval) clearInterval(tickerInterval)
})
</script>

<template>
  <div>
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.15rem; flex-wrap: wrap; gap: 0.75rem">
      <div>
        <h2 style="font-size: 1.35rem; font-weight: 800">Presupuestos Web (Vigencia 24 horas)</h2>
        <p style="color: var(--text-muted); font-size: 0.85rem">
          Presupuestos generados desde <strong>ferreterialabajadita.com</strong>. Los presupuestos activos dentro de 24h pueden enviarse directamente a facturación en el POS.
        </p>
      </div>
      <div style="display: flex; gap: 0.5rem; flex-wrap: wrap">
        <input
          v-model="busqueda"
          type="text"
          class="form-control"
          style="min-width: 240px"
          placeholder="🔍 Buscar por Código, Cliente o Nota..."
          @input="alEscribirBusqueda"
          @keyup.enter="buscarPresupuestos"
        />
        <select v-model="estadoFiltro" class="form-control" style="width: 160px" @change="buscarPresupuestos">
          <option value="">Todos los estados</option>
          <option value="ACTIVO">Activos (24h)</option>
          <option value="VENCIDO">Vencidos</option>
          <option value="FACTURADO">Facturados</option>
        </select>
        <button class="btn btn-dark" :disabled="cargando" @click="buscarPresupuestos">
          {{ cargando ? 'Cargando...' : 'Actualizar' }}
        </button>
      </div>
    </div>

    <!-- Resumen rápido por estado -->
    <div class="resumen-grid">
      <button
        type="button"
        :class="['resumen-card', estadoFiltro === '' ? 'resumen-active' : '']"
        @click="filtrarPorEstado('')"
      >
        <span class="resumen-label">Total Presupuestos</span>
        <strong class="resumen-val mono">{{ resumen.total }}</strong>
      </button>
      <button
        type="button"
        :class="['resumen-card resumen-usd', estadoFiltro === 'ACTIVO' ? 'resumen-active' : '']"
        @click="filtrarPorEstado('ACTIVO')"
      >
        <span class="resumen-label">Activos (Dentro de 24h)</span>
        <strong class="resumen-val mono" style="color: var(--usd-green)">{{ resumen.activos }}</strong>
      </button>
      <button
        type="button"
        :class="['resumen-card resumen-danger', estadoFiltro === 'VENCIDO' ? 'resumen-active' : '']"
        @click="filtrarPorEstado('VENCIDO')"
      >
        <span class="resumen-label">Vencidos (+24h)</span>
        <strong class="resumen-val mono" style="color: var(--danger)">{{ resumen.vencidos }}</strong>
      </button>
      <button
        type="button"
        :class="['resumen-card resumen-ves', estadoFiltro === 'FACTURADO' ? 'resumen-active' : '']"
        @click="filtrarPorEstado('FACTURADO')"
      >
        <span class="resumen-label">Facturados</span>
        <strong class="resumen-val mono" style="color: var(--ves-blue)">{{ resumen.facturados }}</strong>
      </button>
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
              <th>Código</th>
              <th>Cliente / Nota</th>
              <th>Ítems</th>
              <th>Tasa Ref.</th>
              <th>Total USD ($)</th>
              <th>Total Bs.</th>
              <th>Estado / Vigencia</th>
              <th>Creado / Expira</th>
              <th>Acciones</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!presupuestos.length">
              <td colspan="9" style="text-align: center; color: var(--text-muted); padding: 1.5rem">
                No hay presupuestos registrados con el filtro seleccionado.
              </td>
            </tr>
            <tr
              v-for="p in presupuestos"
              :key="p.id"
              :class="{ 'row-vencido': estadoEnVivo(p) === 'VENCIDO' }"
            >
              <td class="mono">
                <strong>#{{ p.codigo }}</strong>
                <div style="font-size: 0.7rem; color: var(--text-muted)">{{ p.origen || 'WEB' }}</div>
              </td>
              <td>
                <strong>{{ p.cliente_nombre || 'Cliente Web' }}</strong>
                <div v-if="p.nota" style="font-size: 0.75rem; color: var(--text-muted); max-width: 240px">
                  {{ p.nota }}
                </div>
              </td>
              <td class="mono">{{ p.total_items }}</td>
              <td class="mono">Bs. {{ Number(p.tasa_aplicada).toFixed(4) }}</td>
              <td class="mono">
                <strong style="color: var(--usd-green)">{{ tasaStore.formatUsd(p.total_usd) }}</strong>
              </td>
              <td class="mono">
                <strong style="color: var(--ves-blue)">{{ tasaStore.formatVes(p.total_ves) }}</strong>
              </td>
              <td>
                <span :class="['badge', badgeClass(estadoEnVivo(p))]">
                  {{ estadoEnVivo(p) }}
                </span>
                <div v-if="estadoEnVivo(p) === 'ACTIVO'" class="vigencia-sub vigencia-ok">
                  ⏱ {{ formatearTiempoRestante(segundosRestantesEnVivo(p)) }}
                </div>
                <div v-else-if="estadoEnVivo(p) === 'VENCIDO'" class="vigencia-sub vigencia-expired">
                  Plazo de 24h vencido
                </div>
                <div v-else-if="estadoEnVivo(p) === 'FACTURADO' && p.numero_factura" class="vigencia-sub mono">
                  {{ p.numero_factura }}
                </div>
              </td>
              <td style="font-size: 0.78rem">
                <div>{{ p.creado_en }}</div>
                <div style="color: var(--text-muted)">Exp: {{ p.expira_en }}</div>
              </td>
              <td>
                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap">
                  <button
                    class="btn btn-outline btn-sm"
                    :disabled="cargandoDetalle"
                    @click="verDetalle(p)"
                  >
                    Ver Detalle
                  </button>
                  <button
                    v-if="estadoEnVivo(p) === 'ACTIVO'"
                    class="btn btn-primary btn-sm"
                    :disabled="enviandoCodigo === p.codigo"
                    @click="enviarAFacturacion(p)"
                  >
                    {{ enviandoCodigo === p.codigo ? 'Cargando...' : '🧾 Enviar a Facturación' }}
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <PaginationBar
        :pagination="paginacion"
        :loading="cargando"
        label="presupuestos"
        @page-change="cambiarPagina"
        @per-page-change="cambiarPorPagina"
      />
    </div>

    <!-- Modal Detalle del Presupuesto -->
    <div v-if="detallePresupuesto" class="modal-backdrop" @click.self="detallePresupuesto = null">
      <div class="modal-box" style="max-width: 780px">
        <div class="modal-header">
          <div>
            <h3>Presupuesto Web #{{ detallePresupuesto.codigo }}</h3>
            <div style="font-size: 0.8rem; color: var(--text-muted)">
              Cliente: <strong>{{ detallePresupuesto.cliente_nombre || 'Cliente Web' }}</strong> ·
              Creado: {{ detallePresupuesto.creado_en }}
            </div>
          </div>
          <button class="btn btn-outline btn-sm" @click="detallePresupuesto = null">✕</button>
        </div>

        <div
          v-if="errorMsg"
          class="badge badge-danger"
          style="width: 100%; padding: 0.65rem; margin-bottom: 0.9rem"
        >
          ⚠️ {{ errorMsg }}
        </div>

        <!-- Leyenda de estado del presupuesto -->
        <div
          v-if="estadoEnVivo(detallePresupuesto) === 'VENCIDO'"
          class="estado-banner banner-vencido"
        >
          <strong>⚠️ PRESUPUESTO VENCIDO</strong>
          <span>
            Este presupuesto superó su período de vigencia de 24 horas (expiró el {{ detallePresupuesto.expira_en }}) y ya no puede enviarse a facturación.
          </span>
        </div>
        <div
          v-else-if="estadoEnVivo(detallePresupuesto) === 'ACTIVO'"
          class="estado-banner banner-activo"
        >
          <strong>✓ PRESUPUESTO ACTIVO</strong>
          <span>
            Vigencia restante: <strong>{{ formatearTiempoRestante(segundosRestantesEnVivo(detallePresupuesto)) }}</strong> (vence el {{ detallePresupuesto.expira_en }}).
          </span>
        </div>
        <div
          v-else-if="estadoEnVivo(detallePresupuesto) === 'FACTURADO'"
          class="estado-banner banner-facturado"
        >
          <strong>🧾 PRESUPUESTO FACTURADO</strong>
          <span>
            Facturado como <strong class="mono">{{ detallePresupuesto.numero_factura || ('Venta #' + detallePresupuesto.venta_id) }}</strong>
            <template v-if="detallePresupuesto.facturado_por_nombre">
              por {{ detallePresupuesto.facturado_por_nombre }}
            </template>
            <template v-if="detallePresupuesto.facturado_at">
              el {{ detallePresupuesto.facturado_at }}
            </template>.
          </span>
        </div>

        <div v-if="detallePresupuesto.nota" style="margin-bottom: 0.9rem; font-size: 0.85rem; background: #f8fafc; padding: 0.65rem 0.8rem; border-radius: 8px; border: 1px solid var(--border-color)">
          <strong>Nota del cliente:</strong> {{ detallePresupuesto.nota }}
        </div>

        <div class="table-wrap" style="max-height: 320px; overflow-y: auto; margin-bottom: 1rem">
          <table class="data-table">
            <thead>
              <tr>
                <th>Producto</th>
                <th>Cant.</th>
                <th>Precio (IVA incl.)</th>
                <th>Subtotal USD</th>
                <th>Subtotal Bs.</th>
                <th>Stock Actual</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="it in detallePresupuesto.items || []" :key="it.id">
                <td>
                  <strong>{{ it.nombre }}</strong>
                  <div class="mono" style="font-size: 0.72rem; color: var(--text-muted)">
                    {{ it.sku }} · {{ it.unidad_venta_codigo }}
                  </div>
                </td>
                <td class="mono">
                  {{ Number(it.cantidad).toFixed(it.permite_decimales ? 3 : 0) }} {{ it.unidad_venta_codigo }}
                </td>
                <td class="mono">
                  <div>{{ tasaStore.formatUsd(it.precio_final_usd) }}</div>
                  <div style="font-size: 0.72rem; color: var(--text-muted)">{{ tasaStore.formatVes(it.precio_final_ves) }}</div>
                </td>
                <td class="mono"><strong>{{ tasaStore.formatUsd(it.subtotal_usd) }}</strong></td>
                <td class="mono">{{ tasaStore.formatVes(it.subtotal_ves) }}</td>
                <td class="mono">
                  <span
                    :class="[
                      'badge',
                      !it.producto_activo
                        ? 'badge-danger'
                        : it.stock_suficiente
                          ? 'badge-usd'
                          : 'badge-amber'
                    ]"
                  >
                    {{
                      !it.producto_activo
                        ? 'Inactivo'
                        : Number(it.stock_disponible).toFixed(it.permite_decimales ? 3 : 0)
                    }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; border-top: 1px solid var(--border-color); padding-top: 0.9rem">
          <div>
            <div style="font-size: 0.78rem; color: var(--text-muted)">
              Tasa al cotizar: <strong class="mono">Bs. {{ Number(detallePresupuesto.tasa_aplicada).toFixed(4) }}</strong>
            </div>
            <div class="mono" style="font-size: 1.05rem; font-weight: 800">
              <span style="color: var(--usd-green)">{{ tasaStore.formatUsd(detallePresupuesto.total_usd) }}</span>
              <span style="margin: 0 0.45rem; color: var(--text-muted)">/</span>
              <span style="color: var(--ves-blue)">{{ tasaStore.formatVes(detallePresupuesto.total_ves) }}</span>
            </div>
          </div>

          <div style="display: flex; gap: 0.5rem">
            <button class="btn btn-outline" @click="detallePresupuesto = null">Cerrar</button>
            <button
              v-if="estadoEnVivo(detallePresupuesto) === 'ACTIVO'"
              class="btn btn-primary"
              :disabled="enviandoCodigo === detallePresupuesto.codigo"
              @click="enviarAFacturacion(detallePresupuesto)"
            >
              {{ enviandoCodigo === detallePresupuesto.codigo ? 'Enviando...' : '🧾 Enviar a Facturación (POS)' }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.resumen-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
  gap: 0.75rem;
  margin-bottom: 1rem;
}

.resumen-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 0.2rem;
  background: #ffffff;
  border: 1px solid var(--border-color);
  border-radius: 10px;
  padding: 0.8rem 1rem;
  cursor: pointer;
  transition: all 0.15s ease;
  text-align: left;
}

.resumen-card:hover {
  border-color: #94a3b8;
  transform: translateY(-1px);
}

.resumen-active {
  border-color: var(--amber-primary);
  box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.2);
}

.resumen-label {
  font-size: 0.76rem;
  font-weight: 600;
  color: var(--text-muted);
}

.resumen-val {
  font-size: 1.35rem;
  font-weight: 800;
}

.row-vencido {
  background: #fffafa;
}

.vigencia-sub {
  font-size: 0.72rem;
  margin-top: 0.2rem;
  color: var(--text-muted);
}

.vigencia-ok {
  color: var(--usd-green);
  font-weight: 600;
}

.vigencia-expired {
  color: var(--danger);
  font-weight: 700;
}

.estado-banner {
  display: flex;
  flex-direction: column;
  gap: 0.15rem;
  padding: 0.75rem 0.9rem;
  border-radius: 8px;
  margin-bottom: 0.95rem;
  font-size: 0.84rem;
}

.banner-vencido {
  background: var(--danger-bg);
  border: 1px solid #fecaca;
  color: #991b1b;
}

.banner-activo {
  background: var(--usd-bg);
  border: 1px solid #a7f3d0;
  color: #065f46;
}

.banner-facturado {
  background: var(--ves-bg);
  border: 1px solid #bfdbfe;
  color: #1e40af;
}
</style>
