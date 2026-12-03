<script setup>
import { ref, onMounted, onUnmounted, inject, defineExpose, computed } from 'vue'
import { getAllShares, expireShare, extendShare, setDownloadLimit, requestShareDeletion, undoShareDeletion, deleteShareImmediately, purgeShare, bulkDeleteShares, getPasswordLockouts, liftPasswordLockout } from '../../api'
import {
  SquareArrowOutUpRight,
  CalendarPlus,
  CalendarX2,
  HardDriveDownload,
  MessageCircleQuestion,
  Rocket,
  Lock,
  LockOpen,
  Clock,
  Trash2,
  Undo2,
  OctagonX,
  ChevronDown,
  ArrowUp,
  ArrowDown,
  ArrowUpDown,
  Search,
  HardDrive,
  X,
  ShieldAlert
} from 'lucide-vue-next'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { useToast } from 'vue-toastification'
import { niceFileSize, niceDate, niceFileName, niceNumber } from '../../utils'
import HelpTip from '../helpTip.vue'
import ExtendShareModal from '../ExtendShareModal.vue'
import { useTranslate } from '@tolgee/vue'

const { t } = useTranslate()

const showHelpTip = inject('showHelpTip')
const hideHelpTip = inject('hideHelpTip')

const toast = useToast()
const maxFilesToShow = 4
const loadedShares = ref(false)

const shares = ref([])
const showDeletedShares = ref(false)
const selectedUserId = ref(null)
const extendModalShare = ref(null)
const openDropdownId = ref(null)

const activeShares = computed(() =>
  shares.value.filter(s => s.status !== 'pending_deletion')
)

// ── Finding, sorting and selecting shares ──────────────────────────────────

const confirmDialog = useConfirmDialog()

// Size of a share: the sum of its files (also right after files were added or
// replaced), else the size stored when it was created
const shareSize = (share) => {
  const files = share.files || []
  const fromFiles = files.reduce((total, file) => total + (Number(file.size) || 0), 0)
  return fromFiles || Number(share.size) || 0
}

const search = ref('')
const statusFilter = ref('all') // all | active | expired

const SORT_KEY = 'erugo_all_shares_sort'
const SORT_KEYS = ['created', 'expires', 'size', 'downloads', 'name', 'owner']
const readSort = () => {
  try {
    const saved = JSON.parse(localStorage.getItem(SORT_KEY) || 'null')
    if (saved && SORT_KEYS.includes(saved.key) && ['asc', 'desc'].includes(saved.dir)) return saved
  } catch (e) {
    // storage unavailable: use the default
  }
  return { key: 'created', dir: 'desc' }
}
const sort = ref(readSort())
const saveSort = () => {
  try {
    localStorage.setItem(SORT_KEY, JSON.stringify(sort.value))
  } catch (e) {
    // not remembered, that's fine
  }
}
const setSort = (key) => {
  if (sort.value.key === key) {
    sort.value = { key, dir: sort.value.dir === 'asc' ? 'desc' : 'asc' }
  } else {
    // names start A-Z; sizes, counts and dates start with the biggest/newest
    sort.value = { key, dir: ['name', 'owner'].includes(key) ? 'asc' : 'desc' }
  }
  saveSort()
}
const setSortKey = (key) => {
  sort.value = { key, dir: ['name', 'owner'].includes(key) ? 'asc' : 'desc' }
  saveSort()
}
const toggleSortDirection = () => {
  sort.value = { ...sort.value, dir: sort.value.dir === 'asc' ? 'desc' : 'asc' }
  saveSort()
}
const ariaSort = (key) => (sort.value.key !== key ? 'none' : sort.value.dir === 'asc' ? 'ascending' : 'descending')

const timeOf = (value) => {
  const ms = value ? new Date(value).getTime() : NaN
  return Number.isNaN(ms) ? null : ms
}
const lower = (value) => (value || '').toString().toLocaleLowerCase()

const compareBy = {
  created: (a, b) => (timeOf(a.created_at) || 0) - (timeOf(b.created_at) || 0),
  // shares that never expire count as the latest expiry
  expires: (a, b) => (timeOf(a.expires_at) ?? Infinity) - (timeOf(b.expires_at) ?? Infinity) || 0,
  size: (a, b) => shareSize(a) - shareSize(b),
  downloads: (a, b) => (Number(a.download_count) || 0) - (Number(b.download_count) || 0),
  name: (a, b) => lower(a.name).localeCompare(lower(b.name)),
  owner: (a, b) => lower(a.user_name || a.user_email).localeCompare(lower(b.user_name || b.user_email))
}

const matchesSearch = (share, term) => {
  if (!term) return true
  const haystack = [share.name, share.long_id, share.user_name, share.user_email, ...(share.files || []).map((f) => f.name)]
  return haystack.some((value) => lower(value).includes(term))
}

const visibleShares = computed(() => {
  const term = lower(search.value.trim())
  const compare = compareBy[sort.value.key] || compareBy.created
  const direction = sort.value.dir === 'asc' ? 1 : -1
  return activeShares.value
    .filter((share) => {
      if (statusFilter.value === 'active' && (share.expired || share.deleted)) return false
      if (statusFilter.value === 'expired' && !(share.expired || share.deleted)) return false
      return matchesSearch(share, term)
    })
    .sort((a, b) => direction * compare(a, b) || b.id - a.id)
})

const totalSize = (list) => list.reduce((total, share) => total + (share.deleted ? 0 : shareSize(share)), 0)
const visibleSize = computed(() => totalSize(visibleShares.value))

// Storage per user, biggest first (deleted shares hold no files any more)
const showStorageByUser = ref(false)
const storageByUser = computed(() => {
  const users = new Map()
  for (const share of activeShares.value) {
    if (share.deleted) continue
    const key = share.user_email || share.user_name || '?'
    const entry = users.get(key) || { key, name: share.user_name, email: share.user_email, count: 0, size: 0 }
    entry.count += 1
    entry.size += shareSize(share)
    users.set(key, entry)
  }
  return [...users.values()].sort((a, b) => b.size - a.size)
})
const largestUserSize = computed(() => Math.max(1, ...storageByUser.value.map((u) => u.size)))
const showUserShares = (entry) => {
  search.value = entry.email || entry.name || ''
  statusFilter.value = 'all'
  setSortKey('size')
}

// Selection for bulk actions
const selectedIds = ref([])
const selectedShares = computed(() => activeShares.value.filter((share) => selectedIds.value.includes(share.id)))
const selectableShares = computed(() => visibleShares.value.filter((share) => !share.deleted))
const allVisibleSelected = computed(
  () => selectableShares.value.length > 0 && selectableShares.value.every((share) => selectedIds.value.includes(share.id))
)
const toggleSelected = (share) => {
  selectedIds.value = selectedIds.value.includes(share.id)
    ? selectedIds.value.filter((id) => id !== share.id)
    : [...selectedIds.value, share.id]
}
const toggleSelectAll = () => {
  const visibleIds = selectableShares.value.map((share) => share.id)
  selectedIds.value = allVisibleSelected.value
    ? selectedIds.value.filter((id) => !visibleIds.includes(id))
    : [...new Set([...selectedIds.value, ...visibleIds])]
}
const clearSelection = () => {
  selectedIds.value = []
}
const bulkBusy = ref(false)

const reportBulkResult = (result, mode) => {
  const failed = (result.failed || []).length
  if (mode === 'request') {
    toast.success(t.value('settings.allShares.bulk_requested', { count: (result.requested || []).length }))
  } else {
    toast.success(
      t.value('settings.allShares.bulk_deleted', {
        count: (result.deleted || []).length,
        size: niceFileSize(result.freed_bytes || 0)
      })
    )
  }
  if (failed > 0) {
    toast.error(t.value('settings.allShares.bulk_failed', { count: failed }))
  }
}

const handleBulkRequestDeletion = async () => {
  const shares = selectedShares.value
  if (shares.length === 0) return
  const confirmed = await confirmDialog.show({
    title: t.value('settings.allShares.bulk_request'),
    message: t.value('settings.allShares.bulk_request_confirm', { count: shares.length }),
    okText: t.value('settings.allShares.bulk_request'),
    cancelText: t.value('settings.close')
  })
  if (!confirmed) return

  bulkBusy.value = true
  try {
    reportBulkResult(await bulkDeleteShares(shares.map((share) => share.id), 'request'), 'request')
    clearSelection()
  } catch (e) {
    toast.error(t.value('settings.allShares.bulk_error'))
  } finally {
    bulkBusy.value = false
    loadShares()
  }
}

const handleBulkDeleteNow = async () => {
  const shares = selectedShares.value
  if (shares.length === 0) return
  const input = prompt(
    t.value('settings.allShares.bulk_delete_prompt', { count: shares.length, size: niceFileSize(totalSize(shares)) })
  )
  if (input === null) return
  if (input !== 'DELETE') {
    toast.error(t.value('settings.pendingDeletion.confirmMismatch'))
    return
  }

  bulkBusy.value = true
  try {
    reportBulkResult(await bulkDeleteShares(shares.map((share) => share.id), 'immediate', input), 'immediate')
    clearSelection()
  } catch (e) {
    toast.error(t.value('settings.allShares.bulk_error'))
  } finally {
    bulkBusy.value = false
    loadShares()
  }
}

const pendingDeletionShares = computed(() =>
  shares.value.filter(s => s.status === 'pending_deletion')
)

const toggleDropdown = (id) => {
  openDropdownId.value = openDropdownId.value === id ? null : id
}

const closeDropdown = () => {
  openDropdownId.value = null
}

// Lockouts after too many wrong share passwords. They end on their own, so
// the list is refreshed every 30 seconds while it is open.
const lockouts = ref([])
let lockoutTimer = null

const loadLockouts = async () => {
  try {
    lockouts.value = (await getPasswordLockouts()).lockouts || []
  } catch (e) {
    lockouts.value = []
  }
}

const lockoutUntil = (iso) => {
  const date = new Date(iso)
  const lang = document.documentElement.lang || undefined
  const sameDay = date.toDateString() === new Date().toDateString()
  return sameDay
    ? date.toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })
    : date.toLocaleString(lang, { dateStyle: 'short', timeStyle: 'short' })
}

const handleLiftLockout = async (lockout) => {
  try {
    await liftPasswordLockout(lockout.id)
    toast.success(t.value('settings.allShares.lockout_lifted'))
  } catch (e) {
    toast.error(t.value('settings.allShares.lockout_lift_failed'))
  }
  loadLockouts()
}

onMounted(async () => {
  showDeletedShares.value = localStorage.getItem('allSharesShowDeleted') === 'true'
  loadShares()
  document.addEventListener('click', closeDropdown)
  lockoutTimer = setInterval(loadLockouts, 30 * 1000)
})

onUnmounted(() => {
  document.removeEventListener('click', closeDropdown)
  if (lockoutTimer) clearInterval(lockoutTimer)
})

const loadShares = async () => {
  loadLockouts()
  shares.value = await getAllShares(showDeletedShares.value, selectedUserId.value)
  loadedShares.value = true
  // keep only selections that are still in the list and can still be deleted
  const stillThere = new Set(shares.value.filter((share) => !share.deleted && share.status !== 'pending_deletion').map((share) => share.id))
  selectedIds.value = selectedIds.value.filter((id) => stillThere.has(id))
}

const handleExpireShareClick = async (share) => {
  expireShare(share.id)
    .then(() => {
      toast.success(t.value('settings.success.shareExpired'))
      loadShares()
    })
    .catch((error) => {
      toast.error(t.value('settings.error.shareExpired'))
    })
}

const handleExtendShareClick = (share) => {
  extendModalShare.value = share
}

const handleDownloadLimitChange = async (share) => {
  let newLimit = null
  if (share.download_limit == '' || share.download_limit == null) {
    newLimit = -1
  } else {
    newLimit = parseInt(share.download_limit)
  }

  if (isNaN(newLimit)) {
    return
  }
  setDownloadLimit(share.id, newLimit)
    .then(() => {
      toast.success('Download limit changed')
      loadShares()
    })
    .catch((error) => {
      toast.error('Failed to change download limit')
    })
}

const downloadShare = async (share) => {
  window.location.href = `/api/shares/${share.long_id}/download`
}

const enableDownloadButton = (share) => {
  return !share.expired && !share.deleted && !share.pending_deletion
}

const enableExpireShareButton = (share) => {
  return !share.expired && !share.deleted && !share.pending_deletion
}

const enableExtendShareButton = (share) => {
  return !share.deleted && !share.pending_deletion
}

const handleRequestDeletionClick = async (share) => {
  const confirmed = confirm(`Place share "${share.name}" into pending deletion? The link will stop working immediately.`)
  if (!confirmed) return
  requestShareDeletion(share.id)
    .then(() => {
      toast.success('Share marked for deletion')
      loadShares()
    })
    .catch((error) => {
      toast.error('Failed to mark share for deletion')
    })
}

const handleUndoDeletionClick = async (share) => {
  undoShareDeletion(share.id)
    .then(() => {
      toast.success('Share deletion undone')
      loadShares()
    })
    .catch((error) => {
      toast.error('Failed to undo share deletion')
    })
}

const handleDeleteImmediatelyClick = async (share) => {
  const confirmation = prompt(
    `Type DELETE (uppercase) to immediately remove all files for share "${share.name}".\n\nThis cannot be undone.`
  )
  if (confirmation === null) return  // user cancelled
  if (confirmation !== 'DELETE') {
    toast.error('Confirmation did not match — type DELETE in uppercase to confirm')
    return
  }
  deleteShareImmediately(share.id, confirmation)
    .then(() => {
      toast.success('Share deleted immediately')
      loadShares()
    })
    .catch((error) => {
      toast.error(error.message || 'Failed to delete share')
    })
}

const canDeleteImmediately = (share) => {
  return share.pending_deletion || (share.expired && !share.deleted)
}

const handlePurgeShareClick = async (share) => {
  const input = prompt(t.value('settings.pendingDeletion.confirmPrompt'))
  if (input === null) return
  if (input !== 'DELETE') {
    toast.error(t.value('settings.pendingDeletion.confirmMismatch'))
    return
  }
  purgeShare(share.id)
    .then(() => {
      toast.success('Share record removed')
      loadShares()
    })
    .catch((e) => {
      toast.error(e.message || 'Failed to remove share record')
    })
}

const setShowDeletedShares = (value) => {
  showDeletedShares.value = value
  localStorage.setItem('allSharesShowDeleted', value)
  loadShares()
}

const setUserFilter = (userId) => {
  selectedUserId.value = userId
  loadShares()
}

defineExpose({
  setShowDeletedShares,
  loadShares,
  setUserFilter
})
</script>

<template>
  <div>
    <ExtendShareModal
      v-if="extendModalShare"
      :share="extendModalShare"
      :is-admin="true"
      @close="extendModalShare = null"
      @extended="loadShares"
    />
    <HelpTip id="download-limit-help-tip-all" :header="$t('settings.help.downloadLimit.title')">
      <p>
        {{ $t('settings.help.downloadLimit.description') }}
      </p>
      <p>
        {{ $t('settings.help.downloadLimit.description2') }}
      </p>
    </HelpTip>

    <div class="lockouts-panel" v-if="lockouts.length > 0">
      <div class="lockouts-head">
        <ShieldAlert />
        <strong>{{ $t('settings.allShares.lockouts_title') }} ({{ lockouts.length }})</strong>
        <small>{{ $t('settings.allShares.lockouts_hint') }}</small>
      </div>
      <div class="lockout-row" v-for="lockout in lockouts" :key="lockout.id">
        <span class="lockout-share">
          <strong>{{ lockout.share?.name || '–' }}</strong>
          <small v-if="lockout.share">{{ lockout.share.user_name || lockout.share.user_email }}</small>
        </span>
        <span class="lockout-scope" :class="lockout.scope">
          {{ lockout.scope === 'share' ? $t('settings.allShares.lockout_scope_share') : $t('settings.allShares.lockout_scope_visitor') }}
        </span>
        <span class="lockout-attempts">{{ $t('settings.allShares.lockout_attempts', { count: lockout.failed_attempts }) }}</span>
        <span class="lockout-until">{{ $t('settings.allShares.lockout_until', { time: lockoutUntil(lockout.locked_until) }) }}</span>
        <button type="button" class="secondary" @click="handleLiftLockout(lockout)">
          <LockOpen />
          {{ $t('settings.allShares.lockout_lift') }}
        </button>
      </div>
    </div>

    <div class="shares-toolbar" v-if="activeShares.length > 0">
      <div class="search-box">
        <Search />
        <input
          type="search"
          v-model="search"
          :placeholder="$t('settings.allShares.search_placeholder')"
          :aria-label="$t('settings.allShares.search_placeholder')"
        />
        <button v-if="search" type="button" class="clear-search" @click="search = ''" :aria-label="$t('settings.allShares.clear_search')">
          <X />
        </button>
      </div>
      <select v-model="statusFilter" :aria-label="$t('settings.allShares.filter_label')">
        <option value="all">{{ $t('settings.allShares.filter_all') }}</option>
        <option value="active">{{ $t('settings.allShares.filter_active') }}</option>
        <option value="expired">{{ $t('settings.allShares.filter_expired') }}</option>
      </select>
      <div class="sort-control">
        <label for="all-shares-sort">{{ $t('settings.allShares.sort_by') }}</label>
        <select id="all-shares-sort" :value="sort.key" @change="setSortKey($event.target.value)">
          <option value="created">{{ $t('settings.allShares.sort.created') }}</option>
          <option value="expires">{{ $t('settings.allShares.sort.expires') }}</option>
          <option value="size">{{ $t('settings.allShares.sort.size') }}</option>
          <option value="downloads">{{ $t('settings.allShares.sort.downloads') }}</option>
          <option value="name">{{ $t('settings.allShares.sort.name') }}</option>
          <option value="owner">{{ $t('settings.allShares.sort.owner') }}</option>
        </select>
        <button
          type="button"
          class="secondary icon-only"
          @click="toggleSortDirection"
          :title="sort.dir === 'asc' ? $t('settings.allShares.sort_ascending') : $t('settings.allShares.sort_descending')"
          :aria-label="sort.dir === 'asc' ? $t('settings.allShares.sort_ascending') : $t('settings.allShares.sort_descending')"
        >
          <ArrowUp v-if="sort.dir === 'asc'" />
          <ArrowDown v-else />
        </button>
      </div>
      <button type="button" class="secondary storage-toggle" :class="{ active: showStorageByUser }" @click="showStorageByUser = !showStorageByUser">
        <HardDrive />
        {{ $t('settings.allShares.storage_by_user') }}
      </button>
      <div class="shares-summary">
        {{ $t('settings.allShares.summary', { count: visibleShares.length, size: niceFileSize(visibleSize) }) }}
      </div>
    </div>

    <div class="storage-by-user" v-if="showStorageByUser && storageByUser.length > 0">
      <p class="storage-hint">{{ $t('settings.allShares.storage_by_user_hint') }}</p>
      <button
        v-for="entry in storageByUser"
        :key="entry.key"
        type="button"
        class="storage-row"
        @click="showUserShares(entry)"
      >
        <span class="storage-user">
          <strong>{{ entry.name || entry.email }}</strong>
          <small v-if="entry.name && entry.email">{{ entry.email }}</small>
        </span>
        <span class="storage-bar"><span :style="{ width: `${Math.max(2, (entry.size / largestUserSize) * 100)}%` }"></span></span>
        <span class="storage-size">{{ niceFileSize(entry.size) }}</span>
        <span class="storage-count">{{ $t('settings.allShares.share_count', { count: entry.count }) }}</span>
      </button>
    </div>

    <div class="bulk-bar" v-if="selectedShares.length > 0">
      <strong>
        {{ $t('settings.allShares.selected', { count: selectedShares.length, size: niceFileSize(totalSize(selectedShares)) }) }}
      </strong>
      <div class="bulk-actions">
        <button type="button" class="secondary" :disabled="bulkBusy" @click="handleBulkRequestDeletion">
          <Trash2 />
          {{ $t('settings.allShares.bulk_request') }}
        </button>
        <button type="button" class="danger" :disabled="bulkBusy" @click="handleBulkDeleteNow">
          <OctagonX />
          {{ $t('settings.allShares.bulk_delete_now') }}
        </button>
        <button type="button" class="secondary" :disabled="bulkBusy" @click="clearSelection">
          <X />
          {{ $t('settings.allShares.clear_selection') }}
        </button>
      </div>
    </div>

    <table v-if="activeShares.length > 0 && visibleShares.length > 0">
      <thead>
        <tr>
          <th width="1">
            <input
              type="checkbox"
              :checked="allVisibleSelected"
              :disabled="selectableShares.length === 0"
              @change="toggleSelectAll"
              :aria-label="$t('settings.allShares.select_all')"
              :title="$t('settings.allShares.select_all')"
            />
          </th>
          <th :aria-sort="ariaSort('name')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'name' }" @click="setSort('name')">
              {{ $t('settings.table.name') }}
              <ArrowUp v-if="sort.key === 'name' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'name'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th :aria-sort="ariaSort('owner')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'owner' }" @click="setSort('owner')">
              {{ $t('settings.allShares.owner') }}
              <ArrowUp v-if="sort.key === 'owner' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'owner'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th>{{ $t('settings.table.files') }}</th>
          <th :aria-sort="ariaSort('size')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'size' }" @click="setSort('size')">
              {{ $t('settings.allShares.size') }}
              <ArrowUp v-if="sort.key === 'size' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'size'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th :aria-sort="ariaSort('downloads')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'downloads' }" @click="setSort('downloads')">
              {{ $t('settings.table.downloads') }}
              <ArrowUp v-if="sort.key === 'downloads' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'downloads'" />
              <ArrowUpDown v-else />
            </button>
            <MessageCircleQuestion @click.stop="showHelpTip($event, '#download-limit-help-tip-all')" />
          </th>
          <th :aria-sort="ariaSort('created')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'created' || sort.key === 'expires' }" @click="setSort('created')">
              {{ $t('settings.table.dates') }}
              <ArrowUp v-if="(sort.key === 'created' || sort.key === 'expires') && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'created' || sort.key === 'expires'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th>{{ $t('settings.table.actions') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="share in visibleShares" :key="share.id" :class="{ selected: selectedIds.includes(share.id) }">
          <td width="1">
            <input
              type="checkbox"
              :checked="selectedIds.includes(share.id)"
              :disabled="share.deleted"
              @change="toggleSelected(share)"
              :aria-label="$t('settings.allShares.select_share', { name: share.name })"
            />
          </td>
          <td width="1" style="white-space: nowrap">
            <div class="slide-text">
              <strong class="content">{{ share.name }}</strong>
            </div>
            <a :href="`/shares/${share.long_id}`" target="_blank" class="share_long_id">
              <SquareArrowOutUpRight />
              {{ share.long_id }}
            </a>
            <div class="protection-status">
              <template v-if="share.password_protected">
                <Lock />
                {{ $t('share.passwordProtected') }}
              </template>
              <template v-else>
                <LockOpen />
                {{ $t('share.passwordNotProtected') }}
              </template>
            </div>
          </td>
          <td width="1" style="white-space: nowrap">
            <div class="owner-info">
              <strong>{{ share.user_name }}</strong>
              <small>{{ share.user_email }}</small>
            </div>
          </td>
          <td style="vertical-align: top">
            <h6 class="file-count">
              {{ $t('share.files.count', { count: share.files.length, value: share.files.length }) }}
              <template v-if="share.files.length > maxFilesToShow">
                {{ $t('share.files.including') }}
              </template>
            </h6>
            <div class="files-container pt-1">
              <div class="file" v-for="file in share.files.slice(0, maxFilesToShow)" :key="file.id">
                <div class="file-name" :title="file.name">{{ niceFileName(file.name) }}</div>
                <div class="file-size">
                  {{ niceFileSize(file.size) }}
                </div>
              </div>
              <div class="some-more" v-if="share.files.length > maxFilesToShow">
                <span>{{ $t('share.files.and_more', { count: share.files.length - maxFilesToShow }) }}</span>
              </div>
            </div>
          </td>
          <td width="1" style="white-space: nowrap" class="share-size">
            <template v-if="share.deleted">–</template>
            <template v-else>{{ niceFileSize(shareSize(share)) }}</template>
          </td>
          <td width="1" style="white-space: nowrap" class="text-center">
            <div class="download_limit_manager">
              <div class="limit-label">{{ $t('limit') }}</div>
              <div class="download_count">
                <label class="count_label">{{ $t('settings.table.downloads') }}</label>
                {{ niceNumber(share.download_count) }}
                <span>/</span>
              </div>
              <input
                class="download_limit_input"
                v-model="share.download_limit"
                @change="handleDownloadLimitChange(share)"
                placeholder="∞"
              />
            </div>
          </td>
          <td width="1" style="white-space: nowrap">
            <div class="date-container">
              <div class="date">
                <span>{{ $t('share.created') }}:</span>
                {{ niceDate(share.created_at) }}
              </div>
              <div class="date">
                <span>{{ $t('share.expires') }}:</span>
                <template v-if="share.expired">
                  <strong class="ps-1 text-danger">{{ $t('share.expired') }}</strong>
                </template>
                <template v-else>
                  {{ share.expires_at ? niceDate(share.expires_at) : $t('share.never', 'Never') }}
                </template>
              </div>
              <div class="date">
                <span>{{ $t('share.deletes') }}:</span>
                <template v-if="share.deleted">
                  <strong class="ps-1 text-danger">{{ $t('share.deleted') }}</strong>
                </template>
                <template v-else>
                  {{ share.deletes_at ? niceDate(share.deletes_at) : $t('share.never', 'Never') }}
                </template>
              </div>
            </div>
          </td>
          <td width="1" style="white-space: nowrap">
            <div class="actions-cell">
              <div class="split-btn-group" :class="{ open: openDropdownId === share.id }" @click.stop>
                <button
                  class="split-btn-main clear-button"
                  @click="handleExpireShareClick(share)"
                  :disabled="!enableExpireShareButton(share)"
                  :title="$t('share.button.expireNow')"
                >
                  <CalendarX2 />
                  {{ $t('share.button.expireNow') }}
                </button>
                <button
                  class="split-btn-chevron clear-button"
                  @click="toggleDropdown(share.id)"
                  title="More actions"
                >
                  <ChevronDown />
                </button>
                <div v-if="openDropdownId === share.id" class="action-dropdown">
                  <button
                    v-if="enableExtendShareButton(share)"
                    class="dropdown-item"
                    @click="handleExtendShareClick(share); closeDropdown()"
                  >
                    <CalendarPlus />
                    {{ $t('share.button.extend') }}
                  </button>
                  <button
                    v-if="!share.pending_deletion && !share.deleted"
                    class="dropdown-item danger"
                    @click="handleRequestDeletionClick(share); closeDropdown()"
                  >
                    <Trash2 />
                    {{ $t('share.button.requestDeletion') }}
                  </button>
                  <button
                    v-if="canDeleteImmediately(share)"
                    class="dropdown-item danger"
                    @click="handleDeleteImmediatelyClick(share); closeDropdown()"
                  >
                    <OctagonX />
                    {{ $t('share.button.deleteImmediately') }}
                  </button>
                  <button
                    v-if="share.deleted"
                    class="dropdown-item danger"
                    @click="handlePurgeShareClick(share); closeDropdown()"
                  >
                    <Trash2 />
                    {{ $t('share.button.removeEntry') }}
                  </button>
                </div>
              </div>
              <button
                class="secondary icon-only"
                @click="downloadShare(share)"
                :disabled="!enableDownloadButton(share)"
                title="Download all files"
              >
                <HardDriveDownload style="margin-right: 0" />
              </button>
            </div>
          </td>
        </tr>
      </tbody>
    </table>
    <div v-else-if="activeShares.length > 0" class="center-message">
      <Search />
      <p>{{ $t('settings.allShares.no_matches') }}</p>
    </div>
    <div v-else-if="loadedShares && pendingDeletionShares.length === 0" class="center-message">
      <Rocket />
      <p>{{ $t('settings.allShares.noShares') }}</p>
    </div>
    <div v-else-if="!loadedShares" class="center-message">
      <p>{{ $t('settings.loading') }}</p>
    </div>

    <!-- Pending Deletion Section -->
    <div v-if="pendingDeletionShares.length > 0" class="pending-deletion-section">
      <h4 class="pending-deletion-header">
        <Clock />
        {{ $t('settings.pendingDeletion.title') }}
      </h4>
      <p class="pending-deletion-description">{{ $t('settings.pendingDeletion.description') }}</p>
      <table>
        <thead>
          <tr>
            <th>{{ $t('settings.table.name') }}</th>
            <th>{{ $t('settings.allShares.owner') }}</th>
            <th>{{ $t('settings.table.files') }}</th>
            <th>{{ $t('settings.pendingDeletion.requestedOn') }}</th>
            <th>{{ $t('settings.table.actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="share in pendingDeletionShares" :key="share.id" class="pending-deletion-row">
            <td width="1" style="white-space: nowrap">
              <div class="slide-text">
                <strong class="content">{{ share.name }}</strong>
              </div>
              <span class="pending-deletion-badge">
                <Clock />
                {{ $t('share.status.pendingDeletion') }}
                <span class="deletion-requester">({{ share.deletion_requested_by }})</span>
              </span>
            </td>
            <td width="1" style="white-space: nowrap">
              <div class="owner-info">
                <strong>{{ share.user_name }}</strong>
                <small>{{ share.user_email }}</small>
              </div>
            </td>
            <td style="vertical-align: top">
              <h6 class="file-count">
                {{ $t('share.files.count', { count: share.files.length, value: share.files.length }) }}
              </h6>
            </td>
            <td width="1" style="white-space: nowrap">
              <div class="date">{{ niceDate(share.deletion_requested_at) }}</div>
            </td>
            <td width="1" style="white-space: nowrap">
              <div class="actions-cell">
                <button @click="handleUndoDeletionClick(share)" class="secondary">
                  <Undo2 />
                  {{ $t('share.button.undoDeletion') }}
                </button>
                <button @click="handleDeleteImmediatelyClick(share)" class="danger">
                  <OctagonX />
                  {{ $t('share.button.deleteImmediately') }}
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style lang="scss" scoped>
// ── Password lockouts ────────────────────────────────────────────────────────
.lockouts-panel {
  border-left: 4px solid #d97706;
  background: var(--panel-section-background-color-alt);
  color: var(--panel-section-text-color);
  border-radius: 8px;
  padding: 10px 12px;
  margin-bottom: 12px;

  .lockouts-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 10px;
    margin-bottom: 6px;

    svg {
      width: 18px;
      height: 18px;
      color: #d97706;
    }

    small {
      opacity: 0.7;
    }
  }

  .lockout-row {
    display: grid;
    grid-template-columns: minmax(160px, 1.6fr) auto auto auto auto;
    align-items: center;
    gap: 6px 16px;
    padding: 6px 0;
    border-top: 1px solid rgba(127, 127, 127, 0.2);

    .lockout-share {
      display: flex;
      flex-direction: column;
      min-width: 0;

      strong,
      small {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
      }

      small {
        opacity: 0.7;
      }
    }

    .lockout-scope {
      font-size: 0.8rem;
      font-weight: 600;
      padding: 2px 8px;
      border-radius: 999px;
      background: rgba(217, 119, 6, 0.15);
      white-space: nowrap;

      &.share {
        background: rgba(220, 38, 38, 0.15);
      }
    }

    .lockout-attempts,
    .lockout-until {
      font-size: 0.85rem;
      white-space: nowrap;
    }

    @media (max-width: 760px) {
      grid-template-columns: 1fr auto;

      .lockout-share {
        grid-column: 1 / -1;
      }
    }
  }
}

// ── Search, filter and sort bar ──────────────────────────────────────────────
.shares-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 10px;
  margin-bottom: 12px;

  select {
    width: auto;
    margin: 0;
  }

  .search-box {
    position: relative;
    flex: 1 1 260px;
    min-width: 200px;

    > svg {
      position: absolute;
      left: 10px;
      top: 50%;
      transform: translateY(-50%);
      width: 16px;
      height: 16px;
      opacity: 0.5;
      pointer-events: none;
    }

    input {
      width: 100%;
      margin: 0;
      padding-left: 34px;
      padding-right: 32px;
    }

    .clear-search {
      all: unset;
      position: absolute;
      right: 8px;
      top: 50%;
      transform: translateY(-50%);
      cursor: pointer;
      display: flex;
      opacity: 0.6;

      svg {
        width: 16px;
        height: 16px;
      }

      &:hover,
      &:focus-visible {
        opacity: 1;
      }
    }
  }

  .sort-control {
    display: flex;
    align-items: center;
    gap: 6px;

    label {
      margin: 0;
      white-space: nowrap;
      font-size: 0.85rem;
      opacity: 0.8;
    }
  }

  .storage-toggle.active {
    outline: 2px solid currentColor;
    outline-offset: -2px;
  }

  .shares-summary {
    margin-left: auto;
    font-size: 0.85rem;
    opacity: 0.8;
    white-space: nowrap;
  }
}

// ── Storage per user ─────────────────────────────────────────────────────────
.storage-by-user {
  background: var(--panel-section-background-color-alt);
  color: var(--panel-section-text-color);
  border-radius: 8px;
  padding: 10px 12px;
  margin-bottom: 12px;
  display: flex;
  flex-direction: column;
  gap: 2px;

  .storage-hint {
    font-size: 0.8rem;
    opacity: 0.7;
    margin: 0 0 6px;
  }

  .storage-row {
    all: unset;
    display: grid;
    grid-template-columns: minmax(140px, 1.4fr) minmax(80px, 2fr) auto auto;
    align-items: center;
    gap: 12px;
    padding: 6px 8px;
    border-radius: 6px;
    cursor: pointer;

    &:hover,
    &:focus-visible {
      background: var(--panel-section-background-color);
    }
  }

  .storage-user {
    display: flex;
    flex-direction: column;
    min-width: 0;

    strong,
    small {
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    small {
      opacity: 0.7;
    }
  }

  .storage-bar {
    height: 8px;
    border-radius: 4px;
    background: var(--panel-section-background-color);
    overflow: hidden;

    span {
      display: block;
      height: 100%;
      border-radius: 4px;
      background: var(--link-color, currentColor);
    }
  }

  .storage-size {
    font-weight: 600;
    white-space: nowrap;
    text-align: right;
  }

  .storage-count {
    font-size: 0.8rem;
    opacity: 0.7;
    white-space: nowrap;
  }

  @media (max-width: 640px) {
    .storage-row {
      grid-template-columns: 1fr auto;

      .storage-bar {
        grid-column: 1 / -1;
        order: 3;
      }

      .storage-count {
        display: none;
      }
    }
  }
}

// ── Bulk actions ─────────────────────────────────────────────────────────────
.bulk-bar {
  position: sticky;
  top: 0;
  z-index: 5;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 12px;
  padding: 10px 12px;
  margin-bottom: 12px;
  border-radius: 8px;
  background: var(--panel-section-background-color-alt);
  color: var(--panel-section-text-color);
  box-shadow: 0 4px 16px rgba(0, 0, 0, 0.15);

  .bulk-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }
}

.sort-button {
  all: unset;
  display: inline-flex;
  align-items: center;
  gap: 4px;
  cursor: pointer;
  font-weight: inherit;
  white-space: nowrap;

  svg {
    width: 14px;
    height: 14px;
    opacity: 0.35;
  }

  &.active svg {
    opacity: 1;
  }

  &:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
    border-radius: 2px;
  }
}

td.share-size {
  font-weight: 600;
  text-align: right;
}

tr.selected td {
  background: var(--panel-section-background-color-alt);
}

.owner-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
  
  strong {
    font-size: 0.9rem;
    color: var(--panel-section-text-color);
  }
  
  small {
    font-size: 0.75rem;
    color: var(--panel-section-text-color);
    opacity: 0.7;
  }
}

.files-container {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  max-width: 220px;
  .file {
    display: flex;
    flex-direction: column;
    background: var(--panel-section-background-color-alt);
    border-radius: 5px;
    padding: 5px 10px;
    gap: 1px;
    width: 100%;
    .file-name {
      font-size: 0.85rem;
      font-weight: bold;
      color: var(--panel-section-text-color);
      overflow: hidden;
      white-space: nowrap;
      text-overflow: ellipsis;
    }
    .file-size {
      font-size: 0.7rem;
      color: var(--panel-section-text-color);
    }
  }
  .some-more {
    font-size: 0.7rem;
    color: var(--panel-section-text-color);
  }
}

.date-container {
  display: flex;
  flex-direction: column;
  gap: 5px;
  .date {
    background: var(--panel-section-background-color);
    border-radius: 5px;
    padding: 5px 10px;
    gap: 5px;
    span {
      display: inline-block;
      font-weight: bold;
      background: var(--panel-section-background-color-alt);
      border-radius: 5px;
      padding: 5px 10px;
      margin-left: -10px;
      margin-bottom: -5px;
      margin-top: -5px;
      height: calc(100% + 10px);
      min-width: 100px;
      margin-right: 10px;
    }
  }
}

.share_long_id {
  display: block;
  font-size: 1rem;
  color: var(--panel-section-text-color);
  text-decoration: none;
  font-weight: bold;

  svg {
    width: 1rem;
    height: 1rem;
    margin-right: 5px;
    margin-top: -2px;
    color: var(--panel-section-text-color);
  }
}

.file-count {
  background: var(--panel-section-background-color-alt);
  margin-left: -10px;
  margin-top: -10px;
  margin-right: -10px;
  padding: 5px 10px;

  color: var(--panel-section-text-color-alt);
  font-weight: 500;
}

td {
  a {
    color: var(--panel-section-text-color);
    text-decoration: none;
    cursor: pointer;
    font-size: 0.75rem;
    margin-top: 10px;
    display: block;
    &:hover {
      text-decoration: underline;
    }
  }
}

.download_limit_manager {
  position: relative;
  --height: 40px;
  display: flex;
  flex-direction: row;
  align-items: center;
  background: var(--panel-section-background-color-alt);
  height: var(--height);
  border-radius: 5px;
  .limit-label {
    position: absolute;
    left: 90px;
    width: 90px;
    top: 0;
    bottom: 0;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    opacity: 0.3;
    font-size: 0.5rem;
    font-weight: normal;
    padding-bottom: 1.5px;
    color: var(--panel-section-text-color);
    z-index: 1;
    pointer-events: none;
  }
  .download_count {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    padding-left: 10px;
    padding-right: 10px;
    border-radius: 3px;
    border: none;
    color: var(--panel-section-text-color);
    outline: none;
    height: var(--height);
    background: var(--panel-section-background-color-alt);
    font-weight: bold;
    width: 90px;
    padding-bottom: 6px !important;
    span {
      position: absolute;
      left: 86.5px;
      opacity: 0.3;
      z-index: 10;
    }
    .count_label {
      position: absolute;
      left: 0;
      right: 0;
      top: 0;
      bottom: 0;
      display: flex;
      align-items: flex-end;
      justify-content: center;
      opacity: 0.3;
      font-size: 0.5rem;
      font-weight: normal;
      padding-bottom: 1.5px;
    }
  }
  .download_limit_input {
    position: relative !important;
    background: var(--panel-section-background-color-alt);
    height: var(--height);
    border: none;
    border-radius: 0 3px 3px 0;
    text-align: center;
    margin: 0;
    width: 90px;
    padding-bottom: 16px !important;
    &:focus {
      outline: none;
    }
  }
}
.center-message {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  width: 100%;
  min-height: 300px;
  font-size: 1.5rem;
  color: var(--panel-section-text-color);
  svg {
    width: 4rem;
    height: 4rem;
    margin-right: 10px;
    margin-top: -20px;
  }
}

.protection-status {
  margin-top: 10px;
  display: flex;
  align-items: center;
  justify-content: flex-start;
  gap: 5px;
  font-size: 0.6rem;
  color: var(--panel-section-text-color);
  svg {
    width: 1rem;
    height: 1rem;
    margin-top: -2px;
  }
}

.pending-deletion-section {
  margin-top: 2rem;
  border-top: 2px solid var(--panel-section-background-color-alt);
  padding-top: 1rem;
}

.pending-deletion-header {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--panel-section-text-color);
  font-size: 1rem;
  font-weight: 600;
  margin-bottom: 0.25rem;

  svg {
    width: 1.1rem;
    height: 1.1rem;
    opacity: 0.7;
  }
}

.pending-deletion-description {
  font-size: 0.8rem;
  color: var(--panel-section-text-color);
  opacity: 0.7;
  margin-bottom: 0.75rem;
}

.pending-deletion-row {
  opacity: 0.8;
}

.pending-deletion-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 0.65rem;
  color: var(--panel-section-text-color);
  background: var(--panel-section-background-color-alt);
  border-radius: 4px;
  padding: 2px 6px;
  margin-top: 4px;
  opacity: 0.8;

  svg {
    width: 0.75rem;
    height: 0.75rem;
  }

  .deletion-requester {
    opacity: 0.6;
    font-style: italic;
  }
}

.actions-cell {
  display: flex;
  align-items: center;
  gap: 6px;

  // Suppress global button margin-right so gap alone controls spacing
  button {
    margin-right: 0 !important;
  }
}

.split-btn-group {
  position: relative;
  display: flex;
  align-items: stretch;

  .split-btn-main {
    border-top-right-radius: 0 !important;
    border-bottom-right-radius: 0 !important;
    border-right: 1px solid rgba(128, 128, 128, 0.25) !important;
    margin-right: 0 !important;
  }

  .split-btn-chevron {
    border-top-left-radius: 0 !important;
    border-bottom-left-radius: 0 !important;
    padding: 0 7px !important;
    min-width: unset !important;
    margin-right: 0 !important;

    svg {
      width: 0.8rem;
      height: 0.8rem;
      margin: 0 !important;
      transition: transform 0.15s;
    }
  }

  &.open .split-btn-chevron svg {
    transform: rotate(180deg);
  }

  .action-dropdown {
    position: absolute;
    top: calc(100% + 4px);
    left: 0;
    z-index: 200;
    background: var(--panel-section-background-color);
    border: 1px solid rgba(128, 128, 128, 0.2);
    border-radius: 8px;
    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.2);
    min-width: 190px;
    overflow: hidden;

    .dropdown-item {
      display: flex;
      align-items: center;
      gap: 8px;
      width: 100%;
      padding: 9px 14px;
      background: none;
      border: none;
      border-radius: 0;
      text-align: left;
      font-size: 0.85rem;
      color: var(--panel-section-text-color);
      cursor: pointer;
      white-space: nowrap;
      margin: 0;

      &:hover {
        background: var(--panel-section-background-color-alt);
      }

      &.danger {
        color: #dc3545;
        svg { color: #dc3545; }
      }

      svg {
        width: 0.9rem;
        height: 0.9rem;
        flex-shrink: 0;
      }
    }
  }
}
</style>

