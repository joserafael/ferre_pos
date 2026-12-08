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

  return {
    empresa,
    cargando,
    guardando,
    fetchEmpresa,
    actualizarEmpresa
  }
})
