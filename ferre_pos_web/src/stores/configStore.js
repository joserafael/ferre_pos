import { defineStore } from 'pinia'
import { ref } from 'vue'
import api from '@/services/api'

const DEFAULT_EMPRESA = {
  id: null,
  nombre_establecimiento: 'FERRETERÍA POS VENEZUELA',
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
  imprenta_api_token_configurado: false,
  impresora_spooler_url: 'http://127.0.0.1:8123',
  impresora_serial: '',
  igtf_activo: true,
  igtf_porcentaje: 3.0,
  limite_consumidor_final_ves: 0.0,
  updated_at: null
}

export const useConfigStore = defineStore('config', () => {
  const empresa = ref({ ...DEFAULT_EMPRESA })
  const cargando = ref(false)
  const guardando = ref(false)

  async function fetchEmpresa() {
    cargando.value = true
    try {
      const res = await api.get('/configuracion/empresa')
      if (res.data) {
        empresa.value = {
          ...DEFAULT_EMPRESA,
          ...res.data
        }
      }
      return empresa.value
    } catch {
      return empresa.value
    } finally {
      cargando.value = false
    }
  }

  async function actualizarEmpresa(payload) {
    guardando.value = true
    try {
      const res = await api.put('/configuracion/empresa', payload)
      if (res.data) {
        empresa.value = {
          ...DEFAULT_EMPRESA,
          ...res.data
        }
      }
      return res
    } finally {
      guardando.value = false
    }
  }

  async function probarConexionFiscal(payload) {
    return api.post('/configuracion/fiscal/probar', payload)
  }

  return {
    empresa,
    cargando,
    guardando,
    fetchEmpresa,
    actualizarEmpresa,
    probarConexionFiscal
  }
})
