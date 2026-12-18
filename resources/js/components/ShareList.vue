<script setup>
import { ref, computed, watch } from 'vue'
import { useSetting } from '../composables/useSetting'
import {
  expireShare,
  requestShareDeletion,
  purgeShare,
  bulkDeleteShares
} from '../api'
import {
  SquareArrowOutUpRight,
  CalendarPlus,
  CalendarX2,
  HardDriveDownload,
  RefreshCcw,
  Rocket,
  Trash2,
  OctagonX,
  FilePlus2,
  Copy,
  Link2,
  Search,
  ArrowUp,
  ArrowDown,
  HardDrive,
  X
} from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { niceFileSize } from '../utils'
import { matchingShareRows, shareLabel, sortShareRows, SHARE_SORTS, defaultSortDirection } from '../lib/shareList'
import ListToolbar from './ListToolbar.vue'
import ShareRow from './ShareRow.vue'
import DownloadLimitSheet from './DownloadLimitSheet.vue'
import ExtendShareSheet from './ExtendShareSheet.vue'
import { store } from '../store'
import ShareFilesUploader from './ShareFilesUploader.vue'
import CloneShareSheet from './CloneShareSheet.vue'
import { useTranslate } from '@tolgee/vue'
import { useConfirmDialog } from '../composables/useConfirmDialog'

// The uploader shows the personal list in a compact, independently scrolling card.
// Only All Shares supplies users and handles immediate deletion.
const props = defineProps({
  shares: { type: Array, required: true },
  widget: Boolean,
  users: { type: Array, default: null },
  loading: Boolean,
  failed: Boolean
})
const emit = defineEmits(['refresh', 'limit-saved', 'delete-now'])
const showDeleted = defineModel('showDeleted', { type: Boolean, default: false })
const owner = defineModel('owner', { default: null })
const allUsers = computed(() => props.users !== null)
const { t } = useTranslate()
const confirmDialog = useConfirmDialog()

const toast = useToast()
const { value: allowFileReplacement } = useSetting('allow_file_replacement', 'system.shares', '1')
const extendModalShare = ref(null)
const limitTarget = ref(null)
// The share the uploader is putting files into, and whether it adds or replaces
const filesTarget = ref(null)
const cloneShareTarget = ref(null)
const search = ref('')
const statusFilter = ref(props.widget ? 'active' : 'all')

watch(showDeleted, (enabled) => {
  if (!enabled && statusFilter.value === 'deleted') statusFilter.value = 'all'
})

const listedShares = computed(() => props.shares.filter((share) =>
  share.status !== 'pending_deletion' && (!share.deleted || showDeleted.value)
))

const matchingShares = computed(() => matchingShareRows(listedShares.value, search.value, allUsers.value))

const filters = computed(() => {
  const counts = { all: matchingShares.value.length, active: 0, expired: 0, limit_reached: 0, deleted: 0 }
  for (const row of matchingShares.value) counts[row.status]++
  // Category labels describe groups of shares. Row badges describe one share.
  const labels = {
    all: t.value('settings.myShares.all'),
    active: t.value('settings.stats.shares.active'),
    expired: t.value('settings.stats.shares.expired')
  }
  if (counts.limit_reached || statusFilter.value === 'limit_reached') {
    labels.limit_reached = t.value('settings.myShares.status_limit_reached')
  }
  if (showDeleted.value) labels.deleted = t.value('settings.stats.shares.deleted')
  return Object.entries(labels).map(([key, label]) => ({ key, label, count: counts[key] }))
})

// All Shares: sorting, remembered in this browser. Largest first finds what
// takes up the most space.
const SORT_STORAGE_KEY = 'erugo_all_shares_sort'
const readSort = () => {
  try {
    const saved = JSON.parse(localStorage.getItem(SORT_STORAGE_KEY) || 'null')
    if (saved && SHARE_SORTS.includes(saved.key) && ['asc', 'desc'].includes(saved.dir)) return saved
  } catch {
    // storage unavailable or unreadable: use the default
  }
  return { key: 'created', dir: 'desc' }
}
const sort = ref(readSort())
const saveSort = () => {
  try {
    localStorage.setItem(SORT_STORAGE_KEY, JSON.stringify(sort.value))
  } catch {
    // not remembered, that's fine
  }
}
const setSortKey = (key) => {
  sort.value = { key, dir: defaultSortDirection(key) }
  saveSort()
}
const toggleSortDirection = () => {
  sort.value = { ...sort.value, dir: sort.value.dir === 'asc' ? 'desc' : 'asc' }
  saveSort()
}

const visibleShares = computed(() => {
  const rows = matchingShares.value.filter((row) => statusFilter.value === 'all' || row.status === statusFilter.value)
  return allUsers.value ? sortShareRows(rows, sort.value) : rows
})

// All Shares: storage per user, biggest first (deleted shares hold no files)
const showStorageByUser = ref(false)
const storageByUser = computed(() => {
  const perUser = new Map()
  for (const row of matchShareSizes.value) {
    const share = row.share
    if (share.deleted) continue
    const key = share.user_email || share.user_name || '?'
    const entry = perUser.get(key) || { key, name: share.user_name, email: share.user_email, count: 0, size: 0 }
    entry.count += 1
    entry.size += row.size
    perUser.set(key, entry)
  }
  return [...perUser.values()].sort((a, b) => b.size - a.size)
})
const matchShareSizes = computed(() => matchingShareRows(listedShares.value, '', allUsers.value))
const largestUserSize = computed(() => Math.max(1, ...storageByUser.value.map((entry) => entry.size)))
const showUserShares = (entry) => {
  const user = (props.users || []).find((candidate) => candidate.email && candidate.email === entry.email)
  if (user) {
    owner.value = user.id
    search.value = ''
  } else {
    search.value = entry.email || entry.name || ''
  }
  statusFilter.value = 'all'
  setSortKey('size')
  showStorageByUser.value = false
}

// All Shares: select several shares and delete them in one go
const selectedIds = ref(new Set())
const selectableRows = computed(() => visibleShares.value.filter((row) => !row.share.deleted))
const selectedRows = computed(() => selectableRows.value.filter((row) => selectedIds.value.has(row.share.id)))
const selectedSize = computed(() => selectedRows.value.reduce((total, row) => total + row.size, 0))
const allSelected = computed(() => selectableRows.value.length > 0 && selectedRows.value.length === selectableRows.value.length)
const toggleSelected = (share, on) => {
  const next = new Set(selectedIds.value)
  on ? next.add(share.id) : next.delete(share.id)
  selectedIds.value = next
}
const toggleAll = (on) => {
  selectedIds.value = on ? new Set(selectableRows.value.map((row) => row.share.id)) : new Set()
}
const clearSelection = () => {
  selectedIds.value = new Set()
}
// Shares that drop out of the list (filtered, deleted) are no longer selected
watch(selectableRows, (rows) => {
  const shown = new Set(rows.map((row) => row.share.id))
  if ([...selectedIds.value].some((id) => !shown.has(id))) {
    selectedIds.value = new Set([...selectedIds.value].filter((id) => shown.has(id)))
  }
})

const bulkWorking = ref(false)
const bulkDelete = async (mode) => {
  const rows = selectedRows.value
  if (!rows.length || bulkWorking.value) return
  const count = rows.length
  const size = niceFileSize(selectedSize.value)
  const confirmation = await confirmDialog.show({
    title: t.value(mode === 'immediate' ? 'settings.allShares.bulk_delete_now' : 'settings.allShares.bulk_request'),
    message: t.value(mode === 'immediate' ? 'settings.allShares.bulk_delete_prompt' : 'settings.allShares.bulk_request_confirm', { count, size }),
    okText: t.value(mode === 'immediate' ? 'settings.allShares.bulk_delete_now' : 'settings.allShares.bulk_request'),
    cancelText: t.value('settings.cancel'),
    requiredText: mode === 'immediate' ? 'DELETE' : undefined
  })
  if (!confirmation) return
  bulkWorking.value = true
  try {
    const result = await bulkDeleteShares(rows.map((row) => row.share.id), mode, mode === 'immediate' ? 'DELETE' : null)
    if (mode === 'immediate') {
      toast.success(t.value('settings.allShares.bulk_deleted', { count: result.deleted.length, size: niceFileSize(result.freed_bytes) }))
    } else {
      toast.success(t.value('settings.allShares.bulk_requested', { count: result.requested.length }))
    }
    if (result.failed?.length) {
      toast.error(t.value('settings.allShares.bulk_failed', { count: result.failed.length }))
    }
    clearSelection()
    emit('refresh')
  } catch (error) {
    console.error(error)
    toast.error(t.value('settings.allShares.bulk_error'))
  } finally {
    bulkWorking.value = false
  }
}

const totalSize = computed(() => visibleShares.value.reduce((total, row) => total + row.size, 0))

const shareUrl = (share) => `${window.location.origin}/shares/${share.long_id}`

const copyShareLink = async (share) => {
  try {
    await navigator.clipboard.writeText(shareUrl(share))
    toast.success(t.value('settings.myShares.link_copied'))
  } catch (error) {
    toast.error(t.value('settings.myShares.link_copy_failed'))
  }
}

const openShare = (share) => {
  window.open(shareUrl(share), '_blank', 'noopener')
}

// Everything a row can do, in the order it appears in the row's menu
const rowMenuItems = (share, status) => [
  !props.widget && !share.deleted && {
    key: 'open',
    label: t.value('settings.myShares.open_share'),
    icon: SquareArrowOutUpRight,
    action: () => openShare(share)
  },
  share.expired && !share.deleted && {
    key: 'copy',
    label: t.value('settings.myShares.copy_link'),
    icon: Link2,
    action: () => copyShareLink(share)
  },
  status === 'active' && {
    key: 'download',
    label: t.value('settings.myShares.download_all'),
    icon: HardDriveDownload,
    action: () => downloadShare(share)
  },
  !allUsers.value && !share.deleted && {
    key: 'add-files',
    label: t.value('settings.myShares.add_files'),
    icon: FilePlus2,
    divider: true,
    action: () => (filesTarget.value = { share, mode: 'add' })
  },
  !allUsers.value &&
    !share.deleted &&
    share.files.length === 1 &&
    allowFileReplacement.value == '1' && {
      key: 'replace-file',
      label: t.value('settings.myShares.replace_file'),
      icon: RefreshCcw,
      action: () => (filesTarget.value = { share, mode: 'replace' })
    },
  !allUsers.value && !share.deleted && {
    key: 'clone',
    label: t.value('settings.myShares.clone_share'),
    icon: Copy,
    action: () => (cloneShareTarget.value = share)
  },
  !share.expired && !share.deleted && {
    key: 'expire',
    label: t.value('share.button.expireNow'),
    icon: CalendarX2,
    divider: true,
    action: () => handleExpireShareClick(share)
  },
  !share.expired && !share.deleted && {
    key: 'extend',
    label: t.value('share.button.extend'),
    icon: CalendarPlus,
    action: () => handleExtendShareClick(share)
  },
  !share.deleted && {
    key: 'request-deletion',
    label: t.value('share.button.requestDeletion'),
    icon: Trash2,
    danger: true,
    divider: true,
    action: () => handleRequestDeletionClick(share)
  },
  allUsers.value && share.expired && !share.deleted && {
    key: 'delete-now',
    label: t.value('share.button.deleteImmediately'),
    icon: OctagonX,
    danger: true,
    action: () => emit('delete-now', share)
  },
  share.deleted && {
    key: 'remove-entry',
    label: t.value('share.button.removeEntry'),
    icon: Trash2,
    danger: true,
    action: () => handlePurgeShareClick(share)
  }
]

const handleExpireShareClick = async (share) => {
  expireShare(share.id)
    .then(() => {
      toast.success(t.value('settings.success.shareExpired'))
      emit('refresh')
    })
    .catch((error) => {
      toast.error(t.value('settings.error.shareExpired'))
    })
}

const handleExtendShareClick = (share) => {
  extendModalShare.value = share
}

const downloadShare = async (share) => {
  window.location.href = `/api/shares/${share.long_id}/download`
}

const handleRequestDeletionClick = async (share) => {
  const confirmed = await confirmDialog.show({
    title: t.value('share.button.requestDeletion'),
    message: t.value('settings.confirm.requestDeletion', { name: shareLabel(share) }),
    okText: t.value('share.button.requestDeletion'),
    cancelText: t.value('settings.cancel')
  })
  if (!confirmed) return
  requestShareDeletion(share.id)
    .then(() => {
      toast.success(t.value('settings.success.requestDeletion'))
      emit('refresh')
    })
    .catch(() => {
      toast.error(t.value('settings.error.requestDeletion'))
    })
}

const handlePurgeShareClick = async (share) => {
  const confirmed = await confirmDialog.show({
    title: t.value('share.button.removeEntry'),
    message: t.value('settings.confirm.removeEntry', { name: shareLabel(share) }),
    okText: t.value('share.button.removeEntry'),
    cancelText: t.value('settings.cancel'),
    requiredText: 'DELETE'
  })
  if (!confirmed) return
  purgeShare(share.id)
    .then(() => {
      toast.success(t.value('settings.success.removeEntry'))
      emit('refresh')
    })
    .catch(() => {
      toast.error(t.value('settings.error.removeEntry'))
    })
}

const clearFilters = () => {
  search.value = ''
  statusFilter.value = 'all'
  if (allUsers.value) owner.value = null
}

const sortLabel = (key) => t.value('settings.allShares.sort.' + key)
</script>

<template>
  <Teleport to="body" :disabled="!widget">
    <ExtendShareSheet
      :share="extendModalShare"
      :is-admin="store.isAdmin()"
      @close="extendModalShare = null"
      @extended="emit('refresh')"
    />
    <ShareFilesUploader
      v-if="!allUsers"
      :share="filesTarget?.share ?? null"
      :mode="filesTarget?.mode ?? 'add'"
      @close="filesTarget = null"
      @done="!widget && emit('refresh')"
    />
    <CloneShareSheet v-if="!allUsers" :share="cloneShareTarget" @close="cloneShareTarget = null" @done="emit('refresh')" />
    <DownloadLimitSheet :share="limitTarget" @close="limitTarget = null" @saved="emit('limit-saved', $event)" />
  </Teleport>
  <section class="share-list" :class="{ 'sp-card': !widget, compact: widget }">
    <slot name="header" />
    <ListToolbar
      v-if="!widget || listedShares.length"
      v-model:status="statusFilter"
      v-model:search="search"
      :compact="widget"
      :filters="filters"
      :filter-label="$t('settings.myShares.filter_status')"
      :search-label="$t(allUsers ? 'settings.allShares.search' : 'settings.myShares.search_files')"
    >
      <select
        v-if="allUsers"
        v-model="owner"
        class="sp-select"
        :aria-label="$t('settings.allShares.filterByUser')"
      >
        <option :value="null">{{ $t('settings.allShares.allUsers') }}</option>
        <option v-for="user in users" :key="user.id" :value="user.id">
          {{ user.name }} ({{ user.email }})
        </option>
      </select>
      <div v-if="allUsers" class="sort-control">
        <select
          :value="sort.key"
          class="sp-select"
          :aria-label="$t('settings.allShares.sort_by')"
          @change="setSortKey($event.target.value)"
        >
          <option v-for="key in SHARE_SORTS" :key="key" :value="key">{{ sortLabel(key) }}</option>
        </select>
        <button
          type="button"
          class="sort-direction"
          :title="$t(sort.dir === 'asc' ? 'settings.allShares.sort_ascending' : 'settings.allShares.sort_descending')"
          :aria-label="$t(sort.dir === 'asc' ? 'settings.allShares.sort_ascending' : 'settings.allShares.sort_descending')"
          @click="toggleSortDirection"
        >
          <ArrowUp v-if="sort.dir === 'asc'" aria-hidden="true" />
          <ArrowDown v-else aria-hidden="true" />
        </button>
      </div>
    </ListToolbar>

    <div v-if="allUsers && showStorageByUser && storageByUser.length" id="storage-by-user" class="storage-by-user">
      <p class="storage-hint">{{ $t('settings.allShares.storage_by_user_hint') }}</p>
      <button v-for="entry in storageByUser" :key="entry.key" type="button" class="storage-row" @click="showUserShares(entry)">
        <span class="storage-user">
          <strong>{{ entry.name || entry.email }}</strong>
          <small v-if="entry.name && entry.email">{{ entry.email }}</small>
        </span>
        <span class="storage-bar" aria-hidden="true"><span :style="{ width: `${Math.max(2, (entry.size / largestUserSize) * 100)}%` }"></span></span>
        <span class="storage-size">{{ niceFileSize(entry.size) }}</span>
        <span class="storage-count">{{ $t('settings.allShares.share_count', { count: entry.count }) }}</span>
      </button>
    </div>

    <div v-if="allUsers && selectableRows.length" class="select-all">
      <label>
        <input type="checkbox" :checked="allSelected" :indeterminate="selectedRows.length > 0 && !allSelected" @change="toggleAll($event.target.checked)" />
        {{ $t('settings.allShares.select_all') }}
      </label>
    </div>

    <p v-if="widget && loading" role="status" class="sp-empty">{{ $t('upload_layout.side_shares.loading') }}</p>
    <div v-else-if="failed" class="sp-empty">
      <p>{{ $t('settings.load_failed') }}</p>
      <button class="sp-link-button" @click="emit('refresh')">{{ $t('settings.myShares.retry') }}</button>
    </div>
    <ul v-else-if="visibleShares.length" class="shares">
      <ShareRow
        v-for="{ share, status, size, match } in visibleShares"
        :key="share.id"
        :share="share"
        :status="status"
        :size="size"
        :match="match"
        :widget="widget"
        :show-owner="allUsers"
        :menu-items="rowMenuItems(share, status)"
        :selectable="allUsers && !share.deleted"
        :selected="selectedIds.has(share.id)"
        @update:selected="toggleSelected(share, $event)"
        @copy="copyShareLink(share)"
        @extend="handleExtendShareClick(share)"
        @limit="limitTarget = share"
      />
    </ul>
    <div v-else-if="listedShares.length || owner || search.trim()" class="sp-empty">
      <Search />
      <p>{{ $t('settings.myShares.empty_filter') }}</p>
      <button class="sp-link-button" @click="clearFilters">{{ $t('settings.myShares.clear_filters') }}</button>
    </div>
    <div v-else class="sp-empty">
      <Rocket />
      <p>{{ $t(allUsers ? 'settings.allShares.noShares' : widget ? 'upload_layout.side_shares.none' : 'settings.noShares') }}</p>
    </div>

    <div v-if="allUsers && selectedRows.length" class="bulk-bar" role="region" :aria-label="$t('settings.allShares.selected', { count: selectedRows.length, size: niceFileSize(selectedSize) })">
      <strong>{{ $t('settings.allShares.selected', { count: selectedRows.length, size: niceFileSize(selectedSize) }) }}</strong>
      <div class="bulk-actions" :inert="bulkWorking">
        <button type="button" class="secondary" @click="bulkDelete('request')">
          <Trash2 aria-hidden="true" />{{ $t('settings.allShares.bulk_request') }}
        </button>
        <button type="button" class="danger" @click="bulkDelete('immediate')">
          <OctagonX aria-hidden="true" />{{ $t('settings.allShares.bulk_delete_now') }}
        </button>
        <button type="button" class="icon-only secondary" :title="$t('settings.allShares.clear_selection')" :aria-label="$t('settings.allShares.clear_selection')" @click="clearSelection">
          <X aria-hidden="true" />
        </button>
      </div>
    </div>

    <div v-if="!widget" class="sp-card-footer">
      <span role="status">
        {{ $t('settings.myShares.count', { count: visibleShares.length }) }}
        <template v-if="visibleShares.length"> · {{ niceFileSize(totalSize) }}</template>
      </span>
      <button
        v-if="allUsers && storageByUser.length"
        type="button"
        class="sp-link-button storage-toggle"
        aria-controls="storage-by-user"
        :aria-expanded="showStorageByUser"
        @click="showStorageByUser = !showStorageByUser"
      >
        <HardDrive aria-hidden="true" />
        {{ $t('settings.allShares.storage_by_user') }}
      </button>
      <label class="sp-check">
        <input
          type="checkbox"
          role="switch"
          v-model="showDeleted"
          :disabled="loading"
        />
        {{ $t('settings.system.show_deleted_shares') }}
      </label>
    </div>
  </section>
</template>

<style lang="scss" scoped>
.share-list {
  container-type: inline-size;
  --list-gutter: clamp(16px, 3cqi, 28px);

  .sp-card-footer {
    align-items: center;
    flex-wrap: wrap;
    padding: 15px var(--list-gutter);
    font-size: 13px;
  }

  .sp-check {
    color: inherit;
    font-size: inherit;
  }

  .sp-check input[type='checkbox'] {
    appearance: none;
    display: flex;
    align-items: center;
    flex-shrink: 0;
    cursor: pointer;
    width: 32px;
    height: 18px;
    padding: 3px;
    border: 0;
    border-radius: 10px;
    background: color-mix(in srgb, var(--sp-card-text) 30%, transparent);

    &::after {
      content: '';
      width: 12px;
      height: 12px;
      border-radius: 50%;
      background: var(--panel-section-background-color);
      box-shadow: 0 1px 2px rgb(0 0 0 / 20%);
      transition: transform 150ms ease;
    }

    &:checked {
      background: var(--checkbox-checked-background-color);
      &::after {
        transform: translateX(14px);
        background: var(--checkbox-checked-check-color);
      }
    }
  }
}

.shares {
  margin: 0;
  padding: 0;
  list-style: none;
}

// All Shares: sorting, storage per user and bulk deletion
.sort-control {
  display: flex;
  align-items: center;
  gap: 6px;
  flex: 1 1 300px;
  min-width: 0;

  .sp-select {
    flex: 1 1 auto;
    min-width: 170px;
    max-width: 280px;
    border-radius: 9px;
    border-color: var(--sp-card-line);
  }

  button {
    margin: 0;
    height: 38px;
    width: auto;
    min-width: 38px;
    padding: 0 10px;
    gap: 6px;
    flex: none;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 500;
    color: var(--sp-card-text);
    background: transparent;
    border: 1px solid var(--sp-card-line);

    svg { width: 16px; height: 16px; margin: 0; }
    &:hover { background: var(--sp-card-hover); }
  }
}

// Opens the storage overview from the footer, next to the totals
.storage-toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-right: auto;
  font-size: 13px;
  font-weight: 500;
  text-decoration: none;

  svg { width: 15px; height: 15px; margin: 0; }
  &:hover, &[aria-expanded='true'] { text-decoration: underline; text-underline-offset: 3px; }
}

.storage-by-user {
  display: grid;
  gap: 2px;
  padding: 12px var(--list-gutter) 16px;
  border-bottom: 1px solid var(--sp-card-line);
  background: color-mix(in srgb, var(--sp-card-text) 3%, transparent);

  .storage-hint { margin: 0 0 6px; font-size: 13px; opacity: 0.75; }
}

.storage-row {
  display: grid;
  width: 100%;
  box-sizing: border-box;
  grid-template-columns: minmax(120px, 240px) minmax(60px, 1fr) auto auto;
  align-items: center;
  gap: 12px;
  margin: 0;
  padding: 8px 10px;
  height: auto;
  border-radius: 8px;
  text-align: left;
  font-size: 13px;
  color: inherit;
  background: none;

  &:hover, &:focus-visible { background: var(--sp-card-hover); }

  .storage-user {
    display: grid;
    min-width: 0;
    strong, small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    small { opacity: 0.7; }
  }

  .storage-bar {
    height: 8px;
    border-radius: 4px;
    background: color-mix(in srgb, var(--sp-card-text) 10%, transparent);
    overflow: hidden;

    span { display: block; height: 100%; border-radius: inherit; background: var(--sp-accent); }
  }

  .storage-size { font-weight: 600; font-variant-numeric: tabular-nums; }
  .storage-count { opacity: 0.7; }
}

@container (max-width: 560px) {
  .storage-row {
    grid-template-columns: minmax(0, 1fr) auto;
    .storage-bar { grid-column: 1 / -1; grid-row: 2; }
    .storage-count { display: none; }
  }
}

.select-all {
  padding: 10px var(--list-gutter);
  border-bottom: 1px solid var(--sp-card-line);
  font-size: 13px;

  label { display: inline-flex; align-items: center; gap: 12px; cursor: pointer; }
  input { width: 18px; height: 18px; margin: 0; accent-color: var(--sp-accent); cursor: pointer; }
}

.bulk-bar {
  position: sticky;
  bottom: 0;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 10px 16px;
  padding: 12px var(--list-gutter);
  border-top: 1px solid var(--sp-accent-line);
  background: color-mix(in srgb, var(--sp-accent) 8%, var(--panel-section-background-color, #fff));
  font-size: 14px;

  .bulk-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    &[inert] { opacity: 0.6; }
  }

  button {
    margin: 0;
    min-height: 36px;
    height: auto;
    width: auto;
    padding: 6px 12px;
    gap: 7px;
    border-radius: 9px;
    font-size: 14px;
    font-weight: 500;

    svg { width: 16px; height: 16px; margin: 0; }
    &.icon-only { padding: 6px; width: 36px; }
    &.danger { background: var(--color-danger); color: #fff; }
  }
}

// The widget uses the uploader's theme and only the rows scroll.
.share-list.compact {
  --sp-card-text: var(--uploader-item-text-color);
  --sp-card-line: color-mix(in srgb, var(--sp-card-text) 12%, transparent);
  --sp-card-hover: color-mix(in srgb, var(--sp-card-text) 5%, transparent);
  --sp-accent: var(--link-color);
  --sp-accent-soft: color-mix(in srgb, var(--sp-accent) 12%, transparent);
  --sp-accent-line: color-mix(in srgb, var(--sp-accent) 30%, transparent);
  --sp-focus: var(--input-border-color-focus);
  --list-gutter: 18px;
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 680px;
  min-height: 0;
  max-height: 100%;
  overflow: hidden;
  border-radius: var(--panel-border-radius);
  background: var(--uploader-item-background-color);
  color: var(--sp-card-text);
  backdrop-filter: blur(10px);

  .shares {
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
  }

  .sp-empty {
    padding: 32px 16px;
    text-align: center;
    font-size: 14px;

    p { margin: 8px 0; }
    button {
      padding: 0;
      height: auto;
      background: none;
      color: var(--sp-accent);
      text-decoration: underline;
    }
  }

  :focus-visible {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}
</style>
