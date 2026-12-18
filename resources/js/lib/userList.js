// The users endpoint can return account flags as booleans or database bits.
export const normalizeUser = (user) => ({
  ...user,
  admin: Number(user.admin) === 1,
  active: Number(user.active) === 1,
  is_guest: Number(user.is_guest) === 1,
  is_restricted: Number(user.is_restricted) === 1,
  must_change_password: Number(user.must_change_password) === 1,
  api_tokens_count: Number(user.api_tokens_count) || 0,
  is_online: user.is_online === true || Number(user.is_online) === 1
})

export const userRole = (user) => {
  if (user.admin) return 'admin'
  if (user.is_guest) return 'guest'
  if (user.is_restricted) return 'restricted'
  return 'user'
}

// The status counts reflect the role and search, before a status is selected.
export const matchingUsers = (users, role, search) => {
  const query = search.trim().toLowerCase()
  return users.filter((user) => {
    if (role !== 'all' && role !== userRole(user)) return false
    if (!query) return true
    if (/^#\d+$/.test(query)) return query === `#${user.id}`
    return `${user.name || ''} ${user.email || ''}`.toLowerCase().includes(query)
  })
}

// The list remains unchanged until the server accepts the edit. Only fields
// the admin can edit here go back to the server.
export const userDraft = (user) => ({
  id: user?.id,
  name: user?.name || '',
  email: user?.email || '',
  admin: user?.admin ?? false
})

// Sorting. By default online users come first, the most recently active on top.
export const USER_SORTS = ['online', 'activity', 'name', 'email', 'created']
export const DEFAULT_USER_SORT = 'online'

const time = (value) => {
  const ms = value ? new Date(value).getTime() : NaN
  return Number.isNaN(ms) ? 0 : ms
}
const text = (value) => (value || '').toString().toLocaleLowerCase()

const compareBy = {
  online: (a, b) => Number(b.is_online) - Number(a.is_online) || time(b.last_activity_at) - time(a.last_activity_at),
  activity: (a, b) => time(b.last_activity_at) - time(a.last_activity_at),
  name: (a, b) => text(a.name).localeCompare(text(b.name)),
  email: (a, b) => text(a.email).localeCompare(text(b.email)),
  created: (a, b) => time(b.created_at) - time(a.created_at)
}

export const sortUsers = (users, sort) => {
  const compare = compareBy[sort] || compareBy[DEFAULT_USER_SORT]
  return [...users].sort((a, b) => compare(a, b) || a.id - b.id)
}

// "5 minutes ago", "yesterday"... in the language Erugo is shown in
export const relativeTime = (value, locale) => {
  const date = value ? new Date(value) : null
  if (!date || Number.isNaN(date.getTime())) return null
  const seconds = Math.round((date.getTime() - Date.now()) / 1000)
  const units = [
    ['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]
  ]
  try {
    const format = new Intl.RelativeTimeFormat(locale || 'en', { numeric: 'auto' })
    for (const [unit, size] of units) {
      if (Math.abs(seconds) >= size) return format.format(Math.round(seconds / size), unit)
    }
    return format.format(0, 'minute')
  } catch {
    return date.toLocaleString(locale)
  }
}
