<template>
  <div class="ai-page">
    <div class="ai-shell">
      <header class="ai-header">
        <div class="ai-brand">
          <div class="ai-avatar-brand">IA</div>
          <div>
            <h1>{{ empresa.nombre || 'Asistente FerrePOS' }}</h1>
            <p class="ai-subtitle">
              Consulta precios en tiempo real y arma tu presupuesto en USD y Bs.
            </p>
          </div>
        </div>

        <div class="ai-header-actions">
          <div v-if="tasaCambio.tasa_ves > 0" class="ai-rate-pill">
            <span class="dot"></span>
            <span>Tasa: <strong>Bs. {{ formatNumber(tasaCambio.tasa_ves) }}</strong></span>
          </div>
          <button
            v-if="soportaVozSalida"
            type="button"
            :class="['btn', vozAutomatica ? 'btn-voice-on' : 'btn-outline-light']"
            :title="vozAutomatica ? 'Desactivar lectura automática en voz' : 'Activar lectura automática en voz'"
            @click="toggleVozAutomatica"
          >
            {{ vozAutomatica ? '🔊 Voz: ON' : '🔇 Voz: OFF' }}
          </button>
          <button
            type="button"
            class="btn btn-outline-light"
            :disabled="loading"
            @click="reiniciarConversacion"
          >
            Nueva consulta
          </button>
        </div>
      </header>

      <div v-if="!habilitado && infoCargada" class="ai-banner-warning">
        El asistente virtual no está habilitado en este momento. Verifica la configuración de <code>GEMINI_API_KEY</code> en el servidor.
      </div>

      <main ref="messagesRef" class="ai-messages">
        <div
          v-for="(msg, idx) in mensajes"
          :key="idx"
          :class="['ai-row', msg.role === 'user' ? 'ai-row-user' : 'ai-row-bot']"
        >
          <div :class="['ai-bubble', msg.role === 'user' ? 'ai-bubble-user' : 'ai-bubble-bot']">
            <div v-if="msg.role === 'bot'" class="ai-text ai-md" v-html="renderMarkdown(msg.text)"></div>
            <div v-else class="ai-text">{{ msg.text }}</div>

            <div v-if="msg.role === 'bot'" class="ai-msg-audio-bar">
              <button
                type="button"
                class="ai-speak-btn"
                :disabled="cargandoVozIdx === idx"
                @click="hablandoIdx === idx ? detenerVoz() : leerMensaje(msg.text, idx)"
              >
                <template v-if="cargandoVozIdx === idx">⏳ Generando voz...</template>
                <template v-else-if="hablandoIdx === idx">⏹ Detener voz</template>
                <template v-else>🔊 Escuchar</template>
              </button>
            </div>

            <div v-if="msg.presupuesto" class="ai-quote-card">
              <div class="ai-quote-top">
                <div>
                  <span class="ai-quote-label">Presupuesto oficial (24h)</span>
                  <div class="ai-quote-code mono">{{ msg.presupuesto.codigo }}</div>
                </div>
                <button
                  type="button"
                  class="btn btn-sm btn-copy"
                  @click="copiarCodigo(msg.presupuesto.codigo)"
                >
                  {{ codigoCopiado === msg.presupuesto.codigo ? 'Copiado' : 'Copiar código' }}
                </button>
              </div>

              <div class="ai-quote-items">
                <div
                  v-for="item in msg.presupuesto.items"
                  :key="item.producto_id"
                  class="ai-quote-item"
                >
                  <div class="ai-quote-item-name">
                    <strong>{{ item.cantidad }} {{ item.unidad_venta_codigo }}</strong>
                    <span>{{ item.nombre }}</span>
                  </div>
                  <div class="ai-quote-item-price mono">
                    <span class="usd">${{ formatNumber(item.subtotal_usd) }}</span>
                    <span class="ves">Bs. {{ formatNumber(item.subtotal_ves) }}</span>
                  </div>
                </div>
              </div>

              <div class="ai-quote-totals">
                <div class="total-box total-usd">
                  <span>Total USD</span>
                  <strong class="mono">${{ formatNumber(msg.presupuesto.total_usd) }}</strong>
                </div>
                <div class="total-box total-ves">
                  <span>Total Bolívares</span>
                  <strong class="mono">Bs. {{ formatNumber(msg.presupuesto.total_ves) }}</strong>
                </div>
              </div>

              <div class="ai-quote-footer">
                <small>Presenta el código <strong>{{ msg.presupuesto.codigo }}</strong> en caja para facturar.</small>
                <a
                  v-if="whatsappLink(msg.presupuesto)"
                  :href="whatsappLink(msg.presupuesto)"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="btn btn-sm btn-whatsapp"
                >
                  Enviar por WhatsApp
                </a>
              </div>
            </div>
          </div>
        </div>

        <div v-if="loading" class="ai-row ai-row-bot">
          <div class="ai-bubble ai-bubble-bot ai-typing">
            <span></span><span></span><span></span>
            <small>Consultando inventario y precios...</small>
          </div>
        </div>
      </main>

      <div v-if="mensajes.length <= 1" class="ai-suggestions">
        <button
          v-for="s in sugerencias"
          :key="s"
          type="button"
          class="ai-chip"
          :disabled="loading || !habilitado"
          @click="enviarSugerencia(s)"
        >
          {{ s }}
        </button>
      </div>

      <div v-if="modoConversacionVoz" class="ai-voice-live-bar">
        <span class="live-dot"></span>
        <span v-if="loading">Consultando inventario...</span>
        <span v-else-if="cargandoVozIdx !== -1 || hablandoIdx !== -1">
          Hablando... <strong>puedes hablar para interrumpirme</strong> o decir <strong>"parar la conversación"</strong>.
        </span>
        <span v-else-if="escuchando">Escuchando... habla normalmente. Di <strong>"parar la conversación"</strong> para terminar.</span>
        <span v-else>Modo voz activo. Di <strong>"parar la conversación"</strong> para terminar.</span>
        <div class="ai-live-actions">
          <button
            v-if="hablandoIdx !== -1 || cargandoVozIdx !== -1"
            type="button"
            class="ai-interrupt-live-btn"
            @click="interrumpirAsistente"
          >
            ✋ Interrumpir
          </button>
          <button type="button" class="ai-stop-live-btn" @click="detenerModoConversacion">
            Detener
          </button>
        </div>
      </div>

      <div v-if="avisoVoz" class="ai-voice-notice">
        {{ avisoVoz }}
      </div>

      <form class="ai-input-bar" @submit.prevent="enviar(false)">
        <button
          v-if="soportaMicrofono"
          type="button"
          :class="['btn', 'ai-mic-btn', modoConversacionVoz ? 'ai-mic-active' : 'btn-mic-idle']"
          :disabled="!habilitado"
          :title="modoConversacionVoz ? 'Detener conversación por voz' : 'Iniciar conversación continua por voz'"
          @click="toggleMicrofono"
        >
          {{ modoConversacionVoz ? '⏹ Parar' : '🎤' }}
        </button>
        <input
          v-model="textoInput"
          type="text"
          class="ai-input"
          maxlength="600"
          :disabled="loading || !habilitado"
          :placeholder="escuchando ? 'Habla ahora... te estoy escuchando' : 'Ej: ¿Cuánto cuesta el cemento? o Necesito 3 tubos PVC y 10m de cable #12'"
        />
        <button
          type="submit"
          class="btn btn-primary ai-send-btn"
          :disabled="loading || !habilitado || !textoInput.trim()"
        >
          Enviar
        </button>
      </form>
    </div>
  </div>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import asistenteService from '@/services/asistenteService'

const STORAGE_SESSION_KEY = 'ferrepos_ai_session_id'

const SpeechRecognitionApi =
  typeof window !== 'undefined'
    ? window.SpeechRecognition || window.webkitSpeechRecognition || null
    : null

const soportaMicrofono = Boolean(SpeechRecognitionApi)
const soportaVozSalida = true
const soportaSpeechFallback =
  typeof window !== 'undefined' && 'speechSynthesis' in window

const infoCargada = ref(false)
const habilitado = ref(true)
const loading = ref(false)
const textoInput = ref('')
const sessionId = ref(localStorage.getItem(STORAGE_SESSION_KEY) || '')
const codigoCopiado = ref('')
const messagesRef = ref(null)

// Estado de audio/voz
const modoConversacionVoz = ref(false)
const escuchando = ref(false)
const vozAutomatica = ref(false)
const hablandoIdx = ref(-1)
const cargandoVozIdx = ref(-1)
const avisoVoz = ref('')
let recognition = null
let textoDictadoFinal = ''
let audioActual = null
let textoActualVozNormalizado = ''
let reinicioMicTimer = null

const empresa = ref({
  nombre: 'FerrePOS',
  direccion: '',
  whatsapp: ''
})

const tasaCambio = ref({
  tasa_ves: 0,
  fuente: 'BCV Oficial'
})

const sugerencias = [
  '¿Qué categorías de productos tienen?',
  '¿Qué productos de electricidad tienen disponibles?',
  'Quiero armar un presupuesto'
]

const mensajes = ref([
  {
    role: 'bot',
    text: '¡Hola! Soy tu asistente virtual de ferretería. Escríbeme qué materiales buscas y te doy los precios reales en USD y Bolívares o te armo tu presupuesto al instante.'
  }
])

function formatNumber(val) {
  return Number(val || 0).toLocaleString('es-VE', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  })
}

function escapeHtml(str) {
  return String(str || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
}

function formatInlineMarkdown(escapedText) {
  return escapedText
    .replace(/`([^`]+)`/g, '<code class="ai-md-code">$1</code>')
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
    .replace(/__([^_]+)__/g, '<strong>$1</strong>')
    .replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>')
}

function renderMarkdown(texto) {
  const safe = escapeHtml(texto).replace(/\r\n?/g, '\n')
  const lines = safe.split('\n')
  const html = []
  let listType = null // 'ul' | 'ol' | null
  let paragraphLines = []

  const flushParagraph = () => {
    if (!paragraphLines.length) return
    html.push(`<p>${paragraphLines.map(formatInlineMarkdown).join('<br>')}</p>`)
    paragraphLines = []
  }

  const closeList = () => {
    if (!listType) return
    html.push(`</${listType}>`)
    listType = null
  }

  for (const rawLine of lines) {
    const trimmed = rawLine.trim()

    if (trimmed === '') {
      flushParagraph()
      closeList()
      continue
    }

    // Separadores horizontales (--- o ***)
    if (/^[-*_]{3,}$/.test(trimmed)) {
      flushParagraph()
      closeList()
      html.push('<hr class="ai-md-hr">')
      continue
    }

    // Encabezados (#, ##, ###, ####)
    const headingMatch = trimmed.match(/^#{1,6}\s+(.+)$/)
    if (headingMatch) {
      flushParagraph()
      closeList()
      html.push(`<h4 class="ai-md-h">${formatInlineMarkdown(headingMatch[1])}</h4>`)
      continue
    }

    // Lista con viñetas (* , - , • )
    const ulMatch = trimmed.match(/^(?:[-*•])\s+(.+)$/)
    if (ulMatch) {
      flushParagraph()
      if (listType !== 'ul') {
        closeList()
        html.push('<ul>')
        listType = 'ul'
      }
      html.push(`<li>${formatInlineMarkdown(ulMatch[1])}</li>`)
      continue
    }

    // Lista numerada (1. , 2. )
    const olMatch = trimmed.match(/^\d+[.)]\s+(.+)$/)
    if (olMatch) {
      flushParagraph()
      if (listType !== 'ol') {
        closeList()
        html.push('<ol>')
        listType = 'ol'
      }
      html.push(`<li>${formatInlineMarkdown(olMatch[1])}</li>`)
      continue
    }

    closeList()
    paragraphLines.push(trimmed)
  }

  flushParagraph()
  closeList()

  return html.join('')
}

async function scrollToBottom() {
  await nextTick()
  if (messagesRef.value) {
    messagesRef.value.scrollTop = messagesRef.value.scrollHeight
  }
}

async function cargarInfo() {
  try {
    const res = await asistenteService.getInfo()
    const data = res?.data || {}
    habilitado.value = Boolean(data.habilitado)
    if (data.empresa) {
      empresa.value = data.empresa
    }
    if (data.tasa_cambio) {
      tasaCambio.value = data.tasa_cambio
    }
  } catch {
    habilitado.value = false
  } finally {
    infoCargada.value = true
  }
}

async function enviar(enviadoPorVoz = false) {
  const texto = textoInput.value.trim()
  if (!texto || loading.value || !habilitado.value) return

  detenerVoz()
  avisoVoz.value = ''

  mensajes.value.push({ role: 'user', text: texto })
  textoInput.value = ''
  loading.value = true
  await scrollToBottom()

  try {
    const res = await asistenteService.enviarMensaje(texto, sessionId.value)
    const data = res?.data || {}

    if (data.session_id) {
      sessionId.value = data.session_id
      localStorage.setItem(STORAGE_SESSION_KEY, data.session_id)
    }

    if (data.tasa_cambio) {
      tasaCambio.value = data.tasa_cambio
    }

    const respuestaTexto = data.respuesta || 'No recibí respuesta del asistente.'
    mensajes.value.push({
      role: 'bot',
      text: respuestaTexto,
      presupuesto: data.presupuesto || null
    })

    const nuevoIdx = mensajes.value.length - 1
    // Regla: si el cliente habló por micrófono o activó Voz ON, responde en voz automáticamente
    if (soportaVozSalida && (enviadoPorVoz || vozAutomatica.value)) {
      leerMensaje(respuestaTexto, nuevoIdx)
    } else if (modoConversacionVoz.value) {
      programarEscuchaContinua()
    }
  } catch (err) {
    mensajes.value.push({
      role: 'bot',
      text: err.message || 'No se pudo procesar tu consulta en este momento.'
    })
    if (modoConversacionVoz.value) {
      programarEscuchaContinua(800)
    }
  } finally {
    loading.value = false
    await scrollToBottom()
  }
}

function limpiarTextoParaVoz(texto) {
  return String(texto || '')
    .replace(/\*\*/g, '')
    .replace(/[#*_`]/g, '')
    .replace(/\bBs\.?\s*/gi, 'bolívares ')
    .replace(/\$([0-9]+(?:[.,][0-9]+)?)/g, '$1 dólares')
    .replace(/\n+/g, '. ')
    .replace(/\s+/g, ' ')
    .trim()
}

function seleccionarVozEspanol() {
  if (!soportaSpeechFallback) return null
  const voces = window.speechSynthesis.getVoices()
  if (!voces || !voces.length) return null

  const preferencias = ['es-VE', 'es-419', 'es-CO', 'es-MX', 'es-US', 'es-ES']
  for (const lang of preferencias) {
    const match = voces.find((v) => v.lang?.toLowerCase().startsWith(lang.toLowerCase()))
    if (match) return match
  }
  return voces.find((v) => v.lang?.toLowerCase().startsWith('es')) || null
}

function detenerVoz() {
  if (audioActual) {
    try {
      audioActual.pause()
      audioActual.currentTime = 0
    } catch {
      // ignore
    }
    audioActual = null
  }
  if (soportaSpeechFallback) {
    window.speechSynthesis.cancel()
  }
  textoActualVozNormalizado = ''
  hablandoIdx.value = -1
  cargandoVozIdx.value = -1
}

function interrumpirAsistente() {
  detenerVoz()
  if (modoConversacionVoz.value && !escuchando.value) {
    iniciarEscucha(false)
  }
}

function normalizarTexto(texto) {
  return String(texto || '')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[.,!?¡¿*#`"']/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
}

function esEcoDelAsistente(textoCapturado) {
  if (!textoActualVozNormalizado) return false
  const limpio = normalizarTexto(textoCapturado)
  if (!limpio) return true

  // Comandos explícitos del usuario nunca se consideran eco
  if (esComandoPararVoz(limpio) || esComandoInterrumpir(limpio)) {
    return false
  }

  // Si la frase capturada aparece literalmente dentro de lo que el asistente está leyendo, es eco
  if (limpio.length >= 4 && textoActualVozNormalizado.includes(limpio)) {
    return true
  }

  // Verificar solapamiento de palabras para descartar eco parcial del altavoz
  const palabras = limpio.split(' ').filter((w) => w.length >= 3)
  if (palabras.length >= 2) {
    const coincidencias = palabras.filter((w) => textoActualVozNormalizado.includes(w)).length
    if (coincidencias / palabras.length >= 0.75) {
      return true
    }
  }

  return false
}

function esComandoInterrumpir(texto) {
  const normalizado = normalizarTexto(texto)
  return /^(espera|un momento|un segundo|para|detente|silencio|callate|ya|basta|interrumpir|escuchame)$/.test(
    normalizado
  )
}

function esComandoPararVoz(texto) {
  const normalizado = normalizarTexto(texto)

  const patrones = [
    /\b(parar|para|detener|deten|terminar|termina|finalizar|finaliza|cerrar|cierra)\s+(la\s+)?(conversacion|charla|llamada|voz|asistente)\b/,
    /\b(dejar|deja)\s+de\s+escuchar\b/,
    /\b(apagar|apaga|desactivar|desactiva)\s+(el\s+)?microfono\b/,
    /^(parar|detener|stop|silencio|chao|adios|hasta luego)$/
  ]

  return patrones.some((rx) => rx.test(normalizado))
}

function limpiarTimerEscucha() {
  if (reinicioMicTimer) {
    clearTimeout(reinicioMicTimer)
    reinicioMicTimer = null
  }
}

function detenerMicrofonoSolo() {
  limpiarTimerEscucha()
  if (recognition) {
    try {
      recognition.onend = null
      recognition.onerror = null
      recognition.abort()
    } catch {
      // ignore
    }
    recognition = null
  }
  escuchando.value = false
}

function detenerModoConversacion() {
  modoConversacionVoz.value = false
  detenerMicrofonoSolo()
  detenerVoz()
  avisoVoz.value = ''
}

function programarEscuchaContinua(delayMs = 300, permitirMientrasHabla = false) {
  limpiarTimerEscucha()
  if (!modoConversacionVoz.value || !soportaMicrofono || !habilitado.value) return
  reinicioMicTimer = setTimeout(() => {
    reinicioMicTimer = null
    const ocupadoHablando = !permitirMientrasHabla && (hablandoIdx.value !== -1 || cargandoVozIdx.value !== -1)
    if (
      modoConversacionVoz.value &&
      !loading.value &&
      !ocupadoHablando &&
      !escuchando.value
    ) {
      iniciarEscucha(false)
    }
  }, delayMs)
}

function reproducirAudioUrl(url, idx, textoOriginal = '') {
  const audio = new Audio(url)
  audioActual = audio
  textoActualVozNormalizado = normalizarTexto(limpiarTextoParaVoz(textoOriginal))

  audio.onplay = () => {
    hablandoIdx.value = idx
    // Activar escucha en paralelo para permitir interrumpir al asistente mientras habla
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(250, true)
    }
  }
  audio.onended = () => {
    if (hablandoIdx.value === idx) hablandoIdx.value = -1
    if (audioActual === audio) {
      audioActual = null
      textoActualVozNormalizado = ''
    }
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(250, false)
    }
  }
  audio.onerror = () => {
    if (hablandoIdx.value === idx) hablandoIdx.value = -1
    if (audioActual === audio) {
      audioActual = null
      textoActualVozNormalizado = ''
    }
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(350, false)
    }
  }

  hablandoIdx.value = idx
  audio.play().catch(() => {
    if (hablandoIdx.value === idx) hablandoIdx.value = -1
    textoActualVozNormalizado = ''
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(350, false)
    }
  })
}

function leerConFallbackNavegador(texto, idx) {
  if (!soportaSpeechFallback) {
    if (modoConversacionVoz.value) programarEscuchaContinua(350, false)
    return
  }
  const limpio = limpiarTextoParaVoz(texto)
  if (!limpio) {
    if (modoConversacionVoz.value) programarEscuchaContinua(350, false)
    return
  }

  textoActualVozNormalizado = normalizarTexto(limpio)
  const utterance = new SpeechSynthesisUtterance(limpio)
  const voz = seleccionarVozEspanol()
  if (voz) {
    utterance.voice = voz
    utterance.lang = voz.lang
  } else {
    utterance.lang = 'es-VE'
  }
  utterance.rate = 1.02

  utterance.onstart = () => {
    hablandoIdx.value = idx
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(250, true)
    }
  }
  utterance.onend = () => {
    if (hablandoIdx.value === idx) hablandoIdx.value = -1
    textoActualVozNormalizado = ''
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(250, false)
    }
  }
  utterance.onerror = () => {
    if (hablandoIdx.value === idx) hablandoIdx.value = -1
    textoActualVozNormalizado = ''
    if (modoConversacionVoz.value && !escuchando.value) {
      programarEscuchaContinua(350, false)
    }
  }

  hablandoIdx.value = idx
  window.speechSynthesis.speak(utterance)
}

async function leerMensaje(texto, idx) {
  detenerVoz()
  const msg = mensajes.value[idx]

  // Si ya generamos el audio neuronal para este mensaje, reproducirlo al instante
  if (msg?.audioUrl) {
    reproducirAudioUrl(msg.audioUrl, idx, texto)
    return
  }

  cargandoVozIdx.value = idx
  try {
    const res = await asistenteService.generarVoz(texto)
    const data = res?.data || {}
    if (!data.audio_base64) {
      throw new Error('Sin audio')
    }

    const mime = data.mime_type || 'audio/wav'
    const audioUrl = `data:${mime};base64,${data.audio_base64}`
    if (msg) {
      msg.audioUrl = audioUrl
    }

    // Verificar que el usuario no canceló mientras cargaba
    if (cargandoVozIdx.value === idx) {
      cargandoVozIdx.value = -1
      reproducirAudioUrl(audioUrl, idx, texto)
    }
  } catch {
    if (cargandoVozIdx.value === idx) {
      cargandoVozIdx.value = -1
      leerConFallbackNavegador(texto, idx)
    }
  }
}

function toggleVozAutomatica() {
  vozAutomatica.value = !vozAutomatica.value
  if (!vozAutomatica.value) {
    detenerVoz()
  }
}

function toggleMicrofono() {
  if (!soportaMicrofono || !habilitado.value) return

  if (modoConversacionVoz.value) {
    detenerModoConversacion()
    return
  }

  modoConversacionVoz.value = true
  avisoVoz.value = ''
  iniciarEscucha()
}

function iniciarEscucha(cortarAudioActual = true) {
  if (!soportaMicrofono || !habilitado.value || !modoConversacionVoz.value) return

  detenerMicrofonoSolo()
  if (cortarAudioActual) {
    detenerVoz()
  }
  textoDictadoFinal = ''

  try {
    recognition = new SpeechRecognitionApi()
    recognition.lang = 'es-VE'
    recognition.continuous = false
    recognition.interimResults = true
    recognition.maxAlternatives = 1

    recognition.onstart = () => {
      escuchando.value = true
    }

    recognition.onresult = (event) => {
      let interim = ''
      let finalText = ''
      for (let i = 0; i < event.results.length; i++) {
        const transcript = event.results[i][0]?.transcript || ''
        if (event.results[i].isFinal) {
          finalText += transcript
        } else {
          interim += transcript
        }
      }

      const capturado = (finalText || interim).trim()
      if (!capturado) return

      // Si el asistente está hablando, permitir interrupción real (barge-in) ignorando eco propio
      if (hablandoIdx.value !== -1 || cargandoVozIdx.value !== -1) {
        if (esEcoDelAsistente(capturado)) {
          return
        }
        // El usuario habló algo distinto al audio del asistente: interrumpir inmediatamente
        detenerVoz()
      }

      if (finalText.trim()) {
        textoDictadoFinal = finalText.trim()
      }
      textoInput.value = capturado
    }

    recognition.onerror = (event) => {
      escuchando.value = false
      if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
        modoConversacionVoz.value = false
        avisoVoz.value = 'Permiso de micrófono denegado. Habilítalo en tu navegador para hablar con el asistente.'
      } else if (event.error === 'no-speech') {
        if (modoConversacionVoz.value) {
          programarEscuchaContinua(350, true)
        }
      } else if (event.error !== 'aborted') {
        avisoVoz.value = 'Hubo una pausa en el micrófono. Reintentando escucha...'
        if (modoConversacionVoz.value) {
          programarEscuchaContinua(700, true)
        }
      }
    }

    recognition.onend = () => {
      escuchando.value = false
      const mensajeVoz = (textoDictadoFinal || textoInput.value).trim()
      textoDictadoFinal = ''

      if (!modoConversacionVoz.value) {
        return
      }

      if (mensajeVoz) {
        textoInput.value = ''

        // Si por eco residual solo se captó texto del asistente, ignorar y seguir escuchando
        if ((hablandoIdx.value !== -1 || textoActualVozNormalizado) && esEcoDelAsistente(mensajeVoz)) {
          programarEscuchaContinua(300, true)
          return
        }

        if (esComandoPararVoz(mensajeVoz)) {
          modoConversacionVoz.value = false
          avisoVoz.value = ''
          detenerVoz()
          mensajes.value.push({ role: 'user', text: mensajeVoz })
          const despedida = 'Perfecto, detuve la conversación por voz. Cuando necesites hablar de nuevo, solo presiona el micrófono.'
          mensajes.value.push({ role: 'bot', text: despedida })
          scrollToBottom()
          leerMensaje(despedida, mensajes.value.length - 1)
          return
        }

        // Si solo dijo "espera" / "detente", silenciamos al asistente y quedamos escuchando su siguiente frase
        if (esComandoInterrumpir(mensajeVoz)) {
          detenerVoz()
          programarEscuchaContinua(200, false)
          return
        }

        textoInput.value = mensajeVoz
        enviar(true)
      } else {
        programarEscuchaContinua(300, true)
      }
    }

    recognition.start()
  } catch {
    escuchando.value = false
    modoConversacionVoz.value = false
    avisoVoz.value = 'No se pudo iniciar el micrófono en este navegador.'
  }
}

function enviarSugerencia(texto) {
  textoInput.value = texto
  enviar(false)
}

async function reiniciarConversacion() {
  detenerModoConversacion()
  try {
    const res = await asistenteService.reiniciar(sessionId.value)
    const nuevoId = res?.data?.session_id || ''
    sessionId.value = nuevoId
    if (nuevoId) {
      localStorage.setItem(STORAGE_SESSION_KEY, nuevoId)
    } else {
      localStorage.removeItem(STORAGE_SESSION_KEY)
    }
  } catch {
    localStorage.removeItem(STORAGE_SESSION_KEY)
    sessionId.value = ''
  }

  mensajes.value = [
    {
      role: 'bot',
      text: '¡Conversación reiniciada! ¿Qué productos o presupuesto necesitas cotizar hoy?'
    }
  ]
}

async function copiarCodigo(codigo) {
  try {
    await navigator.clipboard.writeText(codigo)
    codigoCopiado.value = codigo
    setTimeout(() => {
      if (codigoCopiado.value === codigo) codigoCopiado.value = ''
    }, 2000)
  } catch {
    // Fallback silencioso
  }
}

function whatsappLink(presupuesto) {
  const raw = String(empresa.value.whatsapp || '').replace(/\D/g, '')
  if (!raw) return ''
  const texto = `Hola, generé el presupuesto #${presupuesto.codigo} por $${formatNumber(presupuesto.total_usd)} (Bs. ${formatNumber(presupuesto.total_ves)}) en el asistente web.`
  return `https://wa.me/${raw}?text=${encodeURIComponent(texto)}`
}

onMounted(() => {
  cargarInfo()
  if (soportaSpeechFallback) {
    // Precarga lista de voces de respaldo del navegador
    window.speechSynthesis.getVoices()
  }
})

onBeforeUnmount(() => {
  detenerModoConversacion()
})
</script>

<style scoped>
.ai-page {
  min-height: 100vh;
  background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
}

.ai-shell {
  width: 100%;
  max-width: 860px;
  height: min(88vh, 780px);
  background: var(--bg-card);
  border-radius: 16px;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.ai-header {
  background: #0f172a;
  color: #ffffff;
  padding: 1rem 1.25rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  flex-wrap: wrap;
  border-bottom: 3px solid var(--amber-primary);
}

.ai-brand {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.ai-avatar-brand {
  width: 42px;
  height: 42px;
  border-radius: 10px;
  background: var(--amber-primary);
  color: #0f172a;
  font-weight: 800;
  font-size: 1rem;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.ai-header h1 {
  font-size: 1.05rem;
  font-weight: 700;
  margin: 0;
}

.ai-subtitle {
  font-size: 0.78rem;
  color: #cbd5e1;
  margin-top: 2px;
}

.ai-header-actions {
  display: flex;
  align-items: center;
  gap: 0.65rem;
}

.ai-rate-pill {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  background: rgba(255, 255, 255, 0.1);
  padding: 0.35rem 0.75rem;
  border-radius: 999px;
  font-size: 0.8rem;
}

.ai-rate-pill .dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #10b981;
}

.btn-outline-light {
  background: transparent;
  color: #e2e8f0;
  border: 1px solid rgba(255, 255, 255, 0.25);
  padding: 0.4rem 0.75rem;
  font-size: 0.8rem;
}

.btn-outline-light:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.12);
}

.btn-voice-on {
  background: #10b981;
  color: #ffffff;
  border: 1px solid #10b981;
  padding: 0.4rem 0.75rem;
  font-size: 0.8rem;
}

.btn-voice-on:hover:not(:disabled) {
  background: #059669;
}

.ai-msg-audio-bar {
  margin-top: 0.45rem;
  display: flex;
  justify-content: flex-end;
}

.ai-speak-btn {
  background: transparent;
  border: 1px solid var(--border-color);
  color: var(--text-muted);
  border-radius: 999px;
  padding: 0.2rem 0.6rem;
  font-size: 0.74rem;
  cursor: pointer;
  transition: all 0.15s ease;
}

.ai-speak-btn:hover {
  border-color: var(--amber-primary);
  color: #0f172a;
  background: var(--amber-light);
}

.ai-voice-live-bar {
  padding: 0.5rem 1.25rem;
  background: #fef3c7;
  color: #78350f;
  font-size: 0.82rem;
  border-top: 1px solid #fcd34d;
  display: flex;
  align-items: center;
  gap: 0.55rem;
}

.ai-voice-live-bar .live-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  background: #dc2626;
  flex-shrink: 0;
  animation: micPulse 1.1s infinite;
}

.ai-live-actions {
  margin-left: auto;
  display: flex;
  align-items: center;
  gap: 0.45rem;
}

.ai-interrupt-live-btn {
  background: #0f172a;
  color: #ffffff;
  border: none;
  border-radius: 6px;
  padding: 0.25rem 0.65rem;
  font-size: 0.76rem;
  font-weight: 600;
  cursor: pointer;
}

.ai-interrupt-live-btn:hover {
  background: #1e293b;
}

.ai-stop-live-btn {
  background: #dc2626;
  color: #ffffff;
  border: none;
  border-radius: 6px;
  padding: 0.25rem 0.65rem;
  font-size: 0.76rem;
  font-weight: 600;
  cursor: pointer;
}

.ai-stop-live-btn:hover {
  background: #b91c1c;
}

.ai-voice-notice {
  padding: 0.45rem 1.25rem;
  background: #fef2f2;
  color: #b91c1c;
  font-size: 0.8rem;
  border-top: 1px solid #fecaca;
}

.ai-mic-btn {
  padding: 0.7rem 0.9rem;
  border-radius: 10px;
  flex-shrink: 0;
}

.btn-mic-idle {
  background: #f1f5f9;
  color: #0f172a;
  border: 1px solid #cbd5e1;
}

.btn-mic-idle:hover:not(:disabled) {
  background: #e2e8f0;
}

.ai-mic-active {
  background: #dc2626;
  color: #ffffff;
  border: 1px solid #dc2626;
  animation: micPulse 1.1s infinite;
}

@keyframes micPulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.45); }
  50% { box-shadow: 0 0 0 8px rgba(220, 38, 38, 0); }
}

.ai-banner-warning {
  background: var(--amber-light);
  color: #92400e;
  padding: 0.65rem 1rem;
  font-size: 0.84rem;
  border-bottom: 1px solid #fcd34d;
}

.ai-messages {
  flex: 1;
  overflow-y: auto;
  padding: 1.25rem;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  gap: 0.9rem;
}

.ai-row {
  display: flex;
}

.ai-row-user {
  justify-content: flex-end;
}

.ai-row-bot {
  justify-content: flex-start;
}

.ai-bubble {
  max-width: 82%;
  padding: 0.8rem 1rem;
  border-radius: 14px;
  box-shadow: var(--shadow-sm);
}

.ai-bubble-user {
  background: #0f172a;
  color: #ffffff;
  border-bottom-right-radius: 4px;
}

.ai-bubble-bot {
  background: #ffffff;
  color: var(--text-main);
  border: 1px solid var(--border-color);
  border-bottom-left-radius: 4px;
}

.ai-text {
  white-space: pre-wrap;
  word-break: break-word;
  line-height: 1.5;
}

.ai-md {
  white-space: normal;
}

.ai-md :deep(p) {
  margin: 0 0 0.55rem 0;
}

.ai-md :deep(p:last-child) {
  margin-bottom: 0;
}

.ai-md :deep(.ai-md-h) {
  font-size: 0.96rem;
  font-weight: 700;
  color: #0f172a;
  margin: 0.75rem 0 0.35rem 0;
}

.ai-md :deep(.ai-md-h:first-child) {
  margin-top: 0;
}

.ai-md :deep(ul),
.ai-md :deep(ol) {
  margin: 0.35rem 0 0.6rem 1.2rem;
  padding: 0;
}

.ai-md :deep(li) {
  margin-bottom: 0.28rem;
}

.ai-md :deep(li:last-child) {
  margin-bottom: 0;
}

.ai-md :deep(.ai-md-code) {
  font-family: 'JetBrains Mono', monospace;
  font-size: 0.85em;
  background: #f1f5f9;
  color: #0f172a;
  padding: 0.1rem 0.35rem;
  border-radius: 5px;
}

.ai-md :deep(.ai-md-hr) {
  border: none;
  border-top: 1px solid var(--border-color);
  margin: 0.65rem 0;
}

.ai-quote-card {
  margin-top: 0.85rem;
  border: 1px solid #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  padding: 0.85rem;
}

.ai-quote-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  padding-bottom: 0.65rem;
  border-bottom: 1px dashed #cbd5e1;
}

.ai-quote-label {
  display: block;
  font-size: 0.72rem;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--text-muted);
  font-weight: 700;
}

.ai-quote-code {
  font-size: 1.15rem;
  font-weight: 800;
  color: #0f172a;
}

.btn-sm {
  padding: 0.35rem 0.65rem;
  font-size: 0.78rem;
}

.btn-copy {
  background: #e2e8f0;
  color: #0f172a;
}

.btn-copy:hover {
  background: #cbd5e1;
}

.ai-quote-items {
  margin: 0.65rem 0;
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
}

.ai-quote-item {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.75rem;
  font-size: 0.84rem;
}

.ai-quote-item-name {
  display: flex;
  gap: 0.4rem;
  flex-wrap: wrap;
}

.ai-quote-item-price {
  text-align: right;
  display: flex;
  flex-direction: column;
  flex-shrink: 0;
}

.ai-quote-item-price .usd {
  color: var(--usd-green);
  font-weight: 700;
}

.ai-quote-item-price .ves {
  color: var(--ves-blue);
  font-size: 0.76rem;
}

.ai-quote-totals {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0.6rem;
  margin-top: 0.7rem;
}

.total-box {
  padding: 0.55rem 0.75rem;
  border-radius: 8px;
  display: flex;
  flex-direction: column;
}

.total-box span {
  font-size: 0.72rem;
  font-weight: 600;
}

.total-box strong {
  font-size: 1rem;
}

.total-usd {
  background: var(--usd-bg);
  color: var(--usd-green);
}

.total-ves {
  background: var(--ves-bg);
  color: var(--ves-blue);
}

.ai-quote-footer {
  margin-top: 0.7rem;
  padding-top: 0.6rem;
  border-top: 1px solid var(--border-color);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  flex-wrap: wrap;
  color: var(--text-muted);
}

.btn-whatsapp {
  background: #16a34a;
  color: #ffffff;
}

.btn-whatsapp:hover {
  background: #15803d;
}

.ai-typing {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  color: var(--text-muted);
}

.ai-typing span {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--amber-primary);
  animation: pulse 1.2s infinite ease-in-out;
}

.ai-typing span:nth-child(2) {
  animation-delay: 0.2s;
}

.ai-typing span:nth-child(3) {
  animation-delay: 0.4s;
}

@keyframes pulse {
  0%, 80%, 100% { opacity: 0.25; transform: scale(0.85); }
  40% { opacity: 1; transform: scale(1.1); }
}

.ai-suggestions {
  padding: 0.6rem 1.25rem;
  background: #f8fafc;
  display: flex;
  gap: 0.5rem;
  flex-wrap: wrap;
  border-top: 1px solid var(--border-color);
}

.ai-chip {
  background: #ffffff;
  border: 1px solid #cbd5e1;
  color: #334155;
  border-radius: 999px;
  padding: 0.4rem 0.8rem;
  font-size: 0.8rem;
  cursor: pointer;
  transition: all 0.15s ease;
}

.ai-chip:hover:not(:disabled) {
  border-color: var(--amber-primary);
  background: var(--amber-light);
  color: #0f172a;
}

.ai-input-bar {
  padding: 0.9rem 1.25rem;
  background: #ffffff;
  border-top: 1px solid var(--border-color);
  display: flex;
  gap: 0.65rem;
}

.ai-input {
  flex: 1;
  border: 1px solid #cbd5e1;
  border-radius: 10px;
  padding: 0.7rem 0.95rem;
  font-size: 0.92rem;
  outline: none;
}

.ai-input:focus {
  border-color: var(--amber-primary);
  box-shadow: 0 0 0 3px rgba(245, 158, 11, 0.18);
}

.ai-send-btn {
  padding: 0.7rem 1.3rem;
}

@media (max-width: 640px) {
  .ai-page {
    padding: 0;
  }

  .ai-shell {
    height: 100vh;
    border-radius: 0;
  }

  .ai-bubble {
    max-width: 92%;
  }
}
</style>
