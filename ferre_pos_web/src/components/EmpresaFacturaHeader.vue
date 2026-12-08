<script setup>
import { computed } from 'vue'
import { useConfigStore } from '@/stores/configStore'

const props = defineProps({
  empresa: {
    type: Object,
    default: null
  },
  align: {
    type: String,
    default: 'center'
  }
})

const configStore = useConfigStore()

const datos = computed(() => props.empresa || configStore.empresa || {})
</script>

<template>
  <div class="empresa-factura-header" :style="{ textAlign: align }">
    <strong class="empresa-nombre">
      {{ datos.nombre_establecimiento || 'FERRETERÍA POS VENEZUELA' }}
    </strong>
    <div v-if="datos.razon_social">{{ datos.razon_social }}</div>
    <div v-if="datos.rif">
      RIF: <strong class="mono">{{ datos.rif }}</strong>
    </div>
    <div v-if="datos.direccion">{{ datos.direccion }}</div>
    <div v-if="datos.email || datos.whatsapp" class="empresa-contacto">
      <span v-if="datos.email">Email: {{ datos.email }}</span>
      <span v-if="datos.email && datos.whatsapp"> · </span>
      <span v-if="datos.whatsapp">WhatsApp: <span class="mono">{{ datos.whatsapp }}</span></span>
    </div>
  </div>
</template>

<style scoped>
.empresa-factura-header {
  line-height: 1.45;
  font-size: 0.82rem;
}

.empresa-nombre {
  display: block;
  font-size: 0.95rem;
}

.empresa-contacto {
  word-break: break-word;
}
</style>
