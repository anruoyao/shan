<template>
  <div class="page-wrap">
    <ElPageHeader content="角色与权限" />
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
      <ElTable :data="roles" v-loading="loading" row-key="id" stripe>
        <ElTableColumn prop="name" label="角色名称" min-width="150" />
        <ElTableColumn prop="code" label="角色编码" min-width="160" />
        <ElTableColumn label="数据范围" width="140"
          ><template #default="{ row }">{{ scopeLabel(row.data_scope) }}</template></ElTableColumn
        >
        <ElTableColumn label="权限数量" width="110"
          ><template #default="{ row }">{{ row.permissions.length }}</template></ElTableColumn
        >
        <ElTableColumn prop="description" label="说明" min-width="220" show-overflow-tooltip />
        <ElTableColumn v-if="canManage" label="操作" width="100" fixed="right"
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
      <ElForm label-width="100px" :disabled="saving">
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
            <div
              v-for="(items, resource) in groupedPermissions"
              :key="resource"
              class="permission-group"
            >
              <div class="permission-title">{{ resourceLabel(resource) }}</div>
              <ElCheckboxGroup v-model="form.permissions"
                ><ElCheckbox v-for="item in items" :key="item.code" :value="item.code">{{
                  item.label
                }}</ElCheckbox></ElCheckboxGroup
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
    permissions: [] as string[],
    authorCodesText: '',
    bookIdsText: ''
  })
  const groupedPermissions = computed(() =>
    permissions.value.reduce<Record<string, V2Permission[]>>((all, item) => {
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
      roles: '角色权限'
    })[resource] || resource
  const resetForm = () =>
    Object.assign(form, {
      code: '',
      name: '',
      description: '',
      dataScope: 'self',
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
        permissions: form.permissions,
        ...(scopes ? { scopes } : {})
      }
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

  .scope-hint {
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-secondary);
  }
</style>
