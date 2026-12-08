<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const props = withDefaults(defineProps<{ type?: 'banner' | 'feed' }>(), { type: 'banner' })

const { t } = useI18n()

// Two Yandex RTB block IDs from the ad cabinet — "banner" (static slots: rates
// footer, catalog in-feed) and "feed" (the dedicated in-content/lenta format,
// blog list). See .env.example. Empty in local/dev builds: slot renders
// nothing, same no-op pattern as VITE_GA_MEASUREMENT_ID in entry-client.ts.
const BLOCK_ID =
  props.type === 'feed'
    ? (import.meta.env.VITE_YANDEX_AD_FEED_BLOCK_ID as string | undefined)
    : (import.meta.env.VITE_YANDEX_AD_BANNER_BLOCK_ID as string | undefined)

// Yandex requires a unique container id per render call even when blockId is
// shared — module-level counter survives across every AdSlot instance mounted
// on the page (in-feed loops included).
let counter = 0
const containerId = `yandex-rtb-${++counter}`

declare global {
  interface Window {
    yaContextCb?: Array<() => void>
    Ya?: {
      Context: {
        AdvManager: { render: (opts: { renderTo: string; blockId: string; type?: 'feed' }) => void }
      }
    }
  }
}

const rendered = ref(false)

// window.yaContextCb is initialized in index.html's <head> (Yandex.RTB loader,
// site-wide) — this just queues the render call, which runs once the script
// has loaded, in page order.
onMounted(() => {
  if (!BLOCK_ID) return
  rendered.value = true
  window.yaContextCb = window.yaContextCb || []
  window.yaContextCb.push(() => {
    window.Ya?.Context.AdvManager.render({
      renderTo: containerId,
      blockId: BLOCK_ID,
      ...(props.type === 'feed' ? { type: 'feed' } : {}),
    })
  })
})
</script>

<template>
  <div v-if="rendered" class="ad-slot">
    <span class="ad-slot__label">{{ t('adSlot.label') }}</span>
    <div :id="containerId" class="ad-slot__container"></div>
  </div>
</template>

<style scoped>
.ad-slot {
  width: 100%;
}
.ad-slot__label {
  display: block;
  margin-bottom: var(--space-2);
  font-size: var(--fs-xs);
  color: var(--color-text-secondary);
  text-transform: uppercase;
  letter-spacing: 0.05em;
}
.ad-slot__container {
  width: 100%;
  min-height: 250px;
}
</style>
