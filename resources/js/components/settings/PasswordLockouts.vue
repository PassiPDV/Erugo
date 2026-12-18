<script setup>
import { ref, onMounted, onUnmounted } from 'vue'
import { LockOpen, ShieldAlert } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { getPasswordLockouts, liftPasswordLockout } from '../../api'
import { formatLocale } from '../../lib/languages'

// Running lockouts after too many wrong share passwords. No IP addresses:
// a lockout is for "one visitor" or "every visitor" of a share. Lockouts end
// on their own, so the list refreshes every 30 seconds while it is open.
const { t } = useTranslate()
const toast = useToast()
const lockouts = ref([])
const working = ref(null)
let timer = null

const load = async () => {
  try {
    lockouts.value = (await getPasswordLockouts()).lockouts || []
  } catch {
    lockouts.value = []
  }
}

const until = (iso) => {
  const date = new Date(iso)
  const sameDay = date.toDateString() === new Date().toDateString()
  return sameDay
    ? date.toLocaleTimeString(formatLocale.value, { hour: '2-digit', minute: '2-digit' })
    : date.toLocaleString(formatLocale.value, { dateStyle: 'short', timeStyle: 'short' })
}

const lift = async (lockout) => {
  if (working.value) return
  working.value = lockout.id
  try {
    await liftPasswordLockout(lockout.id)
    toast.success(t.value('settings.allShares.lockout_lifted'))
  } catch {
    toast.error(t.value('settings.allShares.lockout_lift_failed'))
  } finally {
    working.value = null
  }
  load()
}

onMounted(() => {
  load()
  timer = setInterval(() => {
    if (document.visibilityState === 'visible') load()
  }, 30 * 1000)
})
onUnmounted(() => clearInterval(timer))

defineExpose({ load })
</script>

<template>
  <section v-if="lockouts.length" class="sp-card password-lockouts">
    <div class="sp-toolbar">
      <div>
        <h2 class="sp-section-title">
          <ShieldAlert />
          {{ $t('settings.allShares.lockouts_title') }}
          <span class="sp-pill">{{ lockouts.length }}</span>
        </h2>
        <p>{{ $t('settings.allShares.lockouts_hint') }}</p>
      </div>
    </div>
    <ul>
      <li v-for="lockout in lockouts" :key="lockout.id">
        <div class="lockout-share">
          <strong>{{ lockout.share?.name || lockout.share?.long_id || '–' }}</strong>
          <span v-if="lockout.share">{{ lockout.share.user_name }}<template v-if="lockout.share.user_email"> · {{ lockout.share.user_email }}</template></span>
          <span>
            <span class="scope" :class="lockout.scope">
              {{ lockout.scope === 'share' ? $t('settings.allShares.lockout_scope_share') : $t('settings.allShares.lockout_scope_visitor') }}
            </span>
            · {{ $t('settings.allShares.lockout_attempts', { count: lockout.failed_attempts }) }}
            · {{ $t('settings.allShares.lockout_until', { time: until(lockout.locked_until) }) }}
          </span>
        </div>
        <div class="sp-actions">
          <button class="secondary" :disabled="working === lockout.id" @click="lift(lockout)">
            <LockOpen />
            {{ $t('settings.allShares.lockout_lift') }}
          </button>
        </div>
      </li>
    </ul>
  </section>
</template>

<style lang="scss" scoped>
.password-lockouts {
  border-left: 4px solid var(--color-warning, #d97706);

  .sp-section-title {
    margin-bottom: 4px;
    svg { color: var(--color-warning, #d97706); }
  }

  p, span {
    margin: 0;
    font-size: 13px;
    color: var(--sp-card-muted);
  }

  ul {
    list-style: none;
    padding: 0;
    margin: 0;
  }

  li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 14px;
    padding: 16px 20px;
    border-top: 1px solid var(--sp-card-line);
  }

  .lockout-share {
    display: grid;
    gap: 4px;
    font-size: 15px;
    overflow-wrap: anywhere;
  }

  .scope {
    display: inline-block;
    padding: 1px 8px;
    border-radius: 999px;
    font-weight: 600;
    font-size: 12px;
    color: var(--sp-card-text);
    background: color-mix(in srgb, var(--color-warning, #d97706) 18%, transparent);

    &.share { background: color-mix(in srgb, var(--color-danger, #dc2626) 18%, transparent); }
  }

  .sp-actions { justify-content: flex-start; }
}
</style>
