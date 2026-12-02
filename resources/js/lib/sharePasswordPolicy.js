import { domData } from '../domData'

// Mirrors app/Support/SharePasswordPolicy.php. The server has the final say;
// this only lets the uploader show the rules and check them as people type.

const MIN_LENGTH_FLOOR = 4
const MIN_LENGTH_CEILING = 128
const DEFAULT_MIN_LENGTH = 10

const flag = (value, fallback) => {
  if (value === undefined || value === null || value === '') return fallback
  if (typeof value === 'boolean') return value
  if (typeof value === 'number') return value !== 0
  return ['true', '1', 'yes', 'on'].includes(String(value).toLowerCase())
}

export const getSharePasswordPolicy = (settings = domData()) => {
  let minLength = parseInt(settings?.share_password_min_length, 10)
  if (Number.isNaN(minLength)) minLength = DEFAULT_MIN_LENGTH
  minLength = Math.max(MIN_LENGTH_FLOOR, Math.min(MIN_LENGTH_CEILING, minLength))

  return {
    minLength,
    requireUppercase: flag(settings?.share_password_require_uppercase, true),
    requireLowercase: flag(settings?.share_password_require_lowercase, true),
    requireNumber: flag(settings?.share_password_require_number, true),
    requireSymbol: flag(settings?.share_password_require_symbol, false)
  }
}

// Returns one entry per active rule: { code, ok }
export const checkSharePassword = (password, policy) => {
  const value = password || ''
  const checks = [{ code: 'min_length', ok: [...value].length >= policy.minLength }]

  if (policy.requireUppercase) checks.push({ code: 'uppercase', ok: /\p{Lu}/u.test(value) })
  if (policy.requireLowercase) checks.push({ code: 'lowercase', ok: /\p{Ll}/u.test(value) })
  if (policy.requireNumber) checks.push({ code: 'number', ok: /\p{N}/u.test(value) })
  if (policy.requireSymbol) checks.push({ code: 'symbol', ok: /[^\p{L}\p{N}\s]/u.test(value) })

  return checks
}
