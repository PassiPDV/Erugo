<script setup>
import { ref, computed, onMounted, onUnmounted, defineEmits } from 'vue'
import { getUsers, createUser, deleteUser, updateUser, forceResetPassword, signOutUser } from '../../api'
import { UserPen, Trash, UserPlus, CircleX, UserRoundCheck, FolderOpen, KeyRound, LogOut, RefreshCw, ArrowUp, ArrowDown, ArrowUpDown } from 'lucide-vue-next'
import { store } from '../../store'
import { useToast } from 'vue-toastification'
import { niceDate } from '../../utils'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { useSetting } from '../../composables/useSetting'

import { useTranslate, useTolgee } from '@tolgee/vue'

const { t } = useTranslate()
const tolgee = useTolgee(['language'])

const emit = defineEmits(['viewUserShares'])

const toast = useToast()
const confirmDialog = useConfirmDialog()
const users = ref([])
const errors = ref({})

// Subscribe to self_registration_enabled setting - auto-updates when settings change
const { value: selfRegistrationEnabled } = useSetting('self_registration_enabled', 'system.auth', false)

const newUser = ref({})
const editUser = ref({})

// Who is online changes all the time: refresh the list every minute
const onlineMinutes = ref(5)
let refreshTimer = null

onMounted(async () => {
  loadUsers()
  newUser.value = getEmptyUser()
  refreshTimer = setInterval(loadUsers, 60 * 1000)
})

onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})

const loadUsers = () => {
  getUsers().then((data) => {
    users.value = data.users
    if (data.online_minutes) onlineMinutes.value = data.online_minutes
  })
}

const onlineCount = computed(() => users.value.filter((user) => user.is_online).length)

// Sorting: by default online users first, the most recently active on top.
// The choice is remembered in this browser.
const SORT_STORAGE_KEY = 'erugo_users_sort'
const SORTABLE = ['id', 'email', 'name', 'status', 'last_login', 'created']
const readSort = () => {
  try {
    const saved = JSON.parse(localStorage.getItem(SORT_STORAGE_KEY) || 'null')
    if (saved && SORTABLE.includes(saved.key) && ['asc', 'desc'].includes(saved.dir)) return saved
  } catch (e) {
    // storage unavailable or unreadable: use the default
  }
  return { key: 'status', dir: 'desc' }
}
const sort = ref(readSort())

const setSort = (key) => {
  if (sort.value.key === key) {
    sort.value = { key, dir: sort.value.dir === 'asc' ? 'desc' : 'asc' }
  } else {
    // Text columns start A-Z, activity and dates start with the newest
    sort.value = { key, dir: ['email', 'name', 'id'].includes(key) ? 'asc' : 'desc' }
  }
  try {
    localStorage.setItem(SORT_STORAGE_KEY, JSON.stringify(sort.value))
  } catch (e) {
    // not remembered, that's fine
  }
}

const time = (value) => {
  const ms = value ? new Date(value).getTime() : NaN
  return Number.isNaN(ms) ? 0 : ms
}
const text = (value) => (value || '').toString().toLocaleLowerCase()

const compareBy = {
  id: (a, b) => a.id - b.id,
  email: (a, b) => text(a.email).localeCompare(text(b.email)),
  name: (a, b) => text(a.name).localeCompare(text(b.name)),
  // online before offline, then by last activity
  status: (a, b) => Number(!!a.is_online) - Number(!!b.is_online) || time(a.last_activity_at) - time(b.last_activity_at),
  last_login: (a, b) => time(a.last_login_at) - time(b.last_login_at),
  created: (a, b) => time(a.created_at) - time(b.created_at)
}

const sortedUsers = computed(() => {
  const compare = compareBy[sort.value.key] || compareBy.status
  const direction = sort.value.dir === 'asc' ? 1 : -1
  return [...users.value].sort((a, b) => direction * compare(a, b) || a.id - b.id)
})

const ariaSort = (key) => {
  if (sort.value.key !== key) return 'none'
  return sort.value.dir === 'asc' ? 'ascending' : 'descending'
}

// "5 minutes ago", "yesterday" ... in the language Erugo is shown in
const relativeTime = (value) => {
  if (!value) return t.value('settings.users.never')
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return t.value('settings.users.never')

  const seconds = Math.round((date.getTime() - Date.now()) / 1000)
  const units = [
    ['year', 60 * 60 * 24 * 365],
    ['month', 60 * 60 * 24 * 30],
    ['week', 60 * 60 * 24 * 7],
    ['day', 60 * 60 * 24],
    ['hour', 60 * 60],
    ['minute', 60]
  ]
  try {
    const format = new Intl.RelativeTimeFormat(tolgee.value.getLanguage() || 'en', { numeric: 'auto' })
    for (const [unit, size] of units) {
      if (Math.abs(seconds) >= size) return format.format(Math.round(seconds / size), unit)
    }
    return format.format(0, 'minute')
  } catch (e) {
    return niceDate(value)
  }
}

const handleSignOutUser = async (user) => {
  if (user.id === store.userId) {
    toast.error(t.value('settings.users.cannot_sign_out_yourself'))
    return
  }

  const confirmed = await confirmDialog.show({
    title: t.value('settings.users.sign_out_confirm_title'),
    message: t.value('settings.users.sign_out_confirm', { name: user.name || user.email }),
    okText: t.value('settings.users.sign_out'),
    cancelText: t.value('settings.close')
  })

  if (!confirmed) return

  signOutUser(user.id).then(
    () => {
      loadUsers()
      toast.success(t.value('settings.users.signed_out_success', { name: user.name || user.email }))
    },
    () => {
      toast.error(t.value('settings.users.sign_out_failed'))
    }
  )
}

const handleDeleteUserClick = async (id) => {
  if (id === store.userId) {
    toast.error(t.value('settings.users.cannot_delete_yourself'))
    return
  }

  const confirmed = await confirmDialog.show({
    title: t.value('settings.users.delete'),
    message: t.value('confirm_delete_user'),
    okText: t.value('settings.users.delete'),
    cancelText: t.value('settings.close')
  })

  if (confirmed) {
    deleteUser(id).then(
      (data) => {
        loadUsers()
        toast.success(t.value('settings.users.user_deleted_successfully'))
      },
      (error) => {
        toast.error(t.value('settings.users.failed_to_delete_user'))
      }
    )
  }
}

const handleEditUserClick = (user) => {
  editUser.value = user
  editUser.value.admin = user.admin == 1
  editUser.value.must_change_password = user.must_change_password == 1
  editUserFormActive.value = true
}

const addUser = () => {
  newUserFormActive.value = true
}

//expose addUser to parent
defineExpose({
  addUser
})

const newUserFormActive = ref(false)

const newUserFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    newUserFormActive.value = false
  }
}

const editUserFormActive = ref(false)

const editUserFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    editUserFormActive.value = false
  }
}

const resetPasswordFormActive = ref(false)
const resetPasswordUser = ref(null)

const resetPasswordFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    resetPasswordFormActive.value = false
    resetPasswordUser.value = null
  }
}

const saveUser = () => {
  errors.value = {}

  if (newUserFormActive.value) {
    createUser(newUser.value).then(
      (data) => {
        loadUsers()
        newUserFormActive.value = false
        newUser.value = getEmptyUser()
        toast.success(t.value('settings.users.user_created_successfully'))
      },
      (error) => {
        errors.value = error.data.errors
        toast.error(t.value('settings.users.failed_to_create_user'))
      }
    )
  } else if (editUserFormActive.value) {
    updateUser(editUser.value).then(
      (data) => {
        loadUsers()
        editUserFormActive.value = false
        editUser.value = getEmptyUser()
        toast.success(t.value('settings.users.user_updated_successfully'))
      },
      (error) => {
        errors.value = error.data.errors
        toast.error(t.value('settings.users.failed_to_update_user'))
      }
    )
  }
}

const getEmptyUser = () => {
  return {
    email: '',
    password: '',
    password_confirmation: '',
    name: '',
    admin: false,
    must_change_password: false
  }
}

const handleViewUserShares = (user) => {
  emit('viewUserShares', user)
}

const handleForceResetPassword = (user) => {
  if (user.id === store.userId) {
    toast.error(t.value('settings.users.cannot_force_reset_own_password'))
    return
  }

  resetPasswordUser.value = user
  resetPasswordFormActive.value = true
}

const confirmForceResetPassword = () => {
  if (!resetPasswordUser.value) return

  forceResetPassword(resetPasswordUser.value.id).then(
    (data) => {
      loadUsers()
      toast.success(t.value('settings.users.force_reset_password_success'))
      resetPasswordFormActive.value = false
      resetPasswordUser.value = null
    },
    (error) => {
      toast.error(t.value('settings.users.force_reset_password_failed'))
    }
  )
}
</script>

<template>
  <div>
    <div class="online-summary">
      <span class="online-dot" :class="{ online: onlineCount > 0 }"></span>
      <strong>{{ $t('settings.users.online_count', { online: onlineCount, total: users.length }) }}</strong>
      <span class="online-explanation">{{ $t('settings.users.online_explanation', { minutes: onlineMinutes }) }}</span>
      <button class="secondary" @click="loadUsers">
        <RefreshCw />
        {{ $t('settings.users.refresh') }}
      </button>
    </div>
    <table>
      <thead>
        <tr>
          <th :aria-sort="ariaSort('id')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'id' }" @click="setSort('id')">
              {{ $t('settings.users.id') }}
              <ArrowUp v-if="sort.key === 'id' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'id'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th :aria-sort="ariaSort('email')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'email' }" @click="setSort('email')">
              {{ $t('settings.users.email') }}
              <ArrowUp v-if="sort.key === 'email' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'email'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th :aria-sort="ariaSort('name')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'name' }" @click="setSort('name')">
              {{ $t('settings.users.name') }}
              <ArrowUp v-if="sort.key === 'name' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'name'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th>{{ $t('settings.users.account') }}</th>
          <th :aria-sort="ariaSort('status')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'status' }" @click="setSort('status')">
              {{ $t('settings.users.status') }}
              <ArrowUp v-if="sort.key === 'status' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'status'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th :aria-sort="ariaSort('last_login')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'last_login' }" @click="setSort('last_login')">
              {{ $t('settings.users.last_login') }}
              <ArrowUp v-if="sort.key === 'last_login' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'last_login'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th :aria-sort="ariaSort('created')">
            <button type="button" class="sort-button" :class="{ active: sort.key === 'created' }" @click="setSort('created')">
              {{ $t('settings.users.created') }}
              <ArrowUp v-if="sort.key === 'created' && sort.dir === 'asc'" />
              <ArrowDown v-else-if="sort.key === 'created'" />
              <ArrowUpDown v-else />
            </button>
          </th>
          <th>{{ $t('settings.users.actions') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="user in sortedUsers" :key="user.id">
          <td width="1" style="white-space: nowrap">{{ user.id }}</td>
          <td>
            {{ user.email }}
            <div class="tags" v-if="user.id === store.userId || user.admin || user.must_change_password">
              <span v-if="user.id === store.userId" class="you-tag">{{ $t('settings.users.you') }}</span>
              <span v-if="user.admin" class="admin-tag">{{ $t('settings.users.admin') }}</span>
              <span v-if="user.must_change_password" class="must-change-password-tag">
                {{ $t('settings.users.must_change_password') }}
              </span>
            </div>
          </td>
          <td>{{ user.name }}</td>
          <td>
            <template v-if="user.admin">
              {{ $t('settings.users.admin') }}
            </template>
            <template v-else-if="user.is_guest">
              {{ $t('settings.users.guest') }}
            </template>
            <template v-else-if="user.is_restricted">
              {{ $t('settings.users.restricted') }}
            </template>
            <template v-else>
              {{ $t('settings.users.user') }}
            </template>
          </td>
          <td style="white-space: nowrap">
            <span class="status" :class="{ online: user.is_online }">
              <span class="online-dot" :class="{ online: user.is_online }"></span>
              {{ user.is_online ? $t('settings.users.online') : $t('settings.users.offline') }}
            </span>
            <div class="activity-detail" :title="user.last_activity_at ? niceDate(user.last_activity_at) : ''">
              {{ $t('settings.users.last_active') }}: {{ relativeTime(user.last_activity_at) }}
            </div>
          </td>
          <td style="white-space: nowrap">
            <template v-if="user.last_login_at">
              <span :title="niceDate(user.last_login_at)">{{ relativeTime(user.last_login_at) }}</span>
              <div class="activity-detail" v-if="user.last_login_ip">{{ user.last_login_ip }}</div>
            </template>
            <template v-else>{{ $t('settings.users.never') }}</template>
          </td>
          <td>{{ niceDate(user.created_at) }}</td>
          <td width="1" style="white-space: nowrap">
            <button :disabled="user.id === store.userId" @click="handleEditUserClick(user)">
              <UserPen />
              {{ $t('settings.users.edit') }}
            </button>
            <button class="secondary" @click="handleViewUserShares(user)" :disabled="user.is_guest || user.is_restricted">
              <FolderOpen />
              {{ $t('settings.users.view_shares') }}
            </button>
            <button class="secondary" :disabled="user.id === store.userId" @click="handleForceResetPassword(user)">
              <KeyRound />
              {{ $t('settings.users.force_reset_password') }}
            </button>
            <button class="secondary" :disabled="user.id === store.userId" @click="handleSignOutUser(user)">
              <LogOut />
              {{ $t('settings.users.sign_out') }}
            </button>
            <button class="secondary" :disabled="user.id === store.userId" @click="handleDeleteUserClick(user.id)">
              <Trash />
              {{ $t('settings.users.delete') }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <div class="user-form-overlay" :class="{ active: newUserFormActive }" @click="newUserFormClickOutside">
    <div class="user-form">
      <h2>
        <UserPlus />
        {{ $t('settings.users.add') }}
      </h2>
      <p v-html="$t('settings.users.add_user_description')"></p>
      <p v-if="selfRegistrationEnabled">{{ $t('settings.users.add_user_self_registration_tip_on') }}</p>
      <p v-else>{{ $t('settings.users.add_user_self_registration_tip_off') }}</p>
      <div class="input-container">
        <label for="new_user_email">{{ $t('settings.users.email') }}</label>
        <input
          type="email"
          v-model="newUser.email"
          id="new_user_email"
          :placeholder="$t('settings.users.email')"
          required
          :class="{ error: errors.email }"
        />
        <div class="error-message" v-if="errors.email">
          {{ errors.email[0] }}
        </div>
      </div>
      <div class="input-container">
        <label for="new_user_name">{{ $t('settings.users.name') }}</label>
        <input
          type="text"
          v-model="newUser.name"
          id="new_user_name"
          :placeholder="$t('settings.users.name')"
          required
          :class="{ error: errors.name }"
        />
        <div class="error-message" v-if="errors.name">
          {{ errors.name[0] }}
        </div>
      </div>

      <div class="checkbox-container">
        <input type="checkbox" v-model="newUser.admin" id="admin" />
        <label for="admin">{{ $t('settings.users.admin') }}</label>
        <p class="help-text">
          {{ $t('settings.users.admin_help_text') }}
          <br />
          {{ $t('settings.users.admin_help_text_2') }}
        </p>
      </div>

      <div class="button-bar">
        <button @click="saveUser">
          <UserPlus />
          {{ $t('settings.users.add') }}
        </button>
        <button class="secondary close-button" @click="newUserFormActive = false">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: editUserFormActive }" @click="editUserFormClickOutside">
    <div class="user-form">
      <h2>
        <UserPlus />
        {{ $t('settings.title.users.edit', { name: editUser.name }) }}
      </h2>
      <div class="input-container">
        <label for="edit_user_email">{{ $t('settings.users.email') }}</label>
        <input
          type="email"
          v-model="editUser.email"
          id="edit_user_email"
          :placeholder="$t('settings.users.email')"
          required
          :class="{ error: errors.email }"
        />
        <div class="error-message" v-if="errors.email">
          {{ errors.email }}
        </div>
      </div>
      <div class="input-container">
        <label for="edit_user_name">{{ $t('settings.users.name') }}</label>
        <input
          type="text"
          v-model="editUser.name"
          id="edit_user_name"
          :placeholder="$t('settings.users.name')"
          required
          :class="{ error: errors.name }"
        />
        <div class="error-message" v-if="errors.name">
          {{ errors.name }}c
        </div>
      </div>

      <div class="checkbox-container">
        <input type="checkbox" v-model="editUser.admin" id="edit_user_admin" />
        <label for="edit_user_admin">{{ $t('settings.users.admin') }}</label>
        <p class="help-text">
          {{ $t('settings.users.admin_help_text') }}
          <br />
          {{ $t('settings.users.admin_help_text_2') }}
        </p>
      </div>

      <div class="button-bar">
        <button @click="saveUser">
          <UserRoundCheck />
          {{ $t('settings.users.save_changes') }}
        </button>
        <button class="secondary close-button" @click="editUserFormActive = false">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: resetPasswordFormActive }" @click="resetPasswordFormClickOutside">
    <div class="user-form">
      <h2>
        <KeyRound />
        {{ $t('settings.users.force_reset_password') }}
      </h2>
      <p v-if="resetPasswordUser">
        {{ $t('settings.users.confirm_force_reset_password', { name: resetPasswordUser.name }) }}
      </p>
      <div class="button-bar">
        <button @click="confirmForceResetPassword">
          <KeyRound />
          {{ $t('settings.users.force_reset_password') }}
        </button>
        <button class="secondary close-button" @click="resetPasswordFormActive = false; resetPasswordUser = null">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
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

.online-summary {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;

  .online-explanation {
    opacity: 0.7;
    font-size: 0.9em;
  }

  button {
    margin-left: auto;
  }
}

.online-dot {
  display: inline-block;
  width: 9px;
  height: 9px;
  border-radius: 50%;
  background: currentColor;
  opacity: 0.35;
  flex-shrink: 0;

  &.online {
    background: #22a35a;
    opacity: 1;
    box-shadow: 0 0 0 3px rgba(34, 163, 90, 0.2);
  }
}

.status {
  display: inline-flex;
  align-items: center;
  gap: 6px;

  &.online {
    font-weight: 600;
  }
}

.activity-detail {
  font-size: 0.85em;
  opacity: 0.7;
  margin-top: 2px;
}

.tags {
  display: flex;
  gap: 5px;
  margin-top: 5px;
}
.you-tag {
  display: inline-block;
  background: var(--primary-button-background-color);
  color: var(--primary-button-text-color);
  font-size: 12px;
  padding: 2px 5px;
  border-radius: 5px;
  transform: translateY(-1px);
}

.admin-tag {
  display: inline-block;
  background: var(--secondary-button-background-color);
  color: var(--secondary-button-text-color);
  font-size: 12px;
  padding: 2px 5px;
  border-radius: 5px;
  transform: translateY(-1px);
}

.user-form-overlay {
  border-radius: 10px 10px 0 0;
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  z-index: 230;
  opacity: 0;
  pointer-events: none;
  transition: all 0.3s ease;

  h2 {
    margin-bottom: 10px;
    font-size: 24px;
    color: var(--panel-text-color);
    display: flex;
    align-items: center;
    justify-content: center;

    svg {
      width: 24px;
      height: 24px;
      margin-right: 10px;
    }
  }
  .user-form {
    position: absolute;
    bottom: 0;
    left: 50%;
    transform: translate(-50%, 100%);
    width: min(500px, 100vw);
    background: var(--panel-background-color);
    color: var(--panel-text-color);
    padding: 20px;
    border-radius: 10px 10px 0 0;
    box-shadow: 0 0 100px 0 rgba(0, 0, 0, 0.5);
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: flex-start;
    gap: 10px;
    transition: all 0.3s ease;
    padding-bottom: 20px;
    button {
      display: block;
      width: 100%;
    }
  }

  &.active {
    opacity: 1;
    pointer-events: auto;
    .user-form {
      transform: translate(-50%, 0%);
    }
  }
}
</style>
