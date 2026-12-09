import axios from 'axios'

const publicApi = axios.create({
  baseURL: import.meta.env.VITE_API_URL || '/api',
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json'
  }
})

publicApi.interceptors.response.use(
  (response) => response.data,
  (error) => {
    const msg =
      error.response?.data?.messages ||
      error.message ||
      'Error de comunicación con el servidor.'
    return Promise.reject(new Error(msg))
  }
)

export default {
  getInfo() {
    return publicApi.get('/publico/asistente/info')
  },
  enviarMensaje(mensaje, sessionId = null) {
    return publicApi.post('/publico/asistente/chat', {
      mensaje,
      session_id: sessionId || undefined
    })
  },
  generarVoz(texto) {
    return publicApi.post('/publico/asistente/voz', { texto })
  },
  reiniciar(sessionId = null) {
    return publicApi.post('/publico/asistente/reiniciar', {
      session_id: sessionId || undefined
    })
  }
}
