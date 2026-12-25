<template>
  <div class="page-wrap accounts-page">
    <header class="page-heading">
      <div>
        <ElPageHeader content="后台账号管理" />
      </div>
      <ElButton v-if="canManage" type="primary" :disabled="!rolesReady" @click="openCreate"
        >新建账号</ElButton
      >
    </header>

    <ElAlert
      class="security-note"
      type="info"
      :closable="false"
      title="仅超级管理员可管理后台账号。停用将同步撤销该账号的全部有效令牌。"
      show-icon
    />

    <ElCard shadow="never" class="account-card">
      <div class="toolbar">
        <div class="toolbar-title">
          <strong>运营账号</strong>
          <span>{{ total }} 个记录</span>
        </div>
        <ElForm inline @submit.prevent="search">
          <ElFormItem label="查找账号">
            <ElInput v-model="keyword" clearable placeholder="登录名、姓名或邮箱" />
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" @click="search">查询</ElButton>
            <ElButton @click="reset">重置</ElButton>
          </ElFormItem>
        </ElForm>
      </div>

      <ElAlert v-if="loadError" type="error" :title="loadError" :closable="false" show-icon>
        <ElButton size="small" @click="load">重试</ElButton>
      </ElAlert>
      <ElAlert v-if="rolesError" type="warning" :title="rolesError" :closable="false" show-icon>
        <ElButton size="small" @click="loadRoles">重试角色加载</ElButton>
      </ElAlert>
      <ElTable :data="rows" v-loading="loading" row-key="id" stripe>
        <ElTableColumn prop="username" label="登录账号" min-width="155" />
        <ElTableColumn prop="display_name" label="显示名称" min-width="150" />
        <ElTableColumn prop="email" label="邮箱" min-width="190" show-overflow-tooltip>
          <template #default="{ row }">{{ row.email || '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="角色" min-width="220">
          <template #default="{ row }">
            <div class="role-tags">
              <ElTag
                v-for="role in row.roles"
                :key="role.id"
                size="small"
                :type="role.active ? 'info' : 'warning'"
              >
                {{ role.name }}{{ role.active ? '' : '（已停用）' }}
              </ElTag>
              <span v-if="!row.roles.length" class="muted">未分配</span>
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="108">
          <template #default="{ row }">
            <span
              class="status-label"
              :class="{ 'is-active': row.active, 'is-disabled': !row.active }"
            >
              <i />{{ row.active ? '正常' : '已停用' }}
            </span>
          </template>
        </ElTableColumn>
        <ElTableColumn prop="created_at" label="创建时间（UTC）" min-width="185" />
        <ElTableColumn label="操作" fixed="right" width="270">
          <template #default="{ row }">
            <div class="row-actions">
              <ElButton link type="primary" @click="showPermissions(row)">生效权限</ElButton>
              <ElButton
                v-if="canManage"
                link
                type="primary"
                :disabled="!rolesReady"
                @click="openEdit(row)"
                >编辑</ElButton
              >
              <ElDropdown
                v-if="canManage"
                :disabled="actionPending"
                @command="(command: string) => runAction(command, row)"
              >
                <ElButton link type="primary">更多</ElButton>
                <template #dropdown>
                  <ElDropdownMenu>
                    <ElDropdownItem
                      :command="row.active ? 'disable' : 'enable'"
                      :disabled="isCurrent(row)"
                    >
                      {{ row.active ? '停用账号' : '重新启用' }}
                    </ElDropdownItem>
                    <ElDropdownItem command="revoke" :disabled="isCurrent(row)"
                      >撤销全部登录令牌</ElDropdownItem
                    >
                  </ElDropdownMenu>
                </template>
              </ElDropdown>
            </div>
          </template>
        </ElTableColumn>
        <template #empty>
          <div v-if="!loadError" class="empty-state"
            ><span class="empty-mark">—</span><strong>没有匹配的账号</strong
            ><small>可修改关键词，或先创建新后台账号。</small></div
          >
        </template>
      </ElTable>
      <div v-if="!loadError" class="pagination">
        <ElPagination
          v-model:current-page="current"
          v-model:page-size="size"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          @current-change="load"
          @size-change="search"
        />
      </div>
    </ElCard>

    <ElDialog
      v-model="formVisible"
      :title="editing ? '编辑后台账号' : '创建后台账号'"
      width="min(640px, 94vw)"
      :show-close="!saving"
      :close-on-click-modal="!saving"
      :close-on-press-escape="!saving"
      destroy-on-close
      @closed="resetForm"
    >
      <ElForm label-width="118px" class="account-form" :disabled="saving">
        <ElAlert v-if="formError" type="error" :title="formError" :closable="false" show-icon />
        <ElFormItem label="登录账号" required>
          <ElInput
            v-model="form.userName"
            :disabled="editing"
            maxlength="64"
            autocomplete="off"
            placeholder="3–64 位字母、数字、点、下划线或短横线"
          />
        </ElFormItem>
        <ElFormItem label="显示名称" required
          ><ElInput v-model="form.displayName" maxlength="120"
        /></ElFormItem>
        <ElFormItem label="邮箱"><ElInput v-model="form.email" maxlength="190" /></ElFormItem>
        <ElFormItem v-if="!editing" label="初始密码" required>
          <ElInput
            v-model="form.password"
            type="password"
            show-password
            autocomplete="new-password"
          />
          <small class="field-hint">14 至 72 个字节，保存时使用安全哈希。</small>
        </ElFormItem>
        <ElFormItem label="关联作者编号"
          ><ElInput v-model="form.legacyMemberUcode" placeholder="旧站作者 ucode，可留空"
        /></ElFormItem>
        <ElFormItem label="角色" required>
          <ElSelect
            v-model="form.roleIds"
            multiple
            collapse-tags
            collapse-tags-tooltip
            :disabled="editing && selfEditing"
            placeholder="选择至少一个已启用角色"
            class="full-width"
          >
            <ElOption
              v-for="role in assignableRoles"
              :key="role.id"
              :label="role.name"
              :value="role.id"
            >
              <span>{{ role.name }}</span
              ><span v-if="role.code === 'super_admin'" class="role-warning">最高权限</span>
            </ElOption>
          </ElSelect>
          <small class="field-hint" v-if="selfEditing"
            >不能通过此页面调整当前登录账号的角色。</small
          >
          <small class="field-hint" v-else
            >角色变化在账号下一次 API 请求时生效。超级管理员角色拥有全部权限。</small
          >
        </ElFormItem>
        <ElFormItem v-if="editing" label="账号状态">
          <ElSwitch
            v-model="form.active"
            active-text="启用"
            inactive-text="停用"
            :disabled="selfEditing"
          />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton :disabled="saving" @click="formVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="save">保存变更</ElButton>
      </template>
    </ElDialog>

    <ElDialog
      v-model="permissionsVisible"
      title="账号最终生效权限"
      width="min(700px, 94vw)"
      @close="closePermissions"
    >
      <ElAlert
        v-if="permissionError"
        type="error"
        :title="permissionError"
        :closable="false"
        show-icon
      >
        <ElButton size="small" @click="loadPermissions">重试</ElButton>
      </ElAlert>
      <div v-else-if="permissionSnapshot" class="permission-sheet">
        <div class="permission-summary">
          <span>账号状态</span
          ><ElTag :type="permissionSnapshot.active ? 'success' : 'info'">{{
            permissionSnapshot.active ? '已启用' : '已停用，无有效权限'
          }}</ElTag>
        </div>
        <div class="permission-section">
          <h3>角色</h3>
          <div class="role-tags"
            ><ElTag
              v-for="role in permissionSnapshot.roles"
              :key="role.id"
              :type="role.active ? 'info' : 'warning'"
              >{{ role.name }}{{ role.active ? '' : '（停用）' }}</ElTag
            ><span v-if="!permissionSnapshot.roles.length" class="muted">无</span></div
          >
        </div>
        <div class="permission-section">
          <h3>功能权限（合并所有启用角色）</h3>
          <div class="permission-codes"
            ><ElTag v-for="code in permissionSnapshot.permissions" :key="code" effect="plain">{{
              code
            }}</ElTag
            ><span v-if="!permissionSnapshot.permissions.length" class="muted">无</span></div
          >
        </div>
        <div class="permission-section">
          <h3>数据范围</h3>
          <div class="scope-grid">
            <div
              ><span>作者</span
              ><strong>{{ scopeText(permissionSnapshot.dataScopes.authors) }}</strong></div
            >
            <div
              ><span>作品</span
              ><strong>{{ scopeText(permissionSnapshot.dataScopes.books) }}</strong></div
            >
          </div>
        </div>
      </div>
      <ElSkeleton v-else :rows="5" animated />
    </ElDialog>
  </div>
</template>

<script setup lang="ts">
  import { ElMessage, ElMessageBox } from 'element-plus'
  import {
    createV2Account,
    fetchV2AccountPermissions,
    fetchV2Accounts,
    fetchV2Roles,
    revokeV2AccountTokens,
    updateV2Account,
    type V2AccountPermissions,
    type V2AdminAccount,
    type V2Role
  } from '@/api/admin-v2'
  import { useUserStore } from '@/store/modules/user'

  defineOptions({ name: 'AdminAccounts' })
  const userStore = useUserStore()
  const canManage = computed(() => userStore.info.roles?.includes('super_admin') === true)
  const loading = ref(false)
  const loadError = ref('')
  const saving = ref(false)
  const formError = ref('')
  const actionPending = ref(false)
  const keyword = ref('')
  const rows = ref<V2AdminAccount[]>([])
  const roles = ref<V2Role[]>([])
  const rolesReady = ref(false)
  const rolesError = ref('')
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const formVisible = ref(false)
  const permissionsVisible = ref(false)
  const editingId = ref(0)
  const editing = computed(() => editingId.value > 0)
  const selfEditing = computed(() => editingId.value === Number(userStore.info.userId || 0))
  const permissionSnapshot = ref<V2AccountPermissions | null>(null)
  const permissionError = ref('')
  const permissionTarget = ref(0)
  const form = reactive({
    userName: '',
    displayName: '',
    email: '',
    password: '',
    legacyMemberUcode: '',
    roleIds: [] as number[],
    active: true
  })
  const assignableRoles = computed(() => roles.value.filter((role) => role.active === 1))
  const originalRoleIds = ref<number[]>([])
  const roleSetChanged = () =>
    form.roleIds.length !== originalRoleIds.value.length ||
    form.roleIds.some((id) => !originalRoleIds.value.includes(id))
  const errorMessage = (error: unknown, fallback: string) =>
    error instanceof Error ? error.message : fallback
  let listRequest: AbortController | undefined
  let rolesRequest: AbortController | undefined
  let permissionRequest: AbortController | undefined

  const load = async () => {
    listRequest?.abort()
    const controller = new AbortController()
    listRequest = controller
    loading.value = true
    loadError.value = ''
    rows.value = []
    try {
      const result = await fetchV2Accounts(
        { current: current.value, size: size.value, keyword: keyword.value },
        controller.signal
      )
      if (controller.signal.aborted) return
      rows.value = result.records
      total.value = result.total
    } catch (error) {
      if (!controller.signal.aborted) loadError.value = errorMessage(error, '后台账号加载失败。')
    } finally {
      if (listRequest === controller) loading.value = false
    }
  }
  const loadRoles = async () => {
    if (!canManage.value) return
    rolesRequest?.abort()
    const controller = new AbortController()
    rolesRequest = controller
    rolesReady.value = false
    rolesError.value = ''
    try {
      const result = await fetchV2Roles(controller.signal, false)
      if (controller.signal.aborted) return
      roles.value = result.roles
      rolesReady.value = true
    } catch (error) {
      if (!controller.signal.aborted) rolesError.value = errorMessage(error, '角色列表加载失败。')
    }
  }
  const search = () => {
    current.value = 1
    void load()
  }
  const reset = () => {
    keyword.value = ''
    search()
  }
  const isCurrent = (row: V2AdminAccount) => row.id === Number(userStore.info.userId || 0)
  const resetForm = () => {
    formError.value = ''
    originalRoleIds.value = []
    Object.assign(form, {
      userName: '',
      displayName: '',
      email: '',
      password: '',
      legacyMemberUcode: '',
      roleIds: [],
      active: true
    })
  }
  const openCreate = () => {
    editingId.value = 0
    resetForm()
    const firstNonRoot = assignableRoles.value.find((role) => role.code !== 'super_admin')
    if (firstNonRoot) form.roleIds = [firstNonRoot.id]
    formVisible.value = true
  }
  const openEdit = (row: V2AdminAccount) => {
    editingId.value = row.id
    resetForm()
    originalRoleIds.value = row.roles.filter((role) => role.active === 1).map((role) => role.id)
    Object.assign(form, {
      userName: row.username,
      displayName: row.display_name,
      email: row.email,
      password: '',
      legacyMemberUcode: row.legacy_member_ucode || '',
      roleIds: [...originalRoleIds.value],
      active: row.active === 1
    })
    formVisible.value = true
  }
  const save = async () => {
    if (saving.value) return
    formError.value = ''
    const isEditing = editing.value
    const changeRoles = !isEditing || (!selfEditing.value && roleSetChanged())
    if (!form.displayName.trim()) {
      ElMessage.warning('请填写显示名称')
      return
    }
    if (changeRoles && !form.roleIds.length) {
      ElMessage.warning('请至少分配一个角色')
      return
    }
    const passwordBytes = new TextEncoder().encode(form.password).length
    if (!isEditing && (passwordBytes < 14 || passwordBytes > 72 || form.password.includes('\0'))) {
      ElMessage.warning('初始密码需要 14 至 72 个字节且不能包含空字符')
      return
    }
    saving.value = true
    try {
      const addingSuperAdmin =
        changeRoles &&
        form.roleIds.some(
          (id) =>
            !originalRoleIds.value.includes(id) &&
            roles.value.find((role) => role.id === id)?.code === 'super_admin'
        )
      if (
        addingSuperAdmin &&
        !(await confirmAction(
          '超级管理员拥有全部功能权限和数据范围。请确认只将此角色分配给可信人员。',
          '高风险角色授权'
        ))
      )
        return
      const common = {
        displayName: form.displayName.trim(),
        email: form.email.trim(),
        legacyMemberUcode: form.legacyMemberUcode.trim() || null
      }
      if (isEditing) {
        await updateV2Account(editingId.value, {
          ...common,
          ...(changeRoles ? { roleIds: form.roleIds } : {}),
          ...(selfEditing.value ? {} : { active: form.active ? 1 : 0 })
        })
      } else {
        await createV2Account({
          ...common,
          userName: form.userName.trim(),
          password: form.password,
          roleIds: form.roleIds
        })
      }
      form.password = ''
      formVisible.value = false
      await load()
      ElMessage.success(isEditing ? '账号资料已更新' : '后台账号已创建')
    } catch (error) {
      formError.value = errorMessage(error, '保存后台账号失败，请重试。')
    } finally {
      saving.value = false
    }
  }
  const loadPermissions = async () => {
    permissionRequest?.abort()
    const controller = new AbortController()
    permissionRequest = controller
    permissionSnapshot.value = null
    permissionError.value = ''
    try {
      const result = await fetchV2AccountPermissions(permissionTarget.value, controller.signal)
      if (!controller.signal.aborted) permissionSnapshot.value = result
    } catch (error) {
      if (!controller.signal.aborted)
        permissionError.value = errorMessage(error, '生效权限加载失败。')
    }
  }
  const showPermissions = (row: V2AdminAccount) => {
    permissionTarget.value = row.id
    permissionsVisible.value = true
    void loadPermissions()
  }
  const closePermissions = () => {
    permissionRequest?.abort()
    permissionRequest = undefined
    permissionTarget.value = 0
    permissionSnapshot.value = null
    permissionError.value = ''
  }
  const scopeText = (scope: V2AccountPermissions['dataScopes']['authors']) => {
    if (scope === null) return '全部数据'
    if (!scope || (!scope.ids.length && !scope.bookOwners.length)) return '无'
    const ids = scope.ids.length ? `${scope.ids.length} 个指定对象` : ''
    const owners = scope.bookOwners.length ? `${scope.bookOwners.length} 个本人关联作者` : ''
    return [ids, owners].filter(Boolean).join('；')
  }
  const confirmAction = async (message: string, title: string) => {
    try {
      await ElMessageBox.confirm(message, title, {
        type: 'warning',
        distinguishCancelAndClose: true
      })
      return true
    } catch (error) {
      if (error === 'cancel' || error === 'close') return false
      throw error
    }
  }
  const runAction = async (command: string, row: V2AdminAccount) => {
    if (actionPending.value || isCurrent(row) || !['revoke', 'enable', 'disable'].includes(command))
      return
    actionPending.value = true
    try {
      if (command === 'revoke') {
        if (
          !(await confirmAction(
            `撤销「${row.display_name}」的全部登录令牌？此操作会使其当前会话立即失效。`,
            '确认强制下线'
          ))
        )
          return
        const result = await revokeV2AccountTokens(row.id)
        ElMessage.success(`已撤销 ${result.revokedCount} 个令牌`)
        return
      }
      const active = command === 'enable'
      if (
        !(await confirmAction(
          active
            ? `重新启用账号「${row.display_name}」？旧令牌不会恢复。`
            : `停用账号「${row.display_name}」并撤销全部令牌？`,
          active ? '重新启用账号' : '停用账号'
        ))
      )
        return
      await updateV2Account(row.id, { active: active ? 1 : 0 })
      ElMessage.success(active ? '账号已启用，用户需要重新登录' : '账号已停用并撤销登录令牌')
      await load()
    } catch (error) {
      ElMessage.error(errorMessage(error, '后台账号操作失败，请重试。'))
    } finally {
      actionPending.value = false
    }
  }
  const reload = () => {
    if (!listRequest) void load()
    if (!rolesRequest) void loadRoles()
  }
  const suspend = () => {
    listRequest?.abort()
    rolesRequest?.abort()
    listRequest = undefined
    rolesRequest = undefined
    loading.value = false
    rolesReady.value = false
    form.password = ''
    formVisible.value = false
    permissionsVisible.value = false
    closePermissions()
  }
  onMounted(reload)
  onActivated(reload)
  onDeactivated(suspend)
  onBeforeUnmount(suspend)
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .page-heading {
    display: flex;
    gap: 20px;
    align-items: flex-start;
    justify-content: space-between;
    margin: 4px 0 18px;
  }

  .security-note {
    margin-bottom: 16px;
    border-left: 3px solid #6b8a7a;
  }

  .account-card {
    border-color: var(--el-border-color-lighter);
  }

  .toolbar {
    display: flex;
    gap: 16px;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 6px;
  }

  .toolbar-title {
    display: flex;
    gap: 10px;
    align-items: baseline;
    white-space: nowrap;
  }

  .toolbar-title strong {
    font-size: 15px;
    color: var(--el-text-color-primary);
  }

  .toolbar-title span,
  .muted {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  .role-tags,
  .row-actions,
  .permission-codes {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    align-items: center;
  }

  .row-actions {
    flex-wrap: nowrap;
    gap: 5px;
  }

  .status-label {
    display: inline-flex;
    gap: 7px;
    align-items: center;
    font-size: 12px;
  }

  .status-label i {
    width: 7px;
    height: 7px;
    background: #9a9fa0;
    border-radius: 50%;
  }

  .status-label.is-active i {
    background: #54836c;
    box-shadow: 0 0 0 3px rgb(84 131 108 / 12%);
  }

  .status-label.is-disabled {
    color: var(--el-text-color-secondary);
  }

  .pagination {
    display: flex;
    justify-content: flex-end;
    margin-top: 18px;
  }

  .empty-state {
    display: grid;
    gap: 7px;
    justify-items: center;
    padding: 42px 12px;
    color: var(--el-text-color-primary);
  }

  .empty-state small {
    color: var(--el-text-color-secondary);
  }

  .empty-mark {
    font-size: 27px;
    color: #a8b4ad;
  }

  .account-form {
    padding: 8px 8px 0 0;
  }

  .field-hint {
    display: block;
    margin-top: 5px;
    font-size: 12px;
    line-height: 1.55;
    color: var(--el-text-color-secondary);
  }

  .full-width {
    width: 100%;
  }

  .role-warning {
    float: right;
    margin-left: 14px;
    font-size: 11px;
    color: #b16d32;
  }

  .permission-sheet {
    display: grid;
    gap: 18px;
  }

  .permission-summary {
    display: flex;
    gap: 12px;
    align-items: center;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  .permission-section h3 {
    margin: 0 0 9px;
    font-size: 12px;
    font-weight: 600;
    color: var(--el-text-color-secondary);
  }

  .scope-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }

  .scope-grid div {
    display: grid;
    gap: 6px;
    padding: 12px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
  }

  .scope-grid span {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  .scope-grid strong {
    font-size: 13px;
    font-weight: 600;
  }

  @media (width <= 760px) {
    .page-heading,
    .toolbar {
      flex-direction: column;
      align-items: stretch;
    }

    .toolbar :deep(.el-form) {
      display: flex;
      flex-wrap: wrap;
    }

    .scope-grid {
      grid-template-columns: 1fr;
    }
  }
</style>
