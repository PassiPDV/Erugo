<script setup>
import { ref } from 'vue'
import { PartyPopper, Copy, Check, Eye, EyeOff } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { lastSharePassword, copyText } from '../lib/lastSharePassword'

const { t } = useTranslate()

// The person who asked for the files needs this password to open them
const showPassword = ref(false)
const copied = ref(false)
const copyPassword = async () => {
  if (await copyText(lastSharePassword.value)) {
    copied.value = true
    setTimeout(() => (copied.value = false), 1200)
  }
}
</script>

<template>
  <div class="thank-guest-for-upload">
    <svg id="gradientDefs">
      <linearGradient id="gradient">
        <stop offset="0%" style="stop-color: var(--link-color); stop-opacity: 1" />
        <stop offset="100%" style="stop-color: var(--link-color-hover); stop-opacity: 1" />
      </linearGradient>
    </svg>
    <PartyPopper class="success-message-icon" />
    <p class="success-message">{{ t('guest.upload_success') }}</p>
    <p class="px-5">
      <strong>{{ t('guest.upload_success_message') }}</strong>
    </p>
    <div class="guest-password" v-if="lastSharePassword">
      <div class="guest-password-title">{{ t('guest.password_title') }}</div>
      <div class="guest-password-box">
        <span class="password-value">{{ showPassword ? lastSharePassword : '••••••••••••' }}</span>
        <button
          class="icon-only secondary"
          @click="showPassword = !showPassword"
          :title="showPassword ? t('uploader.hide_password') : t('uploader.show_password')"
          :aria-label="showPassword ? t('uploader.hide_password') : t('uploader.show_password')"
        >
          <EyeOff v-if="showPassword" />
          <Eye v-else />
        </button>
        <button class="icon-only secondary" @click="copyPassword" :title="t('uploader.copy_password')" :aria-label="t('uploader.copy_password')">
          <Check v-if="copied" />
          <Copy v-else />
        </button>
      </div>
      <p class="guest-password-hint">{{ t('guest.password_hint') }}</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.guest-password {
  margin: 16px auto 0;
  max-width: 460px;
  width: calc(100% - 32px);
  text-align: left;

  .guest-password-title {
    font-weight: 600;
    margin-bottom: 6px;
  }

  .guest-password-box {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 8px 8px 12px;
    border-radius: 8px;
    background: var(--input-background-color);
    color: var(--input-text-color);

    .password-value {
      flex: 1;
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      letter-spacing: 0.04em;
      overflow-wrap: anywhere;
    }

    button {
      width: 40px;
      height: 40px;
      padding: 0;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    button svg {
      width: 18px !important;
      height: 18px !important;
      margin: 0 !important;
    }
  }

  .guest-password-hint {
    text-align: left;
    margin: 8px 0 0;
    font-size: 0.85rem;
    opacity: 0.8;
  }
}
</style>
