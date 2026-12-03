import { ref } from 'vue'

// The password of the share just uploaded, kept in memory only, so it can be
// shown once after the upload (share panel, or the guest thank-you page).
// Erugo stores share passwords hashed: once this is gone it can't be shown again.
export const lastSharePassword = ref('')

export const copyText = async (text) => {
  try {
    await navigator.clipboard.writeText(text)
    return true
  } catch (e) {
    return false
  }
}
