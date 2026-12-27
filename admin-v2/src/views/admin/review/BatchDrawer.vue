<template>
  <ElDrawer
    v-model="visible"
    append-to-body
    title="本页批量处理"
    size="min(740px,100%)"
    destroy-on-close
    :before-close="close"
    :close-on-click-modal="false"
  >
    <section class="shan-admin">
      <p class="record-note mb-3"
        >仅限所选的
        {{ rows.length }}
        项。按当前权限与最新版本逐项核对，未勾选或有冲突的不提交。遇到未确认的结果即停。</p
      >
      <div class="filter-bar">
        <ElSelect
          aria-label="选择批量动作"
          v-model="action"
          :disabled="busy || started"
          @change="prepare"
        >
          <ElOption v-for="a in actions" :key="a.key" :label="a.name" :value="a.key" />
        </ElSelect>
        <ElRadioGroup v-if="flag" v-model="target" :disabled="busy || started"
          ><ElRadioButton :value="1">开启</ElRadioButton
          ><ElRadioButton :value="0">关闭</ElRadioButton></ElRadioGroup
        >
      </div>
      <ElProgress v-if="busy" :percentage="percent" />
      <article class="record" v-for="row in rows" :key="row.xid || row.id">
        <div class="record-actions"
          ><ElCheckbox
            v-model="row.chosen"
            :disabled="busy || started || !eligible(row)"
            :aria-label="`提交 ${row.xtitle || row.title}`"
          />
          <strong>{{ row.xtitle || row.title }} · #{{ row.xid || row.id }}</strong>
        </div>
        <p v-if="row.xid" class="record-note">{{ row.title }} · {{ row.author || '未署名' }}</p>
        <p v-if="row.issue" class="record-note">{{ row.issue }}</p>
        <template v-else-if="row.ready">
          <div v-if="flag" class="record-note"
            >{{ name }}：{{ row.old ? '开' : '关' }} → {{ target ? '开' : '关' }}
            {{ row.old === target ? '（无变化，跳过）' : '' }}</div
          >
          <div v-else class="record-note"
            >{{ states[status] }} → {{ name }}
            {{ row.scheduled ? '· 预约 ' + row.scheduled : '' }}</div
          >
          <details v-if="row.sample" class="record-note"
            ><summary>查看稿件内容</summary><pre>{{ row.sample }}</pre>
          </details>
        </template>
        <OperationResult v-if="row.result" v-model="row.result" />
        <p v-else-if="row.special" class="record-note">{{ row.special }}</p>
        <p v-else-if="started && !busy" class="record-note">未提交</p>
      </article>
    </section>
    <template #footer
      ><div class="shan-admin"
        ><div class="record-actions">
          <ElButton :disabled="busy" @click="close(() => (visible = false))">关闭</ElButton>
          <ElButton v-if="!started" type="primary" :disabled="busy || !count" @click="submit"
            >核对并提交 {{ count }} 项</ElButton
          >
          <span v-else class="record-note"
            >已处理 {{ processed }} / {{ count }} 项，结果见各条记录</span
          >
        </div></div
      ></template
    >
  </ElDrawer>
</template>
<script setup lang="ts">
  import {
    confirmAction,
    permits,
    sendCommand,
    queryConsole,
    explain,
    type OpResult
  } from '@/api/console'
  import { fetchV2BookDisplay, updateV2BookDisplay, type V2BookDisplayFlag } from '@/api/admin-v2'
  import OperationResult from '../OperationResult.vue'
  type Entry = {
    id: number
    xid?: number
    title: string
    xtitle?: string
    author: string
    scheduled?: string
  }
  type Row = Entry & {
    chosen: boolean
    ready?: boolean
    sample?: string
    version?: string
    issue?: string
    result?: OpResult
    special?: string
    old?: 0 | 1
    owner?: string
  }
  type Snapshot = Entry & {
    body: string
    version: string
    status: number
    canPromote: boolean
    writable: boolean
    blocked: string
    canReview: boolean
    appointments?: { update_time: string }[]
    bjlj: number
    rdjx: number
    hrlz: number
    qljz: number
  }
  const emit = defineEmits<{ changed: [] }>()
  const rows = ref<Row[]>([]),
    status = ref(2),
    busy = ref(false),
    started = ref(false),
    visible = ref(false),
    processed = ref(0),
    percent = ref(0)
  const states = ['未公开', '已公开', '待审', '已审待发布', '预约未完成']
  const zones = { bjlj: '编辑力荐', rdjx: '热读精选', hrlz: '火热连载', qljz: '潜力佳作' }
  const flags = { pinned: '置顶', recommended: '推荐', headline: '头条' }
  const action = ref(''),
    target = ref<0 | 1>(1)
  const chapter = computed(() => !!rows.value[0]?.xid)
  const flag = computed(
    () => Object.hasOwn(zones, action.value) || Object.hasOwn(flags, action.value)
  )
  const special = computed(() => Object.hasOwn(flags, action.value))
  const actions = computed(() => {
    const allowed = [] as { key: string; name: string }[]
    if (permits(chapter.value ? 'chapters.review' : 'books.review')) {
      if (status.value !== 1) allowed.push({ key: 'approve', name: '审核通过（按预约发布）' })
      if (status.value !== 0) allowed.push({ key: 'withdraw', name: '撤至未公开' })
      if (chapter.value && status.value !== 2) allowed.push({ key: 'resubmit', name: '转为待审' })
    }
    if (!chapter.value && permits('books.display.manage'))
      for (const [key, name] of Object.entries({ ...zones, ...flags })) allowed.push({ key, name })
    return allowed
  })
  const name = computed(() => actions.value.find((e) => e.key === action.value)?.name)
  const eligible = (r: Row) => r.ready && !r.issue && (!flag.value || target.value !== r.old)
  const pending = computed(() => rows.value.filter((r) => r.chosen && eligible(r)))
  const count = computed(() => pending.value.length)
  const path = (r: Row) => `/review/${r.id}${r.xid ? '/' + r.xid : ''}`
  let disposed = false
  function open(items: Entry[], from: number) {
    if (busy.value || !items.length || items.length > 20) return
    disposed = false
    started.value = false
    processed.value = 0
    status.value = from
    target.value = 1
    rows.value = items.map((item) => ({ ...item, chosen: true }))
    visible.value = true
    action.value = actions.value[0]?.key || ''
    void prepare()
  }
  async function prepare() {
    if (busy.value || started.value || !action.value) return
    busy.value = true
    percent.value = 0
    try {
      for (const [i, r] of rows.value.entries()) {
        if (disposed) break
        r.issue = undefined
        r.sample = undefined
        r.ready = false
        r.old = undefined
        try {
          if (special.value) {
            const info = await fetchV2BookDisplay(String(r.id))
            const old = info.flags[action.value as V2BookDisplayFlag]
            if (old === null || info.bookId !== String(r.id)) r.issue = '该展示项不可用'
            else {
              r.old = old
              r.owner = info.ownerId
            }
          } else {
            const info = await queryConsole<Snapshot>(path(r))
            if (
              info.status !== status.value ||
              info.title !== r.title ||
              (r.xid && info.xtitle !== r.xtitle)
            )
              r.issue = '列表内容发生变化，请刷新后核对'
            else if (!info.writable) r.issue = '未开启写入'
            else if (flag.value) {
              if (!info.canPromote) r.issue = '不在推荐区操作范围'
              else r.old = Number(info[action.value as keyof typeof zones]) === 1 ? 1 : 0
            } else {
              if (!info.canReview) r.issue = info.blocked || '未获审核授权'
              r.sample = info.body
              r.scheduled = info.appointments?.[0]?.update_time
            }
            r.version = info.version
          }
          r.ready = true
        } catch (e) {
          r.issue = explain(e)
        }
        percent.value = Math.round((100 * (i + 1)) / rows.value.length)
      }
    } finally {
      busy.value = false
    }
  }
  async function submit() {
    if (busy.value || started.value || !count.value) return
    busy.value = true
    try {
      const items = [...pending.value]
      const notice = flag.value ? '变更成功的作品会逐本向已绑定的作者发送站内信。' : ''
      if (
        !(await confirmAction(
          `已逐项核对 ${items.length} 项，确认${name.value}${flag.value ? (target.value ? '开启' : '关闭') : ''}？每项独立提交，已成功的操作不会因后续失败而撤回。${notice}`
        ))
      )
        return
      started.value = true
      percent.value = 0
      for (const r of items) {
        if (disposed) break
        let stop = false
        if (special.value) {
          const operationId = Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) =>
            n.toString(16).padStart(2, '0')
          ).join('')
          try {
            const result = await updateV2BookDisplay(String(r.id), {
              expected: r.old!,
              flag: action.value as V2BookDisplayFlag,
              value: target.value,
              ownerId: r.owner!,
              operationId
            })
            stop = ['uncertain', 'pending'].includes(result.state)
            r.special = `${result.message} · ${operationId}${stop ? ' 请在作品管理 → 复核展示操作查询。' : ''}`
          } catch (e) {
            r.special = `${explain(e)} · ${operationId} 请按编号复核展示操作，后续未提交。`
            stop = true
          }
        } else {
          r.result = await sendCommand(path(r), {
            version: r.version,
            action: flag.value ? 'promote' : action.value,
            ...(flag.value ? { changes: { [action.value]: target.value } } : {})
          })
          stop = r.result.state === 'pending'
        }
        processed.value++
        percent.value = Math.round((100 * processed.value) / items.length)
        if (stop) {
          ElMessage.warning('已暂停。请先核实结果，后续操作未提交。')
          break
        }
      }
    } finally {
      busy.value = false
    }
  }
  function close(done: () => void) {
    if (!busy.value) {
      if (started.value) emit('changed')
      rows.value = []
      done()
    }
  }
  onDeactivated(() => {
    disposed = true
    visible.value = false
    rows.value = []
  })
  onBeforeUnmount(() => {
    disposed = true
  })
  defineExpose({ open })
</script>
