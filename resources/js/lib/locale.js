import { languages } from './languages'

// Languages the web app ships translations for
export const SUPPORTED_LANGUAGES = languages.map(language => language.code)

// Sent with every call to our API so the server can write emails in the
// language the sender is using (see app/Support/MailLocale.php)
export const LOCALE_HEADER = 'X-Erugo-Locale'

// 'de-DE' -> 'de', 'pt-BR' -> 'pt-BR', 'pt-PT' -> 'pt', unknown -> null
export const matchLanguage = (tag) => {
  if (!tag || typeof tag !== 'string') return null
  const normalized = tag.trim().replace('_', '-').toLowerCase()
  const exact = SUPPORTED_LANGUAGES.find(code => code.toLowerCase() === normalized)
  if (exact) return exact
  const base = normalized.split('-')[0]
  return SUPPORTED_LANGUAGES.includes(base) ? base : null
}

const storedLanguage = () => {
  try {
    return localStorage.getItem('language')
  } catch (e) {
    return null
  }
}

const enabled = (value) => value !== false && value !== 'false' && value !== 0 && value !== '0'

// A language the visitor picked wins, then (if the admin allows it) the
// browser's languages, then the admin's default language.
export const detectInitialLanguage = (settings = {}) => {
  const stored = matchLanguage(storedLanguage())
  if (stored) return stored

  if (enabled(settings.detect_browser_language) && typeof navigator !== 'undefined') {
    const candidates = navigator.languages?.length ? navigator.languages : [navigator.language]
    for (const candidate of candidates) {
      const match = matchLanguage(candidate)
      if (match) return match
    }
  }

  return matchLanguage(settings.default_language) || 'en'
}

const isOwnApi = (url, apiUrl) => {
  if (!url) return false
  try {
    const target = new URL(url, window.location.href)
    if (!target.pathname.includes('/api/')) return false
    if (target.origin === window.location.origin) return true
    return !!apiUrl && new URL(apiUrl, window.location.href).origin === target.origin
  } catch (e) {
    return false
  }
}

export const installLocaleHeader = (getLanguage, apiUrl) => {
  if (typeof window === 'undefined' || !window.fetch || window.fetch.__erugoLocale) return

  const originalFetch = window.fetch.bind(window)

  const fetchWithLocale = (input, init) => {
    try {
      const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input?.url
      const language = getLanguage()
      if (language && isOwnApi(url, apiUrl)) {
        const baseHeaders = init?.headers ?? (input instanceof Request ? input.headers : undefined)
        const headers = new Headers(baseHeaders)
        if (!headers.has(LOCALE_HEADER)) {
          headers.set(LOCALE_HEADER, language)
        }
        init = { ...(init || {}), headers }
      }
    } catch (e) {
      // Never let the language header get in the way of a request
    }
    return originalFetch(input, init)
  }

  fetchWithLocale.__erugoLocale = true
  window.fetch = fetchWithLocale
}
