<template>
  <DeskPage
    ref="desk"
    title="作品签约"
    book-link="/admin/contracts"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    @query="fetchRows"
    @linked="view = 'all'"
    @reset="view = 'pending'"
    empty="当前签约队列为空"
  >
    <template #filters="{ search }"
      ><ElSelect v-model="view" aria-label="签约队列" @change="search"
        ><ElOption v-for="(name, key) in views" :key="key" :value="key" :label="name" /></ElSelect
    ></template>
    <p class="record-note">编辑与作者分别确认后才会生成新合同。资料预览和文件下载需单独授权。</p>
    <article
      v-for="row in result?.records"
      :key="`${row.id}:${row.contractId}`"
      class="record desk-row"
    >
      <div
        ><h2 class="record-title">{{ row.title }}</h2
        ><span class="record-note"
          >#{{ row.id }} · {{ row.author || '未署名' }} · 责编 {{ row.ucode || '未分配' }}</span
        ></div
      >
      <div
        ><ElTag :type="tone(row.status)">{{ states[row.status] || row.status }}</ElTag
        ><p class="record-note"
          >{{ row.contractId ? '记录 #' + row.contractId + ' · ' : ''
          }}{{ row.created_at?.slice(0, 16) }}</p
        ></div
      >
      <div class="record-actions"
        ><ElButton type="primary" plain @click="open(row)">核对签约</ElButton></div
      >
    </article>
    <ElDrawer
      v-model="drawer"
      title="签约核对"
      :size="compact ? '100%' : 'min(660px,94vw)'"
      :before-close="close"
      :close-on-click-modal="false"
      destroy-on-close
    >
      <div class="shan-admin" v-loading="opening">
        <OperationResult v-model="op" @success="saved" />
        <ElAlert v-if="openError" :title="openError" type="error" :closable="false" />
        <section v-if="detail" class="desk-info">
          <div class="record-head"
            ><h2 class="record-title">{{ detail.title }}</h2
            ><ElTag :type="tone(detail.status)">{{ states[detail.status] }}</ElTag></div
          >
          <dl class="desk-field">
            <dt>作品 / 作者</dt><dd>#{{ detail.id }} · {{ detail.author }}（{{ detail.uid }}）</dd>
            <dt>当前责编</dt><dd>{{ detail.ucode || '未分配' }}</dd>
            <template v-if="detail.contractId">
              <dt>来源</dt
              ><dd
                >{{
                  detail.source === 'legacy'
                    ? '历史补录'
                    : detail.initiator_type === 'editor'
                      ? '编辑发起'
                      : '作者申请'
                }}
                · #{{ detail.contractId }}</dd
              >
              <dt>作者确认</dt><dd>{{ detail.author_agreed_at || '无记录' }}</dd> <dt>编辑确认</dt
              ><dd>{{ detail.editor_agreed_at || '无记录' }}</dd> <dt>签约时间</dt
              ><dd>{{ detail.signed_at || '无记录' }}</dd>
              <template v-if="detail.cancelled_at"
                ><dt>取消时间</dt><dd>{{ detail.cancelled_at }}</dd></template
              >
            </template>
          </dl>
          <ElAlert
            v-if="!detail.actions.length"
            type="info"
            title="当前仅可查看。请核对签约状态、责编归属、原后台权限、文件和写入开关。"
            :closable="false"
          />
          <div v-else-if="op?.state !== 'pending'" class="record-actions">
            <ElButton
              v-for="action in detail.actions"
              :key="action"
              :type="['reject', 'cancel'].includes(action) ? 'danger' : 'primary'"
              :plain="selected !== action"
              :disabled="busy"
              @click="choose(action)"
              >{{ actions[action] }}</ElButton
            >
          </div>
          <ElForm
            v-if="selected === 'manual'"
            label-position="top"
            autocomplete="off"
            :disabled="busy"
            @submit.prevent="act()"
          >
            <p class="record-note"
              >请按核实后的资料完整填写以下五项。保存将重新生成合同，不修改会员档案。</p
            >
            <ElFormItem v-for="(title, key) in labels" :key="key" :label="title" required>
              <ElInput v-model.trim="fields[key]" autocomplete="off" :maxlength="255" />
            </ElFormItem>
            <div class="record-actions"
              ><ElButton
                type="primary"
                native-type="submit"
                :disabled="Object.values(fields).some((v) => !v) || op?.state === 'pending'"
                >核对并重新生成</ElButton
              ><ElButton @click="forget">清除并返回</ElButton></div
            >
          </ElForm>
          <AuthorMessageForm
            v-else-if="selected"
            :key="`${path}:${selected}`"
            :busy="busy || op?.state === 'pending'"
            :phrase="phrases[selected]"
            :danger="selected === 'reject' || selected === 'cancel'"
            :submit-label="`${actions[selected]}并发送`"
            @submit="act"
            @cancel="forget"
          />
        </section>
      </div>
    </ElDrawer>
    <ContractPreview
      v-if="previewing && detail"
      :path="path"
      :cancelled="detail.status === 'cancelled'"
      @close="previewing = false"
    />
  </DeskPage>
</template>
<script setup lang="ts">
  import {
    confirmAction,
    explain,
    sendCommand,
    useConsoleQuery,
    type OpResult
  } from '@/api/console'
  import { useUserStore } from '@/store/modules/user'
  import type { V2Page } from '@/api/admin-v2'
  import DeskPage from '../DeskPage.vue'
  import AuthorMessageForm from '../AuthorMessageForm.vue'
  import OperationResult from '../OperationResult.vue'
  import ContractPreview from './ContractPreview.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  defineOptions({ name: 'AdminContracts' })
  type Row = {
    id: number
    title: string
    author: string
    uid: number
    ucode: number
    contractId: number
    status: string
    source: string
    initiator_type: string
    created_at: string
    author_agreed_at: string
    editor_agreed_at: string
    signed_at: string
    cancelled_at: string
  }
  type Action = keyof typeof actions
  type Detail = Row & { actions: Action[]; version: string }
  const views = {
    pending: '待确认申请',
    signed: '已签约',
    unsigned: '未签约作品',
    missing: '资料待补',
    cancelled: '已取消',
    rejected: '已拒绝',
    all: '全部记录及未申请作品'
  }
  const states: Record<string, string> = {
    ...views,
    pending_author: '待作者确认',
    pending_editor: '待编辑确认'
  }
  const actions = {
    start: '向作者发起签约',
    reject: '拒绝申请',
    approve: '确认签约',
    manual: '补填历史合同',
    cancel: '取消有效签约',
    preview: '预览合同',
    download: '下载原件'
  }
  const labels = {
    author_name: '作者真实姓名',
    pen_name: '作者笔名',
    mobile: '手机号',
    qq: 'QQ 号',
    username: '作者账号名'
  }
  const empty = () => ({ author_name: '', pen_name: '', mobile: '', qq: '', username: '' })
  const fields = ref(empty()),
    selected = ref<Exclude<Action, 'preview' | 'download'>>(),
    previewing = ref(false)
  const { compact } = useConsoleLayout()
  const desk = ref<InstanceType<typeof DeskPage>>()
  const { result, loading, failure, load } = useConsoleQuery<V2Page<Row>>()
  const {
    result: detail,
    loading: opening,
    failure: openError,
    load: inspect,
    clear
  } = useConsoleQuery<Detail>()
  const view = ref('pending'),
    path = ref(''),
    drawer = ref(false),
    busy = ref(false),
    op = ref<OpResult>()
  const user = useUserStore()
  const phrases = computed(() => {
    const book = `《${detail.value?.title}》`
    return {
      start: `您好，诚邀您为${book}签约。请在作者中心核对签约信息，确认无误后再提交。`,
      approve: `您好，${book}已正式签约。感谢您的信任，期待您的后续创作！`,
      reject: `您好，${book}的签约申请本次未通过。感谢您的投稿和支持。`,
      cancel: `您好，${book}的签约已取消。如有疑问，请联系责编。`
    }
  })
  const tone = (s: string) =>
    s.startsWith('pending') ? 'warning' : s === 'signed' ? 'success' : 'info'
  function fetchRows(params: object) {
    void load('/contracts', { ...params, view: view.value })
  }
  function open(row: Row) {
    if (busy.value) return
    op.value = undefined
    forget()
    drawer.value = true
    path.value = `/contracts/${row.id}/${row.contractId}`
    void inspect(path.value)
  }
  function forget() {
    selected.value = undefined
    fields.value = empty()
    previewing.value = false
  }
  function close(done: () => void) {
    if (!busy.value) {
      clear()
      forget()
      done()
    }
  }
  function saved() {
    const wasNew = detail.value?.contractId === 0
    forget()
    desk.value?.refresh()
    if (wasNew) {
      clear()
      ElMessage.success('已发起，等待作者确认。请在申请队列查看。')
      return
    }
    void inspect(path.value)
  }
  async function choose(action: Action) {
    const row = detail.value
    if (!row || busy.value || op.value?.state === 'pending') return
    if (action !== 'preview' && action !== 'download') {
      if (selected.value !== action) {
        forget()
        selected.value = action
      }
      return
    }
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `仅为签约核实目的${actions[action]} #${row.contractId}，请勿外传。`,
          '查看受限资料'
        ))
      )
        return
      if (!drawer.value || detail.value !== row) return
      if (action === 'preview') {
        previewing.value = true
      } else {
        const response = await fetch('/api/v2/admin' + path.value + '/download', {
          cache: 'no-store',
          redirect: 'error',
          headers: { Authorization: user.accessToken, 'X-Console-Area': user.selectedArea }
        })
        if (
          !response.ok ||
          !response.headers
            .get('content-type')
            ?.startsWith('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
        )
          throw new Error('合同文件不可用，请核对权限和存档。')
        const file = await response.blob()
        if (!drawer.value || detail.value !== row) return
        const a = document.createElement('a')
        a.href = URL.createObjectURL(file)
        a.download = `合同-${row.contractId}.docx`
        a.click()
        setTimeout(() => URL.revokeObjectURL(a.href), 1500)
      }
    } catch (e) {
      ElMessage.error(explain(e))
    } finally {
      busy.value = false
    }
  }
  async function act(message?: string) {
    const d = detail.value
    const action = selected.value
    if (!d || !action || !d.actions.includes(action) || busy.value || op.value?.state === 'pending')
      return
    if (action !== 'manual' && !message) return
    busy.value = true
    try {
      const notice =
        action === 'approve'
          ? '作者已确认，本次提交将正式签约并生成合同。'
          : action === 'manual'
            ? '原文档将按填写资料重新生成。'
            : action === 'cancel'
              ? '取消后不再按有效签约处理。'
              : ''
      const delivery =
        action === 'manual' ? '' : `同时向${d.author || '该作者'}（${d.uid}）发送站内信。`
      if (
        !(await confirmAction(
          `${actions[action]}：《${d.title}》 #${d.id}？${notice}${delivery}`,
          '复核签约'
        ))
      )
        return
      if (!drawer.value || detail.value !== d || selected.value !== action) return
      op.value = await sendCommand(path.value, {
        version: d.version,
        action,
        ...(action === 'manual' ? { fields: { ...fields.value } } : { message })
      })
      if (op.value.state === 'success' && detail.value === d) saved()
    } finally {
      busy.value = false
    }
  }
  onDeactivated(() => {
    forget()
    clear()
    drawer.value = false
  })
</script>
