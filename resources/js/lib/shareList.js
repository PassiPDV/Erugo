export const shareTitle = (share) => {
  const file = share.files.length === 1 ? share.files[0] : null
  return share.name || file?.original_name || file?.name || share.long_id
}

// In All Shares, two people can have identically named shares. Include the
// owner when identifying the target of an edit or a destructive action.
export const shareLabel = (share) => {
  const owner = share.user_email || share.user_name
  return owner ? `${shareTitle(share)} · ${owner}` : shareTitle(share)
}

export const shareStatus = (share) => {
  if (share.deleted) return 'deleted'
  if (share.expired) return 'expired'
  if (share.download_limit != null && Number(share.download_count) >= Number(share.download_limit)) return 'limit_reached'
  return 'active'
}

// Show the first matching filename or link if the collapsed row would
// otherwise give no indication of why it appeared in the search results.
export function matchingShareRows(shares, search, includeOwner = false) {
  const query = search.trim().toLowerCase()
  const matches = (text) => text?.toLowerCase().includes(query)
  const rows = []
  for (const share of shares) {
    let match = ''
    const ownerMatches = includeOwner && (matches(share.user_name) || matches(share.user_email))
    if (query && !ownerMatches && !matches(shareTitle(share))) {
      if (matches(share.long_id)) {
        match = share.long_id
      } else {
        const file = share.files.find((file) => matches(file.original_name) || matches(file.name))
        if (!file) continue
        match = matches(file.original_name) ? file.original_name : file.name
      }
    }
    const size = Number(share.size) || share.files.reduce((total, file) => total + (Number(file.size) || 0), 0)
    rows.push({ share, match, status: shareStatus(share), size })
  }
  return rows
}

// All Shares sorting. Names start A-Z; sizes, counts and dates start with
// the biggest or newest, expiry with the soonest.
export const SHARE_SORTS = ['created', 'size', 'downloads', 'expires', 'name', 'owner']
export const defaultSortDirection = (key) => (['name', 'owner', 'expires'].includes(key) ? 'asc' : 'desc')

const timeOf = (value) => {
  const ms = value ? new Date(value).getTime() : NaN
  return Number.isNaN(ms) ? null : ms
}
const lower = (value) => (value || '').toString().toLocaleLowerCase()

const compareRows = {
  created: (a, b) => (timeOf(a.share.created_at) || 0) - (timeOf(b.share.created_at) || 0),
  // Shares that never expire count as the latest expiry
  expires: (a, b) => (timeOf(a.share.expires_at) ?? Infinity) - (timeOf(b.share.expires_at) ?? Infinity) || 0,
  size: (a, b) => a.size - b.size,
  downloads: (a, b) => (Number(a.share.download_count) || 0) - (Number(b.share.download_count) || 0),
  name: (a, b) => lower(shareTitle(a.share)).localeCompare(lower(shareTitle(b.share))),
  owner: (a, b) => lower(a.share.user_name || a.share.user_email).localeCompare(lower(b.share.user_name || b.share.user_email))
}

export function sortShareRows(rows, sort) {
  const compare = compareRows[sort?.key] || compareRows.created
  const direction = sort?.dir === 'asc' ? 1 : -1
  return [...rows].sort((a, b) => direction * compare(a, b) || b.share.id - a.share.id)
}
