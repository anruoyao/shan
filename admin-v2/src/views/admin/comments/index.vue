<template>
  <DeskPage
    ref="desk"
    title="评论与段评举报"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    placeholder="评论编号、作品编号、书名或内容"
    @query="fetchRows"
    @reset="reset"
  >
    <template #header
      ><ElButton
        v-if="type !== 'report' && candidates.length"
        :disabled="busy || op?.state === 'pending'"
        @click="batch = true"
        >本页批量审核</ElButton
      ></template
    >
    <template #filters="{ search }">
      <ElSelect v-model="type" aria-label="内容类型" @change="switchList(search)"
        ><ElOption value="review" label="书评" /><ElOption
          v-if="permits('comments.replies')"
          value="reply"
          label="书评回复" /><ElOption value="report" label="段评举报"
      /></ElSelect>
      <ElSelect v-if="type !== 'report'" v-model="status" aria-label="可见状态" @change="search"
        ><ElOption value="" label="全部状态" /><ElOption value="1" label="已通过" /><ElOption
          value="0"
          label="未通过"
      /></ElSelect>
      <ElSelect
        v-else-if="result?.tools || status"
        v-model="status"
        aria-label="举报状态"
        @change="search"
        ><ElOption value="" label="全部举报" /><ElOption value="open" label="未处理" /><ElOption
          value="closed"
          label="已处理"
      /></ElSelect>
    </template>
    <p class="record-note">{{
      type === 'report'
        ? result?.tools
          ? '以下为举报时快照。仅当当前段评仍匹配时才能隐藏；单独结案或驳回不会改变可见性。'
          : '以下为举报时的段评快照，仅供核查。'
        : '审核仅更改可见性。已隐藏且无下级的记录，另获删除权后才可永久移除。'
    }}</p>
    <OperationResult v-model="op" @success="desk?.refresh()" />
    <article v-for="row in result?.records" :key="row.id" class="record">
      <div class="record-head"
        ><h2 class="record-title">{{ row.title }}</h2
        ><ElTag v-if="type === 'report'" type="warning">{{
          reasons[row.reason] || row.reason
        }}</ElTag
        ><ElTag v-else :type="row.status === '1' ? 'success' : 'info'">{{
          row.status === '1' ? '已通过' : '未通过'
        }}</ElTag></div
      >
      <p class="record-note"
        >#{{ row.id }} · 作品 {{ row.book }} · {{ row.posted }}
        <span v-if="row.parent">
          · 回复书评 #{{ row.parent }} {{ row.parentStatus === '0' ? '（原评未通过）' : '' }}</span
        ></p
      >
      <p v-if="type === 'report'"
        >{{ row.xtitle || '章节 ' + row.chapter }} · 第 {{ row.paragraph }} 段 · 段评 #{{
          row.commentId
        }}</p
      >
      <p style="white-space: pre-wrap">{{ row.body || '（无文字）' }}</p>
      <p v-if="type === 'report' && result?.tools" class="record-note">{{
        row.decision
          ? `${decisions[row.decision]} · ${row.decided_at}`
          : row.matches
            ? '未处理 · 快照匹配'
            : '未处理 · 已变更或不可见'
      }}</p>
      <div class="record-actions">
        <template v-if="row.canResolve">
          <ElButton
            v-if="row.matches"
            :disabled="busy || op?.state === 'pending'"
            type="danger"
            plain
            @click="decide(row, 'hide')"
            >隐藏并结案</ElButton
          >
          <ElButton :disabled="busy || op?.state === 'pending'" @click="decide(row, 'resolve')"
            >仅结案</ElButton
          >
          <ElButton :disabled="busy || op?.state === 'pending'" @click="decide(row, 'dismiss')"
            >驳回</ElButton
          >
        </template>
        <ElButton
          v-if="row.canRemove"
          type="danger"
          plain
          :disabled="busy || op?.state === 'pending'"
          @click="decide(row, 'delete')"
          >永久删除</ElButton
        >
        <ElButton
          v-if="row.manageable"
          :disabled="
            busy || op?.state === 'pending' || (row.status === '0' && row.parentStatus === '0')
          "
          plain
          :type="row.status === '1' ? 'danger' : 'primary'"
          @click="change(row)"
          >{{ row.status === '1' ? '隐藏' : '审核通过' }}</ElButton
        >
        <ElButton
          link
          type="primary"
          @click="router.push({ path: '/admin/books', query: { book: row.book } })"
          >关联作品</ElButton
        >
      </div>
    </article>
    <BatchStatusDrawer
      v-if="batch"
      :items="candidates"
      enable="审核通过"
      disable="隐藏"
      @refresh="desk?.refresh()"
      @closed="batch = false"
    />
  </DeskPage>
</template>
<script setup lang="ts">
  import { useRouter } from 'vue-router'
  import { ElMessageBox } from 'element-plus'
  import {
    permits,
    sendCommand,
    confirmAction,
    useConsoleQuery,
    type OpResult
  } from '@/api/console'
  import DeskPage from '../DeskPage.vue'
  import BatchStatusDrawer from '../BatchStatusDrawer.vue'
  import OperationResult from '../OperationResult.vue'
  defineOptions({ name: 'AdminComments' })
  type Row = {
    id: string
    title: string
    body: string
    book: number
    status: string
    posted: string
    parent?: number
    parentStatus?: string
    chapter: number
    xtitle: string
    reason: string
    paragraph: number
    commentId: string
    version: string
    manageable: boolean
    canRemove?: boolean
    canResolve?: boolean
    matches?: boolean
    decision?: string
    decided_at?: string
  }
  const reasons: Record<string, string> = {
    spam: '广告或垃圾信息',
    abuse: '辱骂或骚扰',
    inappropriate: '不当内容',
    spoiler: '剧透',
    other: '其他'
  }
  const router = useRouter(),
    desk = ref<InstanceType<typeof DeskPage>>()
  const { result, loading, failure, load } = useConsoleQuery<{
    total: number
    records: Row[]
    tools: boolean
  }>()
  const decisions: Record<string, string> = {
    hide: '隐藏段评并结案',
    resolve: '仅结案',
    dismiss: '驳回',
    delete: '永久删除'
  }
  const type = ref('review'),
    status = ref(''),
    busy = ref(false),
    op = ref<OpResult>()
  const batch = ref(false)
  const candidates = computed(() =>
    (result.value?.records || [])
      .filter(
        (row) =>
          row.manageable &&
          ['1', '0'].includes(row.status) &&
          !(row.status === '0' && row.parentStatus === '0')
      )
      .map((row) => ({
        label: `#${row.id} · ${row.title} · ${row.body?.slice(0, 60) || '无文字'}`,
        path: `/comments/${type.value}/${row.id}`,
        status: row.status,
        version: row.version,
        book: row.book
      }))
  )
  function switchList(search: () => void) {
    status.value = ''
    search()
  }
  function reset() {
    type.value = 'review'
    status.value = ''
  }
  function fetchRows(params: object) {
    void load('/comments/' + type.value, { ...params, status: status.value })
  }
  async function decide(row: Row, action: string) {
    if (busy.value || op.value?.state === 'pending') return
    const path = `/comments/${type.value}/${row.id}`
    busy.value = true
    try {
      const warning =
        action === 'delete'
          ? '永久删除后无法恢复。'
          : action === 'hide'
            ? '此操作不能在后台自动恢复段评。'
            : '不影响段评可见性。'
      const answer = await ElMessageBox.prompt(
        `《${row.title}》 · ${warning} 输入编号 ${row.id} 确认。`,
        decisions[action],
        {
          inputValidator: (v) => v === row.id || '编号不匹配',
          confirmButtonText: '确认提交',
          cancelButtonText: '返回',
          closeOnClickModal: false
        }
      ).catch(() => null)
      if (!answer) return
      op.value = await sendCommand(path, {
        action,
        checkedId: answer.value,
        book: row.book,
        version: row.version
      })
      if (op.value.state === 'success') desk.value?.refresh()
    } finally {
      busy.value = false
    }
  }
  async function change(row: Row) {
    if (busy.value || op.value?.state === 'pending') return
    const target = row.status === '1' ? 0 : 1
    const path = `/comments/${type.value}/${row.id}`
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `《${row.title}》 · ${target ? '通过' : '隐藏'}${row.parent ? '回复' : '书评'} #${row.id}？`
        ))
      )
        return
      op.value = await sendCommand(path, { status: target, book: row.book, version: row.version })
      if (op.value.state === 'success') desk.value?.refresh()
    } finally {
      busy.value = false
    }
  }
</script>
