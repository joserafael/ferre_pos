/**
 * Formatea una fecha/hora (ej. "2026-12-11 17:41:16" o ISO) a formato venezolano/español:
 * DD/MM/AAAA hh:mm:ss AM/PM
 */
export function formatFechaHoraEs(valor) {
  if (!valor) return '—'

  const texto = String(valor).trim()
  const match = texto.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/)

  let anio
  let mes
  let dia
  let horas
  let minutos
  let segundos

  if (match) {
    anio = match[1]
    mes = match[2]
    dia = match[3]
    horas = match[4] !== undefined ? Number(match[4]) : null
    minutos = match[5] !== undefined ? match[5] : '00'
    segundos = match[6] !== undefined ? match[6] : '00'
  } else {
    const d = new Date(texto)
    if (Number.isNaN(d.getTime())) return texto
    anio = String(d.getFullYear())
    mes = String(d.getMonth() + 1).padStart(2, '0')
    dia = String(d.getDate()).padStart(2, '0')
    horas = d.getHours()
    minutos = String(d.getMinutes()).padStart(2, '0')
    segundos = String(d.getSeconds()).padStart(2, '0')
  }

  const fechaEs = `${dia}/${mes}/${anio}`
  if (horas === null) return fechaEs

  const periodo = horas >= 12 ? 'PM' : 'AM'
  const horas12 = String(horas % 12 || 12).padStart(2, '0')
  return `${fechaEs} ${horas12}:${minutos}:${segundos} ${periodo}`
}
