<template>
  <DeskPage
    title="管理员"
    placeholder="原后台账号或管理员编码"
    :loading="loading"
    :total="result?.total"
    :failure="failure"
    @query="(filter) => load('/accounts', filter)"
  >
    <template #header>
      <a
        class="text-theme"
        href="/admin.php?p=/User/index"
        target="_blank"
        rel="noopener noreferrer"
        >前往原后台管理账号 ↗</a
      >
      <ElButton
        v-if="writeEnabled"
        :disabled="unresolved"
        type="primary"
        size="small"
        @click="openCreate"
        >新增管理员</ElButton
      >
    </template>
    <ElAlert v-if="result && !writeEnabled" type="info" :closable="false" class="mb-3"
      >旧后台账号仍是权威目录。当前环境未开启专用 RBAC
      写入连接，因此本页只读；配置后可在这里新增、停用和分配编辑组。</ElAlert
    >
    <OperationResult v-model="operation" @success="load('/accounts')" />
    <p class="record-note"
      >账号、真实姓名、启停状态及编辑组均来自旧后台；不会复制密码或另建一份登录账号。</p
    >
    <article class="record" v-for="row in result?.records" :key="row.id">
      <div class="record-head"
        ><strong>{{ row.name }}</strong
        ><ElTag :type="Number(row.active) === 1 ? 'success' : 'info'">{{
          Number(row.active) === 1 ? '启用' : '停用'
        }}</ElTag></div
      >
      <p class="record-note"
        >{{ row.realname || '未填写姓名' }} · 编码 {{ row.code }} · 登录
        {{ row.login_count ?? 0 }} 次 · 角色 {{ row.roles?.join('、') || '未分配' }}</p
      >
      <div class="record-actions">
        <ElButton type="primary" link @click="inspect(row.id)">查看详情与权限</ElButton>
        <ElButton
          v-if="writeEnabled && !protectedAccount(row.id, row.code)"
          :disabled="unresolved"
          link
          @click="inspect(row.id, true)"
          >编辑账号与编辑组</ElButton
        >
      </div>
    </article>
    <ElDrawer v-model="show" title="管理员详情" append-to-body size="min(100%, 520px)">
      <section class="shan-admin" v-loading="detailLoading">
        <ElAlert v-if="detailFailure" :closable="false" type="warning" :title="detailFailure" />
        <template v-if="detail">
          <article class="record"
            ><strong>{{ detail.username }} · {{ detail.realname || '未填写姓名' }}</strong
            ><p
              >ucode {{ detail.ucode }} · {{ Number(detail.status) === 1 ? '已启用' : '已停用' }}</p
            ><p class="record-note"
              >编辑组：{{ detail.roles.map((item) => item.name).join('、') || '未分配' }}</p
            ></article
          >
          <ElButton
            v-if="writeEnabled && !protectedAccount(detail.id, detail.ucode)"
            :disabled="unresolved"
            type="primary"
            @click="openEdit(detail)"
            >编辑这个账号</ElButton
          >
          <template v-if="grants">
            <h3 class="record-title mt-4">{{
              grants.founder
                ? '内置总管理员 · 有效权限'
                : grants.chief
                  ? '总编 · 有效权限'
                  : 'V2 有效权限'
            }}</h3>
            <p class="record-note"
              >管辖区域：{{ grants.areas.join('、') }} · {{ grants.actions.length }} 项权限</p
            >
            <ul class="grant-list">
              <li v-for="action in grants.actions" :key="action.code">{{ action.label }}</li>
            </ul>
          </template>
        </template>
      </section>
    </ElDrawer>
    <ElDialog
      v-model="editorVisible"
      :title="editing ? '编辑旧后台管理员' : '新增旧后台管理员'"
      width="min(560px, 94vw)"
      destroy-on-close
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      :show-close="!saving"
      @closed="form.password = ''"
    >
      <ElAlert
        v-if="editorError"
        type="error"
        :closable="false"
        :title="editorError"
        class="mb-3"
      />
      <ElForm label-position="top" @submit.prevent="submit">
        <ElFormItem label="登录账号" required
          ><ElInput v-model="form.username" :disabled="!!editing" maxlength="30"
        /></ElFormItem>
        <ElFormItem label="真实姓名" required
          ><ElInput v-model="form.realname" maxlength="30"
        /></ElFormItem>
        <ElFormItem v-if="!editing" label="初始密码" required
          ><ElInput
            v-model="form.password"
            type="password"
            show-password
            maxlength="72"
            autocomplete="new-password"
          /><small class="record-note"
            >12–72 位半角字符，不含空格。仅创建时设置；编辑时不会读取或修改密码。</small
          ></ElFormItem
        >
        <ElFormItem label="账号状态"
          ><ElSwitch v-model="form.status" active-text="启用" inactive-text="停用"
        /></ElFormItem>
        <ElFormItem label="所属编辑组" required
          ><ElCheckboxGroup v-model="form.roles"
            ><ElCheckbox v-for="role in meta?.roles || []" :key="role.code" :value="role.code"
              >{{ role.name }}（{{ role.code }}）</ElCheckbox
            ></ElCheckboxGroup
          ></ElFormItem
        >
        <ElAlert v-if="editing?.id === 1" type="warning" :closable="false"
          >内置管理员不可通过新后台修改，避免把恢复账号锁出系统。</ElAlert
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
  defineOptions({ name: 'AdminAccounts' })
  type Role = { code: string; name: string }
  type Operator = {
    id: number
    code: string
    name: string
    realname?: string
    active: number | string
    login_count?: number
    roles: string[]
  }
  type Detail = {
    id: number
    ucode: string
    username: string
    realname: string
    status: number | string
    roles: Role[]
    version: string
  }
  type Meta = { writeEnabled: boolean; roles: Role[] }
  type Grants = {
    founder: boolean
    chief?: boolean
    areas: string[]
    actions: { code: string; label: string }[]
  }
  const { result, loading, failure, load } = useConsoleQuery<
    V2Page<Operator> & { writeEnabled: boolean }
  >()
  const meta = ref<Meta>()
  const show = ref(false),
    detail = ref<Detail>(),
    grants = ref<Grants>(),
    detailLoading = ref(false),
    detailFailure = ref('')
  const editorVisible = ref(false),
    editing = ref<Detail | undefined>(),
    saving = ref(false),
    operation = ref<OpResult>(),
    editorError = ref('')
  const unresolved = computed(() => operation.value?.state === 'pending')
  const form = reactive({
    username: '',
    realname: '',
    password: '',
    status: true,
    roles: [] as string[],
    version: ''
  })
  const writeEnabled = computed(
    () => result.value?.writeEnabled === true && meta.value?.writeEnabled === true
  )
  onMounted(async () => {
    try {
      meta.value = await queryConsole<Meta>('/legacy-rbac/meta')
    } catch (error) {
      editorError.value = explain(error)
    }
  })
  function resetForm() {
    Object.assign(form, {
      username: '',
      realname: '',
      password: '',
      status: true,
      roles: [],
      version: ''
    })
  }
  function openCreate() {
    resetForm()
    editing.value = undefined
    editorError.value = ''
    editorVisible.value = true
  }
  const protectedAccount = (id: number, code: string) =>
    Number(id) === 1 || String(code) === '10001'
  function openEdit(row: Detail) {
    if (protectedAccount(row.id, row.ucode) || unresolved.value) return
    editorError.value = ''
    editing.value = row
    show.value = false
    Object.assign(form, {
      username: editing.value.username,
      realname: editing.value.realname || '',
      password: '',
      status: Number(editing.value.status) === 1,
      roles: editing.value.roles.map((item) => item.code),
      version: editing.value.version
    })
    editorVisible.value = true
  }
  async function inspect(id: number, edit = false) {
    detailFailure.value = ''
    detail.value = undefined
    grants.value = undefined
    detailLoading.value = true
    show.value = true
    try {
      detail.value = await queryConsole<Detail>(`/accounts/${id}`)
      if (edit && show.value) openEdit(detail.value)
      if (!edit && Number(detail.value.status) === 1) {
        grants.value = await queryConsole<Grants>(`/accounts/${id}/permissions`)
      }
    } catch (error) {
      detailFailure.value = explain(error)
    } finally {
      detailLoading.value = false
    }
  }
  async function submit() {
    if (saving.value || unresolved.value || !writeEnabled.value) return
    editorError.value = ''
    if (
      !form.realname.trim() ||
      !form.roles.length ||
      (!editing.value && (!form.username.trim() || !/^[!-~]{12,72}$/.test(form.password)))
    ) {
      editorError.value = '请填写账号和姓名、至少选择一个编辑组；新增时还需合规的初始密码。'
      return
    }
    saving.value = true
    try {
      if (
        !(await confirmAction(
          `确认${editing.value ? '更新' : '新增'}管理员「${form.username}」？设置将写入原后台账号目录。`
        )) ||
        !editorVisible.value
      )
        return
      const payload = editing.value
        ? {
            realname: form.realname,
            status: form.status ? 1 : 0,
            roles: form.roles,
            version: form.version
          }
        : {
            username: form.username,
            realname: form.realname,
            password: form.password,
            status: form.status ? 1 : 0,
            roles: form.roles
          }
      const response = await sendCommand(
        editing.value ? `/accounts/${editing.value.id}` : '/accounts',
        payload,
        editing.value ? 'PUT' : 'POST'
      )
      if (response.state === 'failed') throw new Error(response.message || '未提交，请重新核对。')
      operation.value = response
      editorVisible.value = false
      await load('/accounts')
    } catch (error) {
      editorError.value = explain(error)
    } finally {
      saving.value = false
    }
  }
</script>
<style scoped>
  .grant-list {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    gap: 8px;
    margin-top: 12px;
  }
</style>
