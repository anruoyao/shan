<template>
  <div class="page-wrap shan-admin">
    <ElPageHeader content="角色与权限" @back="$router.back()" />
    <p class="mt-2 mb-4 text-gray-500"
      >功能权限与数据范围在服务端二次校验；超级管理员角色不可通过此页面修改。</p
    >
    <ElAlert v-if="pageError" type="error" :closable="false" :title="pageError" class="mb-3"
      ><ElButton link type="primary" @click="load">重试加载角色</ElButton></ElAlert
    >
    <ElCard shadow="never">
      <div class="mb-4 flex justify-between"
        ><span>共 {{ roles.length }} 个角色</span
        ><ElButton
          v-if="canManage"
          type="primary"
          :disabled="loading || saving || !!pageError"
          @click="openCreate"
          >新建角色</ElButton
        ></div
      >
      <div v-if="compact" class="record-list" v-loading="loading">
        <article v-for="role in roles" :key="role.id" class="record">
          <div class="record-head"
            ><strong>{{ role.name }}</strong
            ><ElTag>{{
              role.linkedMode ? '旧站责编 / 指定' : scopeLabel(role.data_scope)
            }}</ElTag></div
          >
          <div>{{ role.code }} · {{ role.permissions.length }} 项权限</div>
          <div class="record-note">{{ role.description }}</div>
          <div class="record-actions" v-if="canManage"
            ><ElButton
              v-if="role.code !== 'super_admin'"
              :disabled="loading || saving || !!pageError"
              @click="openEdit(role)"
              >编辑权限</ElButton
            ><span v-else>内置保护</span></div
          >
        </article>
      </div>
      <ElTable v-else :data="roles" v-loading="loading" row-key="id" stripe>
        <ElTableColumn prop="name" label="角色名称" min-width="150" />
        <ElTableColumn prop="code" label="角色编码" min-width="160" />
        <ElTableColumn label="数据范围" width="140"
          ><template #default="{ row }">{{
            row.linkedMode ? '旧站责编 / 指定' : scopeLabel(row.data_scope)
          }}</template></ElTableColumn
        >
        <ElTableColumn label="权限数量" width="110"
          ><template #default="{ row }">{{ row.permissions.length }}</template></ElTableColumn
        >
        <ElTableColumn prop="description" label="说明" min-width="220" show-overflow-tooltip />
        <ElTableColumn v-if="canManage" label="操作" width="100" :fixed="wide ? 'right' : false"
          ><template #default="{ row }"
            ><ElButton
              v-if="row.code !== 'super_admin'"
              link
              type="primary"
              :disabled="loading || saving || !!pageError"
              @click="openEdit(row)"
              >编辑权限</ElButton
            ><span v-else class="text-gray-400">内置保护</span></template
          ></ElTableColumn
        >
      </ElTable>
    </ElCard>

    <ElDialog
      v-model="dialogVisible"
      :title="editing ? '编辑角色权限' : '新建角色'"
      width="min(760px, 94vw)"
      destroy-on-close
      :show-close="!saving"
      :close-on-click-modal="!saving"
      :close-on-press-escape="!saving"
      :before-close="beforeClose"
    >
      <ElForm label-width="100px" :label-position="compact ? 'top' : 'right'" :disabled="saving">
        <ElFormItem v-if="!editing" label="角色编码"
          ><ElInput v-model="form.code" maxlength="64" placeholder="例如 content_editor"
        /></ElFormItem>
        <ElFormItem label="角色名称"><ElInput v-model="form.name" maxlength="120" /></ElFormItem>
        <ElFormItem label="角色说明"
          ><ElInput v-model="form.description" maxlength="500" type="textarea" :rows="2"
        /></ElFormItem>
        <ElFormItem label="数据范围"
          ><ElSelect v-model="form.dataScope"
            ><ElOption label="本人负责的数据" value="self" /><ElOption
              label="管理员指定的数据"
              value="assigned" /></ElSelect
        ></ElFormItem>
        <template v-if="form.dataScope === 'assigned'">
          <ElFormItem label="联动授权">
            <ElCheckbox v-model="form.linkedMode">绑定账号沿用旧站责编范围</ElCheckbox>
            <div class="scope-hint"
              >勾选后，绑定账号的作品范围改为旧站授权区域内本人负责的作品，未分配仅可读。作者按可见作品关联，启停仍需指定作者。独立账号始终只按下方编号授权。</div
            >
          </ElFormItem>
          <ElFormItem label="作者编号（ucode）">
            <ElInput
              v-model="form.authorCodesText"
              type="textarea"
              :rows="2"
              placeholder="输入作者编号，多个编号用逗号或换行分隔"
            />
            <div class="scope-hint">
              填写旧站作者 ucode（正整数，最多 19 位）；每行或用逗号分隔，最多 500
              条。留空则不授予作者范围。
            </div>
          </ElFormItem>
          <ElFormItem label="作品 ID">
            <ElInput
              v-model="form.bookIdsText"
              type="textarea"
              :rows="2"
              placeholder="输入允许查看的作品 ID，多个 ID 用逗号或换行分隔"
            />
            <div class="scope-hint">
              填写作品 ID（正整数，最多 19 位）；每行或用逗号分隔，最多 500
              条。留空则不授予作品范围。
            </div>
          </ElFormItem>
        </template>
        <ElFormItem label="功能权限">
          <div class="permission-groups">
            <p class="scope-hint"
              >作者和作品编号只限制相应资源。全站会员、订单、社区、历史归档、站点与全站统计等权限不受该编号限制，请按职责单独授予。</p
            >
            <div class="record-actions my-3">
              <ElInput
                v-model.trim="filter"
                placeholder="筛选权限名称或权限码"
                clearable
                :maxlength="50"
              />
              <ElCheckbox v-model="selectedOnly"
                >仅看已选 {{ form.permissions.length }} 项</ElCheckbox
              >
            </div>
            <p v-if="!Object.keys(groupedPermissions).length" class="scope-hint"
              >没有符合条件的权限</p
            >
            <div
              v-for="(items, resource) in groupedPermissions"
              :key="resource"
              class="permission-group"
            >
              <div class="permission-title">{{ resourceLabel(resource) }}</div>
              <p v-if="protectedGroups.includes(resource)" class="scope-hint"
                >此项仅独立超级管理员生效，普通角色授权不会解锁入口。</p
              >
              <ElCheckboxGroup v-model="form.permissions"
                ><ElCheckbox
                  v-for="item in items"
                  :key="item.code"
                  :value="item.code"
                  :title="item.code"
                  :disabled="
                    protectedGroups.includes(resource) && !form.permissions.includes(item.code)
                  "
                  >{{ item.label }}</ElCheckbox
                ></ElCheckboxGroup
              >
            </div>
          </div>
        </ElFormItem>
      </ElForm>
      <template #footer
        ><ElButton :disabled="saving" @click="dialogVisible = false">取消</ElButton
        ><ElButton type="primary" :loading="saving" @click="save">保存</ElButton></template
      >
    </ElDialog>
  </div>
</template>

<script setup lang="ts">
  import { useConsoleLayout } from '../useConsoleLayout'
  import { confirmAction } from '@/api/console'
  import { ElMessage } from 'element-plus'
  import {
    createV2Role,
    fetchV2Roles,
    updateV2Role,
    type V2Permission,
    type V2Role
  } from '@/api/admin-v2'
  import { useUserStore } from '@/store/modules/user'
  defineOptions({ name: 'AdminRoles' })
  const { compact, wide } = useConsoleLayout()
  const userStore = useUserStore()
  const canManage = computed(() => userStore.info.roles?.includes('super_admin') === true)
  const loading = ref(false)
  const saving = ref(false)
  const pageError = ref('')
  const roles = ref<V2Role[]>([])
  const permissions = ref<V2Permission[]>([])
  let loadController: AbortController | undefined
  let pageActive = true
  const dialogVisible = ref(false)
  const editing = ref(false)
  const editingId = ref(0)
  const form = reactive({
    code: '',
    name: '',
    description: '',
    dataScope: 'self' as 'self' | 'assigned',
    linkedMode: false,
    permissions: [] as string[],
    authorCodesText: '',
    bookIdsText: ''
  })
  const filter = ref(''),
    selectedOnly = ref(false)
  const protectedGroups = ['accounts', 'roles', 'audit.channel']
  const groupedPermissions = computed(() =>
    permissions.value.reduce<Record<string, V2Permission[]>>((all, item) => {
      if (selectedOnly.value && !form.permissions.includes(item.code)) return all
      if (
        filter.value &&
        !`${item.label} ${item.code} ${resourceLabel(item.resource)}`
          .toLowerCase()
          .includes(filter.value.toLowerCase())
      )
        return all
      ;(all[item.resource] ||= []).push(item)
      return all
    }, {})
  )
  const load = async () => {
    loadController?.abort()
    const controller = new AbortController()
    loadController = controller
    loading.value = true
    pageError.value = ''
    roles.value = []
    permissions.value = []
    try {
      const result = await fetchV2Roles(controller.signal, false)
      if (controller.signal.aborted) return
      roles.value = result.roles
      permissions.value = result.permissions
    } catch (error) {
      if (!controller.signal.aborted)
        pageError.value = error instanceof Error ? error.message : '角色和权限加载失败，请重试。'
    } finally {
      if (!controller.signal.aborted) loading.value = false
      if (loadController === controller) loadController = undefined
    }
  }
  const beforeClose = (done: () => void) => {
    if (!saving.value) done()
  }
  const scopeLabel = (scope: string) =>
    ({ all: '全部数据', self: '本人数据', assigned: '指定数据' })[scope] || scope
  const resourceLabel = (resource: string) =>
    ({
      accounts: '后台账号',
      audit: '操作审计',
      'audit.channel': '渠道接口审计',
      'audit.archive': '审计归档',
      authors: '作者管理',
      books: '作品管理',
      chapters: '章节目录',
      dashboard: '管理总览',
      analytics: '运营统计',
      app: 'App 发布',
      assets: '广告与推广',
      catalog: '栏目和内容',
      channels: '渠道授权',
      club: '书友圈',
      comments: '书评与段评',
      contracts: '作品签约',
      groups: '会员分组',
      media: '图片素材',
      members: '普通会员',
      orders: '充值订单',
      royalties: '稿费结算',
      schema: '模型与字段',
      settings: '搜索与参数',
      site: '网站资料',
      system: '运行与复核',
      roles: '角色权限'
    })[resource] || resource
  watch(dialogVisible, () => {
    filter.value = ''
    selectedOnly.value = false
  })
  const resetForm = () =>
    Object.assign(form, {
      code: '',
      name: '',
      description: '',
      dataScope: 'self',
      linkedMode: false,
      permissions: [],
      authorCodesText: '',
      bookIdsText: ''
    })
  const openCreate = () => {
    if (saving.value) return
    editing.value = false
    editingId.value = 0
    resetForm()
    dialogVisible.value = true
  }
  const openEdit = (role: V2Role) => {
    if (saving.value) return
    editing.value = true
    editingId.value = role.id
    Object.assign(form, {
      code: role.code,
      name: role.name,
      description: role.description,
      dataScope: role.data_scope === 'assigned' ? 'assigned' : 'self',
      linkedMode: !!role.linkedMode,
      permissions: [...role.permissions],
      authorCodesText: (role.scopes?.authors || []).join(', '),
      bookIdsText: (role.scopes?.books || []).join(', ')
    })
    dialogVisible.value = true
  }
  const parseScopeList = (value: string, label: string): string[] | undefined => {
    const items = value
      .split(/[，,\s;；]+/)
      .map((item) => item.trim())
      .filter(Boolean)
    const invalidItem = items.find((item) => !/^[1-9]\d{0,18}$/.test(item))
    if (invalidItem !== undefined) {
      ElMessage.warning(`${label}“${invalidItem}”格式无效，请输入 1 至 19 位正整数`)
      return undefined
    }

    const uniqueItems = [...new Set(items)]
    if (uniqueItems.length > 500) {
      ElMessage.warning(`${label}最多只能指定 500 条`)
      return undefined
    }
    return uniqueItems
  }
  const save = async () => {
    if (saving.value) return
    if (!form.name.trim()) {
      ElMessage.warning('请填写角色名称')
      return
    }
    let scopes: { authors: string[]; books: string[] } | undefined
    if (form.dataScope === 'assigned') {
      const authors = parseScopeList(form.authorCodesText, '作者 ucode')
      if (authors === undefined) return
      const books = parseScopeList(form.bookIdsText, '作品 ID')
      if (books === undefined) return
      scopes = { authors, books }
    }
    saving.value = true
    try {
      const data = {
        name: form.name.trim(),
        description: form.description.trim(),
        dataScope: form.dataScope,
        linkedMode: form.dataScope === 'assigned' && form.linkedMode,
        permissions: form.permissions,
        ...(scopes ? { scopes } : {})
      }
      const prior = editing.value
        ? roles.value.find((role) => role.id === editingId.value)?.permissions || []
        : []
      const added = data.permissions.filter((code) => !prior.includes(code))
      const removed = prior.filter((code) => !data.permissions.includes(code))
      const changes = [
        `角色「${data.name}」：共 ${data.permissions.length} 项，新增 ${added.length}、移除 ${removed.length} 项。`,
        data.linkedMode
          ? '绑定账号将按旧站实时责编和区域授权。'
          : scopeLabel(data.dataScope) + '。',
        editing.value ? '将影响所有使用该角色的账号。' : '尚未分配给任何账号。'
      ]
      if (!(await confirmAction(changes.join(''), '复核角色权限')) || !pageActive) return
      if (editing.value) await updateV2Role(editingId.value, data)
      else await createV2Role({ ...data, code: form.code.trim() })
      if (pageActive) {
        dialogVisible.value = false
        await load()
        ElMessage.success('角色权限已保存')
      }
    } catch (error) {
      if (pageActive)
        ElMessage.error(error instanceof Error ? error.message : '角色保存失败，请重试。')
    } finally {
      saving.value = false
    }
  }
  const deactivate = () => {
    pageActive = false
    loadController?.abort()
    loadController = undefined
    loading.value = false
    dialogVisible.value = false
    roles.value = []
    permissions.value = []
  }
  onMounted(() => {
    void load()
  })
  onActivated(() => {
    pageActive = true
    if (!loadController) void load()
  })
  onDeactivated(deactivate)
  onBeforeUnmount(deactivate)
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .permission-groups {
    width: 100%;
  }

  .permission-group {
    padding: 12px 0;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  .permission-title {
    margin-bottom: 8px;
    font-weight: 600;
  }

  .permission-groups :deep(.el-checkbox) {
    height: auto;
    min-height: 36px;
    line-height: 1.5;
    max-width: 100%;
    white-space: normal;
  }
  .permission-groups :deep(.el-checkbox__label) {
    white-space: normal;
    overflow-wrap: anywhere;
  }

  .scope-hint {
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-secondary);
  }
</style>
