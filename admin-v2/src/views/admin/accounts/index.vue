<template>
  <div class="page-wrap accounts-page shan-admin">
    <header class="page-heading">
      <div>
        <ElPageHeader content="后台账号管理" @back="$router.back()" />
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
      <div v-if="compact" v-loading="loading" class="record-list">
        <ElEmpty v-if="!loading && !loadError && !rows.length" description="没有匹配的账号" />
        <article class="record" v-for="row in rows" :key="row.id">
          <div class="record-head"
            ><strong>{{ row.display_name || row.username }}</strong
            ><ElTag :type="row.active ? 'success' : 'warning'">{{
              row.active ? '正常' : '已停用'
            }}</ElTag></div
          >
          <div>{{ row.username }} · #{{ row.id }}</div>
          <div class="record-note">{{
            row.roles.map((r) => r.name + (r.active ? '' : '（停用）')).join('、') || '未分配角色'
          }}</div>
          <div class="record-actions">
            <ElButton @click="showPermissions(row)">生效权限</ElButton>
            <ElButton v-if="canManage" :disabled="!rolesReady" @click="openEdit(row)"
              >编辑</ElButton
            >
          </div>
          <details
            ><summary>账号资料与安全</summary><p>{{ row.email || '未设置邮箱' }}</p>
            <p class="record-note">创建于 {{ row.created_at }} UTC</p>
            <div v-if="canManage && !isCurrent(row)" class="record-actions">
              <ElButton
                :disabled="actionPending"
                @click="runAction(row.active ? 'disable' : 'enable', row)"
                >{{ row.active ? '停用账号' : '启用账号' }}</ElButton
              >
              <ElButton :disabled="actionPending" @click="runAction('revoke', row)"
                >撤销登录</ElButton
              >
            </div>
          </details>
        </article>
      </div>
      <ElTable v-else :data="rows" v-loading="loading" row-key="id" stripe>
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
        <ElTableColumn label="操作" :fixed="wide ? 'right' : false" width="235">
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
          :layout="pager"
          @current-change="load"
          @size-change="search"
          ><span>{{ current }} / {{ Math.max(1, Math.ceil(total / size)) }}</span></ElPagination
        >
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
      <ElForm
        label-width="118px"
        :label-position="compact ? 'top' : 'right'"
        class="account-form"
        :disabled="saving"
      >
        <ElAlert v-if="formError" type="error" :title="formError" :closable="false" show-icon />
        <ElFormItem v-if="!editing" label="登录方式">
          <ElRadioGroup v-model="joint" @change="changeMode">
            <ElRadioButton :value="false">独立 V2</ElRadioButton>
            <ElRadioButton :value="true">双端开通</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <template v-if="!editing && joint">
          <ElFormItem label="① 旧管理员">
            <div
              >已有账号可跳过创建。新同事先在
              <a
                class="text-theme"
                href="/admin.php?p=/User/index"
                target="_blank"
                rel="noopener noreferrer"
                >旧后台 → 用户新增</a
              >
              设置登录密码、角色和区域，启用后返回。旧后台账号由原系统管理。</div
            >
          </ElFormItem>
          <ElFormItem label="② 核对身份" required>
            <div class="scope-grid w-full">
              <ElInput
                v-model.trim="legacyId"
                inputmode="numeric"
                maxlength="10"
                placeholder="管理员 ID（非序号）"
              />
              <ElInput
                v-model.trim="legacyUcode"
                inputmode="numeric"
                maxlength="18"
                placeholder="用户编码 ucode"
              />
            </div>
            <small class="field-hint"
              >③ 下方设置 V2
              别名与权限上限。核对并确认后才创建和绑定；失败不会撤回已在旧端完成的开通。</small
            >
          </ElFormItem>
        </template>
        <ElFormItem :label="joint ? 'V2 别名' : '登录账号'" required>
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
        <ElFormItem v-if="!editing && !joint" label="初始密码" required>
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
        <ElButton type="primary" :loading="saving" @click="save">{{
          joint ? '核对并开通 V2' : '保存变更'
        }}</ElButton>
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
          <h3>旧后台管理员身份</h3>
          <template v-if="permissionSnapshot.legacy">
            <p
              >管理员 #{{ permissionSnapshot.legacy.legacyId }} · 编码
              {{ permissionSnapshot.legacy.legacyUcode }}</p
            >
            <p v-if="permissionSnapshot.legacy.enabled"
              >旧角色 {{ permissionSnapshot.legacy.roles.join('、') || '内置身份' }} · 区域
              {{ permissionSnapshot.legacy.areas.join('、') }}</p
            >
            <p v-else>旧站授权不可用，请核对身份、区域、角色或交接开关。</p>
            <details v-if="permissionSnapshot.legacy.excluded.length" class="my-3">
              <summary class="cursor-pointer"
                >未生效的 V2 授权 · {{ permissionSnapshot.legacy.excluded.length }} 项</summary
              >
              <p
                >下列权限已由 V2
                角色授予，但未通过旧站核验。请核对旧角色的操作地址。联动账号不能管理 V2
                角色和账号，也不能读取渠道接口审计。</p
              >
              <div class="permission-codes"
                ><ElTag
                  type="warning"
                  v-for="code in permissionSnapshot.legacy.excluded"
                  :key="code"
                  >{{ code }}</ElTag
                ></div
              >
            </details>
            <ElButton v-if="canManage" type="danger" plain :loading="linking" @click="saveLink"
              >解绑并停用</ElButton
            >
          </template>
          <template
            v-else-if="
              canManage &&
              permissionTarget !== Number(userStore.info.userId) &&
              !permissionSnapshot.roles.some((r) => r.code === 'super_admin')
            "
          >
            <p class="muted">仅绑定已开通的旧管理员，不是前台作者。绑定后只从旧后台登录。</p>
            <div class="scope-grid">
              <ElInput
                v-model.trim="legacyId"
                inputmode="numeric"
                maxlength="10"
                placeholder="旧管理员 ID"
              />
              <ElInput
                v-model.trim="legacyUcode"
                inputmode="numeric"
                maxlength="18"
                placeholder="旧管理员编码 ucode"
              />
            </div>
            <ElButton
              class="mt-2"
              :loading="linking"
              :disabled="!permissionSnapshot.active || !legacyId || !legacyUcode"
              type="primary"
              plain
              @click="saveLink"
              >核对并绑定旧账号</ElButton
            >
          </template>
          <p v-else>独立 V2 登录</p>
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
          <h3
            >功能权限{{
              permissionSnapshot.legacy ? '（与旧后台实时取交集）' : '（合并所有启用角色）'
            }}</h3
          >
          <div class="permission-codes"
            ><ElTag v-for="code in permissionSnapshot.permissions" :key="code" effect="plain">{{
              code
            }}</ElTag
            ><span v-if="!permissionSnapshot.permissions.length" class="muted">无</span></div
          >
        </div>
        <div class="permission-section">
          <h3>V2 静态数据范围</h3>
          <p v-if="permissionSnapshot.legacy"
            >联动角色另按实时区域与责编归属过滤，未分配作品仅可查看。</p
          >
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
    changeLegacyLink,
    createV2Account,
    fetchV2AccountPermissions,
    fetchV2Accounts,
    fetchV2Roles,
    previewLegacyLink,
    revokeV2AccountTokens,
    updateV2Account,
    type V2AccountPermissions,
    type V2AdminAccount,
    type V2Role
  } from '@/api/admin-v2'
  import { useUserStore } from '@/store/modules/user'
  import { useConsoleLayout } from '../useConsoleLayout'

  defineOptions({ name: 'AdminAccounts' })
  const { compact, wide, pager } = useConsoleLayout()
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
  const joint = ref(false)
  function changeMode() {
    form.password = ''
    form.roleIds = []
  }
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
  const assignableRoles = computed(() =>
    roles.value.filter((role) => role.active === 1 && (!joint.value || role.code !== 'super_admin'))
  )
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
    joint.value = false
    legacyId.value = legacyUcode.value = ''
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
    if (
      !isEditing &&
      !joint.value &&
      (passwordBytes < 14 || passwordBytes > 72 || form.password.includes('\0'))
    ) {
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
        const legacy = joint.value ? await verifyChoice(0) : undefined
        if (!formVisible.value || (joint.value && !legacy)) return
        await createV2Account({
          ...common,
          userName: form.userName.trim(),
          ...(legacy ? { legacy } : { password: form.password }),
          roleIds: form.roleIds
        })
      }
      const wasJoint = joint.value
      form.password = ''
      formVisible.value = false
      await load()
      ElMessage.success(
        isEditing
          ? '账号资料已更新'
          : wasJoint
            ? '已开通并绑定，请重新登录旧后台进入 V2'
            : '后台账号已创建'
      )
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
  const legacyId = ref('')
  const legacyUcode = ref('')
  const linking = ref(false)
  async function verifyChoice(id: number) {
    const choice = { legacyId: legacyId.value, legacyUcode: legacyUcode.value }
    if (!choice.legacyId || !choice.legacyUcode) throw new Error('请填写旧管理员 ID 与编码。')
    const info = await previewLegacyLink(id, choice)
    const target = id ? `V2 #${id}` : `新账号「${form.userName.trim()}」`
    if (
      !(await confirmAction(
        `${target} 将绑定旧管理员「${info.name}」 #${info.legacyId}（编码 ${info.legacyUcode}）。角色 ${info.roles.join('、') || '内置身份'}，区域 ${info.areas.join('、')}。仅允许从旧后台登录，原有 V2 会话将被撤销。`,
        '确认登录身份与权限范围'
      ))
    )
      return
    return { ...choice, version: info.version }
  }
  async function saveLink() {
    const id = permissionTarget.value
    const previous = permissionSnapshot.value?.legacy
    const refId = previous?.legacyId ?? legacyId.value
    const code = previous?.legacyUcode ?? legacyUcode.value
    if (linking.value || !id) return
    linking.value = true
    try {
      const choice = previous ? { legacyId: refId, legacyUcode: code } : await verifyChoice(id)
      if (
        !choice ||
        (previous &&
          !(await confirmAction('解除绑定将停用此账号，并撤销现有 V2 登录。', '核对管理员身份'))) ||
        permissionTarget.value !== id
      )
        return
      await changeLegacyLink(id, {
        action: previous ? 'unlink' : 'link',
        ...choice
      })
      ElMessage.success(previous ? '已解绑并停用' : '已绑定，请重新登录旧后台')
      if (permissionTarget.value === id) await loadPermissions()
      await load()
    } catch (e) {
      ElMessage.error(errorMessage(e, '身份绑定失败，请重新核对。'))
    } finally {
      linking.value = false
    }
  }
  const showPermissions = (row: V2AdminAccount) => {
    legacyId.value = legacyUcode.value = ''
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
    border-left: 3px solid var(--el-color-primary);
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
    background: var(--el-color-primary);
    box-shadow: 0 0 0 3px var(--el-color-primary-light-9);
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
    color: var(--el-text-color-placeholder);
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
