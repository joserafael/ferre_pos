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
  whatsapp: ''
})

const errorMsg = ref('')
const exitoMsg = ref('')

function sincronizarFormulario() {
  form.nombre_establecimiento = configStore.empresa.nombre_establecimiento || ''
  form.razon_social = configStore.empresa.razon_social || ''
  form.rif = configStore.empresa.rif || ''
  form.direccion = configStore.empresa.direccion || ''
  form.email = configStore.empresa.email || ''
  form.whatsapp = configStore.empresa.whatsapp || ''
}

onMounted(async () => {
  await configStore.fetchEmpresa()
  sincronizarFormulario()
})

async function guardarConfiguracion() {
  errorMsg.value = ''
  exitoMsg.value = ''

  try {
    const res = await configStore.actualizarEmpresa({
      nombre_establecimiento: form.nombre_establecimiento.trim(),
      razon_social: form.razon_social.trim(),
      rif: form.rif.trim().toUpperCase(),
      direccion: form.direccion.trim(),
      email: form.email.trim(),
      whatsapp: form.whatsapp.trim()
    })
    sincronizarFormulario()
    exitoMsg.value = res.messages || 'Configuración del establecimiento guardada correctamente.'
  } catch (e) {
    errorMsg.value = e.message || 'No se pudo guardar la configuración.'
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

          <div style="display: flex; justify-content: flex-end; gap: 0.6rem; margin-top: 0.5rem">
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

@media (max-width: 960px) {
  .config-grid {
    grid-template-columns: 1fr;
  }
}
</style>
