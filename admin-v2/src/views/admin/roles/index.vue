<template>
  <DeskPage
    title="角色与权限"
    placeholder="按原后台角色编码搜索"
    :loading="loading"
    :total="result?.total"
    :failure="failure"
    @query="(filter) => load('/roles', filter)"
  >
    <template #header>
      <a
        class="text-theme"
        href="/admin.php?p=/Role/index"
        target="_blank"
        rel="noopener noreferrer"
        >前往原后台管理角色 ↗</a
      >
      <ElButton
        v-if="writeEnabled"
        :disabled="unresolved"
        type="primary"
        size="small"
        @click="openCreate"
        >新增编辑组</ElButton
      >
    </template>
    <ElAlert v-if="result && !writeEnabled" type="info" :closable="false" class="mb-3"
      >角色、区域和菜单来自旧后台。当前环境未开启专用 RBAC
      写入连接，本页保持只读；启用后可维护角色说明、管辖区域和菜单动作。</ElAlert
    >
    <OperationResult v-model="operation" @success="load('/roles')" />
    <p class="record-note"
      >总编（R103）与内置管理员同等管理。作者站内信单独授权；其他角色按勾选的动作及数据范围执行。</p
    >
    <article v-for="row in result?.records" :key="row.code" class="record">
      <div class="record-head"
        ><strong>{{ row.name || `角色 ${row.code}` }}</strong
        ><ElTag>{{ row.levels?.length || 0 }} 项原站授权</ElTag></div
      >
      <p class="record-note">{{ row.code }} · {{ row.description || '未填写说明' }}</p>
      <p>区域：{{ row.areas?.join('、') || '未分配' }}</p>
      <div class="record-actions"
        ><ElButton type="primary" link @click="inspect(row.code)">查看详情</ElButton
        ><ElButton v-if="writeEnabled" :disabled="unresolved" link @click="inspect(row.code, true)"
          >编辑角色权限</ElButton
        ></div
      >
      <details v-if="row.levels?.length"
        ><summary class="cursor-pointer">展开授权路径</summary
        ><p v-for="level in row.levels" :key="level" class="record-note">{{ level }}</p></details
      >
    </article>
    <ElDrawer v-model="show" title="角色详情" append-to-body size="min(100%, 560px)">
      <section class="shan-admin" v-loading="detailLoading"
        ><ElAlert
          v-if="detailFailure"
          :closable="false"
          type="warning"
          :title="detailFailure"
        /><template v-if="detail"
          ><article class="record"
            ><strong>{{ detail.name }} · {{ detail.code }}</strong
            ><p>{{ detail.description || '未填写说明' }}</p
            ><p>管辖区域：{{ detail.areas.join('、') || '未分配' }}</p></article
          ><ElButton
            v-if="writeEnabled"
            :disabled="unresolved"
            type="primary"
            @click="openEditor(detail)"
            >编辑角色权限</ElButton
          ><ul class="mt-4"
            ><li v-for="path in detail.levels" :key="path" class="record-note">{{ path }}</li></ul
          ></template
        ></section
      >
    </ElDrawer>
    <ElDialog
      v-model="editorVisible"
      :title="editing ? '编辑角色权限' : '新增编辑组'"
      width="min(680px, 94vw)"
      destroy-on-close
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      :show-close="!saving"
    >
      <ElAlert
        v-if="editorError"
        type="error"
        :closable="false"
        :title="editorError"
        class="mb-3"
      />
      <ElForm label-position="top">
        <ElFormItem label="角色名称" required
          ><ElInput v-model="form.name" maxlength="30"
        /></ElFormItem>
        <ElFormItem label="角色说明"
          ><ElInput v-model="form.description" maxlength="50"
        /></ElFormItem>
        <ElFormItem label="管辖区域" required
          ><ElCheckboxGroup v-model="form.areas"
            ><ElCheckbox v-for="area in meta?.areas || []" :key="area.code" :value="area.code"
              >{{ area.name }}（{{ area.code }}）</ElCheckbox
            ></ElCheckboxGroup
          ></ElFormItem
        >
        <ElFormItem :label="`菜单和动作 · 已选 ${form.levels.length} 项`" required>
          <ElInput
            v-model="filter"
            clearable
            placeholder="按菜单名称或权限路径查找"
            aria-label="查找菜单和动作"
          />
          <ElCheckboxGroup v-model="form.levels" class="permission-list">
            <div
              v-for="menu in visibleMenus"
              :key="menu.mcode"
              class="permission-row"
              :style="{ paddingInlineStart: `${menu.depth * 12}px` }"
            >
              <strong>{{ menu.name }}</strong
              ><small v-if="Number(menu.status) === 0" class="record-note"> · 旧菜单停用</small>
              <div class="permission-actions">
                <ElCheckbox
                  v-for="action in menu.actions"
                  :key="action.level"
                  :value="action.level"
                  :title="action.level"
                  >{{ action.label }}</ElCheckbox
                >
              </div>
            </div>
            <p v-if="!visibleMenus.length" class="record-note">没有匹配的菜单动作</p>
          </ElCheckboxGroup>
          <details v-if="historical.length" class="mt-2 w-full">
            <summary class="cursor-pointer"
              >保留 {{ historical.length }} 项旧角色已有、但不在当前菜单中的授权</summary
            >
            <p v-for="level in historical" :key="level" class="record-note">{{ level }}</p>
          </details>
        </ElFormItem>
        <ElAlert type="warning" :closable="false"
          >不要勾选不属于工作职责的高风险动作。保存前会再次检查旧后台菜单、区域和角色版本。</ElAlert
        >
      </ElForm>
      <template #footer
        ><ElButton :disabled="saving" @click="editorVisible = false">取消</ElButton
        ><ElButton
          type="primary"
          :loading="saving"
          :disabled="!writeEnabled || unresolved"
          @click="submit"
          >确认提交</ElButton
        ></template
      >
    </ElDialog>
  </DeskPage>
</template>

<script setup lang="ts">
  import DeskPage from '../DeskPage.vue'
  import OperationResult from '../OperationResult.vue'
  import {
    confirmAction,
    queryConsole,
    sendCommand,
    useConsoleQuery,
    explain,
    type OpResult
  } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  defineOptions({ name: 'AdminRoles' })
  type Area = { code: string; name: string }
  type Role = {
    id?: number
    code: string
    name: string
    description?: string
    areas: string[]
    levels: string[]
    version?: string
  }
  type Menu = {
    mcode: string
    pcode: string
    name: string
    status: number | string
    actions: { level: string; label: string }[]
  }
  type Meta = { writeEnabled: boolean; areas: Area[]; menus: Menu[] }
  const { result, loading, failure, load } = useConsoleQuery<
    V2Page<Role> & { writeEnabled: boolean }
  >()
  const meta = ref<Meta>(),
    detail = ref<Role>(),
    show = ref(false),
    detailLoading = ref(false),
    detailFailure = ref('')
  const editorVisible = ref(false),
    editing = ref<Role>(),
    saving = ref(false),
    operation = ref<OpResult>(),
    editorError = ref('')
  const unresolved = computed(() => operation.value?.state === 'pending')
  const filter = ref('')
  const form = reactive({
    name: '',
    description: '',
    areas: [] as string[],
    levels: [] as string[],
    version: ''
  })
  const writeEnabled = computed(
    () => result.value?.writeEnabled === true && meta.value?.writeEnabled === true
  )
  const menuRows = computed(() => {
    const menus = meta.value?.menus || []
    const rows: (Menu & { depth: number })[] = []
    const visited = new Set<string>()
    function visit(menu: Menu, depth: number) {
      if (visited.has(menu.mcode)) return
      visited.add(menu.mcode)
      rows.push({ ...menu, depth: Math.min(depth, 3) })
      for (const child of menus) if (child.pcode === menu.mcode) visit(child, depth + 1)
    }
    for (const menu of menus) if (menu.pcode === '0' || !menu.pcode) visit(menu, 0)
    for (const menu of menus) visit(menu, 0)
    return rows
  })
  const visibleMenus = computed(() => {
    const term = filter.value.trim().toLowerCase()
    return menuRows.value.filter(
      (menu) =>
        !term ||
        menu.name.toLowerCase().includes(term) ||
        menu.actions.some((action) => action.level.toLowerCase().includes(term))
    )
  })
  const historical = computed(() => {
    const known = new Set(
      menuRows.value.flatMap((menu) => menu.actions.map((action) => action.level))
    )
    return form.levels.filter((level) => !known.has(level))
  })
  onMounted(async () => {
    try {
      meta.value = await queryConsole<Meta>('/legacy-rbac/meta')
    } catch (error) {
      editorError.value = explain(error)
    }
  })
  function reset() {
    filter.value = ''
    Object.assign(form, { name: '', description: '', areas: [], levels: [], version: '' })
  }
  async function inspect(code: string, edit = false) {
    detailFailure.value = ''
    detail.value = undefined
    detailLoading.value = true
    show.value = true
    try {
      detail.value = await queryConsole<Role>(`/roles/${encodeURIComponent(code)}`)
      if (edit && show.value) openEditor(detail.value)
    } catch (error) {
      detailFailure.value = explain(error)
    } finally {
      detailLoading.value = false
    }
  }
  function openCreate() {
    reset()
    editing.value = undefined
    editorError.value = ''
    editorVisible.value = true
  }
  function openEditor(row: Role) {
    if (unresolved.value) return
    show.value = false
    filter.value = ''
    editing.value = row
    editorError.value = ''
    Object.assign(form, {
      name: row.name,
      description: row.description || '',
      areas: [...row.areas],
      levels: [...row.levels],
      version: row.version || ''
    })
    editorVisible.value = true
  }
  async function submit() {
    if (saving.value || unresolved.value || !writeEnabled.value) return
    editorError.value = ''
    if (!form.name.trim() || !form.areas.length || !form.levels.length) {
      editorError.value = '请填写角色名称、至少一个区域和一项菜单动作。'
      return
    }
    saving.value = true
    try {
      if (
        !(await confirmAction(
          `确认${editing.value ? '更新' : '新增'}编辑组「${form.name}」？包含 ${form.areas.length} 个区域、${form.levels.length} 项权限；会影响该组账号。`
        )) ||
        !editorVisible.value
      )
        return
      const payload = editing.value
        ? {
            name: form.name,
            description: form.description,
            areas: form.areas,
            levels: form.levels,
            version: form.version
          }
        : { name: form.name, description: form.description, areas: form.areas, levels: form.levels }
      const response = await sendCommand(
        editing.value ? `/roles/${encodeURIComponent(editing.value.code)}` : '/roles',
        payload,
        editing.value ? 'PUT' : 'POST'
      )
      if (response.state === 'failed') throw new Error(response.message || '未提交，请重新核对。')
      operation.value = response
      editorVisible.value = false
      await load('/roles')
    } catch (error) {
      editorError.value = explain(error)
    } finally {
      saving.value = false
    }
  }
</script>
<style scoped>
  .permission-list {
    width: 100%;
    max-height: min(36vh, 360px);
    overflow-y: auto;
    margin-top: 8px;
    padding: 8px;
    border: 1px solid var(--el-border-color);
    border-radius: 8px;
  }
  .permission-row {
    padding-block: 6px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    overflow-wrap: anywhere;
  }
  .permission-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0 12px;
  }
  .permission-actions :deep(.el-checkbox) {
    margin-right: 0;
  }
</style>
