<script setup>
import { reactive, ref, onMounted } from 'vue'
import { useConfigStore } from '@/stores/configStore'
import EmpresaFacturaHeader from '@/components/EmpresaFacturaHeader.vue'

const configStore = useConfigStore()

const form = reactive({
  nombre_establecimiento: '',
  razon_social: '',
  rif: '',
  direccion: '',
  email: '',
  whatsapp: '',
  modo_fiscal_activo: false,
  tipo_emision_default: 'NO_FISCAL',
  permitir_elegir_modo_pos: true,
  fiscal_sandbox: true,
  imprenta_proveedor: 'THE_FACTORY_HKA',
  imprenta_api_url: '',
  imprenta_api_token: '',
  impresora_spooler_url: 'http://127.0.0.1:8123',
  impresora_serial: '',
  igtf_activo: true,
  igtf_porcentaje: 3.0,
  limite_consumidor_final_ves: 0.0
})

const errorMsg = ref('')
const exitoMsg = ref('')
const probandoFiscal = ref(false)
const resultadoPruebaFiscal = ref(null)

function sincronizarFormulario() {
  const e = configStore.empresa
  form.nombre_establecimiento = e.nombre_establecimiento || ''
  form.razon_social = e.razon_social || ''
  form.rif = e.rif || ''
  form.direccion = e.direccion || ''
  form.email = e.email || ''
  form.whatsapp = e.whatsapp || ''
  form.modo_fiscal_activo = Boolean(e.modo_fiscal_activo)
  form.tipo_emision_default = e.tipo_emision_default || 'NO_FISCAL'
  form.permitir_elegir_modo_pos = e.permitir_elegir_modo_pos !== undefined ? Boolean(e.permitir_elegir_modo_pos) : true
  form.fiscal_sandbox = e.fiscal_sandbox !== undefined ? Boolean(e.fiscal_sandbox) : true
  form.imprenta_proveedor = e.imprenta_proveedor || 'THE_FACTORY_HKA'
  form.imprenta_api_url = e.imprenta_api_url || ''
  form.imprenta_api_token = ''
  form.impresora_spooler_url = e.impresora_spooler_url || 'http://127.0.0.1:8123'
  form.impresora_serial = e.impresora_serial || ''
  form.igtf_activo = e.igtf_activo !== undefined ? Boolean(e.igtf_activo) : true
  form.igtf_porcentaje = Number(e.igtf_porcentaje ?? 3.0)
  form.limite_consumidor_final_ves = Number(e.limite_consumidor_final_ves ?? 0.0)
}

onMounted(async () => {
  await configStore.fetchEmpresa()
  sincronizarFormulario()
})

async function guardarConfiguracion() {
  errorMsg.value = ''
  exitoMsg.value = ''

  try {
    const payload = {
      nombre_establecimiento: form.nombre_establecimiento.trim(),
      razon_social: form.razon_social.trim(),
      rif: form.rif.trim().toUpperCase(),
      direccion: form.direccion.trim(),
      email: form.email.trim(),
      whatsapp: form.whatsapp.trim(),
      modo_fiscal_activo: form.modo_fiscal_activo,
      tipo_emision_default: form.tipo_emision_default,
      permitir_elegir_modo_pos: form.permitir_elegir_modo_pos,
      fiscal_sandbox: form.fiscal_sandbox,
      imprenta_proveedor: form.imprenta_proveedor,
      imprenta_api_url: form.imprenta_api_url.trim(),
      impresora_spooler_url: form.impresora_spooler_url.trim(),
      impresora_serial: form.impresora_serial.trim().toUpperCase(),
      igtf_activo: form.igtf_activo,
      igtf_porcentaje: Number(form.igtf_porcentaje || 3.0),
      limite_consumidor_final_ves: Number(form.limite_consumidor_final_ves || 0)
    }
    if (form.imprenta_api_token.trim()) {
      payload.imprenta_api_token = form.imprenta_api_token.trim()
    }

    const res = await configStore.actualizarEmpresa(payload)
    sincronizarFormulario()
    exitoMsg.value = res.messages || 'Configuración del establecimiento guardada correctamente.'
  } catch (e) {
    errorMsg.value = e.message || 'No se pudo guardar la configuración.'
  }
}

async function probarConexion() {
  errorMsg.value = ''
  resultadoPruebaFiscal.value = null
  probandoFiscal.value = true
  try {
    const driver = form.tipo_emision_default === 'NO_FISCAL' ? 'IMPRENTA_DIGITAL' : form.tipo_emision_default
    const res = await configStore.probarConexionFiscal({
      tipo_emision: driver,
      fiscal_sandbox: form.fiscal_sandbox,
      imprenta_proveedor: form.imprenta_proveedor,
      imprenta_api_url: form.imprenta_api_url.trim(),
      imprenta_api_token: form.imprenta_api_token.trim() || undefined,
      impresora_spooler_url: form.impresora_spooler_url.trim(),
      impresora_serial: form.impresora_serial.trim().toUpperCase()
    })
    resultadoPruebaFiscal.value = res.data
  } catch (e) {
    resultadoPruebaFiscal.value = { ok: false, mensaje: e.message || 'No se pudo realizar la prueba.' }
  } finally {
    probandoFiscal.value = false
  }
}
</script>

<template>
  <div>
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem">
      <div>
        <h2 style="font-size: 1.35rem; font-weight: 800">Ajustes del Establecimiento</h2>
        <p style="color: var(--text-muted); font-size: 0.85rem">
          Configura los datos fiscales y de contacto que aparecerán en el encabezado de cada factura emitida.
        </p>
      </div>
    </div>

    <div v-if="errorMsg" class="badge badge-danger" style="width: 100%; padding: 0.7rem; margin-bottom: 1rem">
      {{ errorMsg }}
    </div>
    <div v-if="exitoMsg" class="badge badge-usd" style="width: 100%; padding: 0.7rem; margin-bottom: 1rem">
      ✓ {{ exitoMsg }}
    </div>

    <div class="config-grid">
      <div class="card">
        <h3 style="font-size: 1rem; font-weight: 700; margin-bottom: 1rem">Datos del Comercio</h3>

        <form @submit.prevent="guardarConfiguracion">
          <div class="form-group">
            <label class="form-label">Nombre del Establecimiento *</label>
            <input
              v-model="form.nombre_establecimiento"
              type="text"
              class="form-control"
              maxlength="150"
              placeholder="Ej. Ferretería La Bajadita"
              required
            />
          </div>

          <div class="grid-2">
            <div class="form-group">
              <label class="form-label">Razón Social *</label>
              <input
                v-model="form.razon_social"
                type="text"
                class="form-control"
                maxlength="180"
                placeholder="Ej. Inversiones La Bajadita, C.A."
                required
              />
            </div>

            <div class="form-group">
              <label class="form-label">RIF *</label>
              <input
                v-model="form.rif"
                type="text"
                class="form-control mono"
                maxlength="30"
                placeholder="Ej. J-12345678-9"
                required
              />
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Dirección Fiscal *</label>
            <textarea
              v-model="form.direccion"
              rows="2"
              class="form-control"
              maxlength="255"
              placeholder="Av. Principal, Local Nro. 4, Sector Centro, Valencia, Carabobo"
              required
            ></textarea>
          </div>

          <div class="grid-2">
            <div class="form-group">
              <label class="form-label">Email</label>
              <input
                v-model="form.email"
                type="email"
                class="form-control"
                maxlength="150"
                placeholder="contacto@ferreteria.com"
              />
            </div>

            <div class="form-group">
              <label class="form-label">WhatsApp</label>
              <input
                v-model="form.whatsapp"
                type="text"
                class="form-control mono"
                maxlength="30"
                placeholder="+58 412-1234567"
              />
            </div>
          </div>

          <hr style="border: none; border-top: 1px solid var(--border-color); margin: 1.25rem 0" />

          <!-- Sección Facturación Fiscal SENIAT -->
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem">
            <div>
              <h3 style="font-size: 1rem; font-weight: 800; margin-bottom: 0.15rem">
                🏛️ Facturación Fiscal SENIAT (Venezuela)
              </h3>
              <p style="font-size: 0.78rem; color: var(--text-muted); margin: 0">
                Soporte para Imprenta Digital (SNAT/2024/000102) e Impresora Fiscal (SNAT/2024/000121) con IGTF 3%.
              </p>
            </div>
            <label class="fiscal-toggle">
              <input v-model="form.modo_fiscal_activo" type="checkbox" />
              <span>{{ form.modo_fiscal_activo ? 'ACTIVO' : 'INACTIVO' }}</span>
            </label>
          </div>

          <div v-if="form.modo_fiscal_activo" class="fiscal-config-box">
            <div class="grid-2">
              <div class="form-group">
                <label class="form-label">Modo de Emisión por Defecto</label>
                <select v-model="form.tipo_emision_default" class="form-control">
                  <option value="NO_FISCAL">Nota de Entrega / No Fiscal</option>
                  <option value="IMPRENTA_DIGITAL">Imprenta Digital API (SNAT/2024/000102)</option>
                  <option value="IMPRESORA_FISCAL">Impresora Fiscal Local (SNAT/2024/000121)</option>
                </select>
              </div>

              <div class="form-group">
                <label class="form-label">Opciones de Operación</label>
                <div style="display: flex; flex-direction: column; gap: 0.4rem; padding-top: 0.25rem">
                  <label class="checkbox-inline">
                    <input v-model="form.permitir_elegir_modo_pos" type="checkbox" />
                    <span>Permitir elegir No Fiscal / Fiscal SENIAT por venta en POS</span>
                  </label>
                  <label class="checkbox-inline">
                    <input v-model="form.fiscal_sandbox" type="checkbox" />
                    <span>
                      Modo Sandbox / Simulador
                      <span class="badge badge-amber" style="margin-left: 0.25rem; font-size: 0.68rem">Pruebas</span>
                    </span>
                  </label>
                </div>
              </div>
            </div>

            <!-- Parámetros Imprenta Digital -->
            <div class="fiscal-subbox">
              <div style="font-size: 0.78rem; font-weight: 700; margin-bottom: 0.5rem">
                🌐 Configuración Imprenta Digital (API REST)
              </div>
              <div class="grid-2">
                <div class="form-group">
                  <label class="form-label">Proveedor Homologado</label>
                  <select v-model="form.imprenta_proveedor" class="form-control">
                    <option value="THE_FACTORY_HKA">The Factory HKA</option>
                    <option value="UNIDIGITAL">Unidigital</option>
                    <option value="CG_IMPRENTA">CG Imprenta</option>
                    <option value="GENERIC_REST">API REST Genérica</option>
                  </select>
                </div>

                <div class="form-group">
                  <label class="form-label">URL Base API</label>
                  <input
                    v-model="form.imprenta_api_url"
                    type="url"
                    class="form-control mono"
                    placeholder="https://api.imprentadigital.com/v1"
                  />
                </div>
              </div>

              <div class="form-group" style="margin-bottom: 0">
                <label class="form-label">
                  Token / API Key
                  <span
                    v-if="configStore.empresa.imprenta_api_token_configurado"
                    class="badge badge-usd"
                    style="margin-left: 0.35rem; font-size: 0.68rem"
                  >
                    ✓ Token guardado
                  </span>
                </label>
                <input
                  v-model="form.imprenta_api_token"
                  type="password"
                  class="form-control mono"
                  :placeholder="
                    configStore.empresa.imprenta_api_token_configurado
                      ? '•••••••• (dejar vacío para conservar el actual)'
                      : 'Pegue su Bearer Token de la Imprenta Digital'
                  "
                />
              </div>
            </div>

            <!-- Parámetros Impresora Fiscal -->
            <div class="fiscal-subbox">
              <div style="font-size: 0.78rem; font-weight: 700; margin-bottom: 0.5rem">
                🖨️ Configuración Impresora Fiscal (Spooler Local / SDK)
              </div>
              <div class="grid-2">
                <div class="form-group" style="margin-bottom: 0">
                  <label class="form-label">URL Spooler Local</label>
                  <input
                    v-model="form.impresora_spooler_url"
                    type="url"
                    class="form-control mono"
                    placeholder="http://127.0.0.1:8123"
                  />
                </div>

                <div class="form-group" style="margin-bottom: 0">
                  <label class="form-label">Serial Máquina Fiscal</label>
                  <input
                    v-model="form.impresora_serial"
                    type="text"
                    class="form-control mono"
                    maxlength="50"
                    placeholder="Ej. Z1B-0012345"
                  />
                </div>
              </div>
            </div>

            <!-- Reglas Tributarias IGTF y Consumidor Final -->
            <div class="grid-3" style="margin-top: 0.75rem">
              <div class="form-group" style="margin-bottom: 0">
                <label class="form-label">IGTF Divisas / Cripto</label>
                <label class="checkbox-inline" style="padding-top: 0.35rem">
                  <input v-model="form.igtf_activo" type="checkbox" />
                  <span>Cobrar IGTF en pagos USD</span>
                </label>
              </div>
              <div class="form-group" style="margin-bottom: 0">
                <label class="form-label">Alícuota IGTF (%)</label>
                <input
                  v-model="form.igtf_porcentaje"
                  type="number"
                  step="0.01"
                  min="0"
                  max="100"
                  class="form-control mono"
                  :disabled="!form.igtf_activo"
                />
              </div>
              <div class="form-group" style="margin-bottom: 0">
                <label class="form-label">Límite Consumidor Final (Bs.)</label>
                <input
                  v-model="form.limite_consumidor_final_ves"
                  type="number"
                  step="0.01"
                  min="0"
                  class="form-control mono"
                  placeholder="0.00 (siempre exigir RIF)"
                />
              </div>
            </div>

            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; margin-top: 0.85rem; flex-wrap: wrap">
              <button
                type="button"
                class="btn btn-dark btn-sm"
                :disabled="probandoFiscal"
                @click="probarConexion"
              >
                {{ probandoFiscal ? 'Probando...' : '🔌 Probar Conexión Fiscal' }}
              </button>
              <span
                v-if="resultadoPruebaFiscal"
                :class="['badge', resultadoPruebaFiscal.ok ? 'badge-usd' : 'badge-danger']"
                style="font-size: 0.76rem; padding: 0.35rem 0.65rem"
              >
                {{ resultadoPruebaFiscal.ok ? '✓' : '⚠️' }} {{ resultadoPruebaFiscal.mensaje }}
              </span>
            </div>
          </div>

          <div style="display: flex; justify-content: flex-end; gap: 0.6rem; margin-top: 0.9rem">
            <button
              type="button"
              class="btn btn-outline"
              :disabled="configStore.guardando"
              @click="sincronizarFormulario"
            >
              Restablecer
            </button>
            <button type="submit" class="btn btn-primary" :disabled="configStore.guardando || configStore.cargando">
              {{ configStore.guardando ? 'Guardando...' : '💾 Guardar Ajustes' }}
            </button>
          </div>
        </form>
      </div>

      <div class="card">
        <h3 style="font-size: 1rem; font-weight: 700; margin-bottom: 0.4rem">Vista Previa en Factura</h3>
        <p style="color: var(--text-muted); font-size: 0.8rem; margin-bottom: 1rem">
          Así se mostrará el encabezado del establecimiento en el comprobante del POS y en el detalle de facturas.
        </p>

        <div class="mono preview-ticket">
          <EmpresaFacturaHeader :empresa="form" />
          <hr style="border: none; border-top: 1px dashed #cbd5e1; margin: 0.65rem 0" />
          <div style="text-align: center; color: var(--text-muted); font-size: 0.78rem">
            Factura: <strong>FAC-000001</strong> · Tasa BCV · Detalle de Productos
          </div>
          <div
            v-if="form.modo_fiscal_activo"
            style="margin-top: 0.65rem; padding-top: 0.55rem; border-top: 1px dashed #cbd5e1; text-align: center; font-size: 0.74rem"
          >
            <span class="badge badge-usd" style="margin-right: 0.3rem">🏛️ MODO SENIAT ACTIVO</span>
            <span v-if="form.fiscal_sandbox" class="badge badge-amber">SANDBOX</span>
            <div style="margin-top: 0.35rem; color: var(--text-muted)">
              Modo: <strong>{{ form.tipo_emision_default }}</strong>
              <span v-if="form.igtf_activo"> · IGTF {{ Number(form.igtf_porcentaje).toFixed(2) }}% en divisas</span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.config-grid {
  display: grid;
  grid-template-columns: 1.45fr 1fr;
  gap: 1.25rem;
  align-items: start;
}

.preview-ticket {
  background: #f8fafc;
  padding: 1rem;
  border-radius: 8px;
  border: 1px dashed #cbd5e1;
  font-size: 0.82rem;
}

.fiscal-toggle {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.78rem;
  font-weight: 800;
  padding: 0.3rem 0.65rem;
  border-radius: 999px;
  background: #f1f5f9;
  border: 1px solid var(--border-color);
  cursor: pointer;
}

.fiscal-config-box {
  background: #f8fafc;
  border: 1px solid var(--border-color);
  border-radius: 8px;
  padding: 0.9rem;
}

.fiscal-subbox {
  background: #ffffff;
  border: 1px dashed #cbd5e1;
  border-radius: 8px;
  padding: 0.75rem;
  margin-top: 0.65rem;
}

.checkbox-inline {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.8rem;
  cursor: pointer;
}

@media (max-width: 960px) {
  .config-grid {
    grid-template-columns: 1fr;
  }
}
</style>
