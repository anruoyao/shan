<template>
  <main class="shan-admin club-desk">
    <header class="page-line"
      ><h1>书友圈</h1><ElButton text @click="refresh">刷新版务</ElButton></header
    >
    <section v-if="summary" class="club-summary">
      <button type="button" @click="select('report')"
        ><span>待处理举报</span><strong>{{ summary.pending }}</strong></button
      >
      <button type="button" @click="select('report', 'overdue')"
        ><span>超过 24 小时</span
        ><strong :class="{ late: summary.overdue }">{{ summary.overdue }}</strong></button
      >
      <div class="week">
        <div class="record-head"
          ><span>近 7 日 · 新增</span
          ><ElButton link type="primary" @click="expanded = !expanded">{{
            expanded ? '收起' : '按日查看'
          }}</ElButton></div
        >
        <div class="week-values"
          ><span v-for="entry in totals" :key="entry.label"
            >{{ entry.label }} <b>{{ entry.value }}</b></span
          ></div
        >
      </div>
    </section>
    <ElAlert v-if="summaryFailure" type="warning" :title="summaryFailure" :closable="false" />
    <section v-if="summary && expanded" class="week-detail">
      <div v-for="day in summary.trend" :key="day.day" class="day">
        <strong>{{ day.day }}</strong
        ><span
          >讨论 {{ day.discussion }} · 推书 {{ day.recommendation }} · 回复 {{ day.reply }}</span
        >
        <span class="record-note"
          >结案 {{ day.closed }} · 平均用时
          {{ day.minutes == null ? '—' : day.minutes + ' 分钟' }}</span
        >
      </div>
    </section>
    <ElCard shadow="never">
      <nav class="club-tabs" aria-label="书友圈版块"
        ><button
          v-for="t in tabs"
          :key="t"
          type="button"
          :aria-pressed="tab === t"
          @click="select(t)"
          >{{ labels[t] }}</button
        ></nav
      >
      <form class="filter-bar" @submit.prevent="search">
        <ElSelect
          v-if="tab !== 'log'"
          v-model="status"
          aria-label="状态"
          placeholder="全部状态"
          @change="search"
        >
          <ElOption label="全部状态" value="" />
          <ElOption
            v-for="s in tab === 'report'
              ? ['open', 'resolved', 'dismissed']
              : ['visible', 'hidden', 'deleted']"
            :key="s"
            :label="states[s]"
            :value="s"
          />
        </ElSelect>
        <ElSelect
          v-if="options.length"
          v-model="filter"
          aria-label="内容类别"
          placeholder="全部类别"
          @change="filterChanged"
        >
          <ElOption label="全部类别" value="" />
          <ElOption v-for="key in options" :key="key" :label="labels[key]" :value="key" />
        </ElSelect>
        <ElInput
          v-model.trim="id"
          inputmode="numeric"
          maxlength="18"
          clearable
          :placeholder="labels[tab] + '编号'"
          @clear="search"
        />
        <ElButton type="primary" native-type="submit">查询</ElButton>
        <ElButton @click="more = !more">{{ more ? '收起' : '更多条件' }}</ElButton>
        <template v-if="more">
          <template v-if="content.includes(tab)">
            <ElInput
              v-model.trim="keyword"
              clearable
              maxlength="50"
              :placeholder="tab === 'topic' ? '标题或正文' : '检索正文'"
            />
            <ElInput
              v-if="tab !== 'topic'"
              v-model.trim="topic"
              maxlength="18"
              inputmode="numeric"
              placeholder="来源主题编号"
            />
          </template>
          <ElSelect
            v-else
            v-model="reasonFilter"
            clearable
            placeholder="举报原因"
            aria-label="举报原因"
            @change="search"
          >
            <ElOption v-for="(name, key) in reasons" :key="key" :value="key" :label="name" />
          </ElSelect>
          <ElSelect
            v-if="tab === 'log'"
            v-model="actionFilter"
            clearable
            placeholder="版务动作"
            aria-label="版务动作"
            @change="search"
          >
            <ElOption v-for="(name, key) in verbs" :key="key" :value="key" :label="name" />
          </ElSelect>
          <ElInput
            v-if="tab === 'report' || tab === 'log'"
            v-model.trim="target"
            maxlength="18"
            placeholder="被处理内容编号"
            inputmode="numeric"
          />
          <ElInput
            v-if="tab === 'log'"
            v-model.trim="admin"
            maxlength="18"
            placeholder="旧管理员编号"
            inputmode="numeric"
          />
          <ElDatePicker
            v-model="start"
            type="date"
            value-format="YYYY-MM-DD"
            placeholder="开始日期"
          />
          <ElDatePicker
            v-model="end"
            type="date"
            value-format="YYYY-MM-DD"
            placeholder="结束日期"
          />
          <ElButton @click="select(tab)">重置</ElButton>
        </template>
      </form>
      <ElAlert
        v-if="summary && !summary.writable"
        type="info"
        :closable="false"
        title="只读模式 · 处置需绑定具备版务权限的旧管理员，并开启书友圈写入。"
      />
      <ElAlert v-if="failure" type="error" :closable="false" :title="failure" />
      <section class="record-list" v-loading="loading">
        <ElEmpty
          v-if="result && !result.total"
          :description="
            tab === 'report' && status === 'open' ? '当前没有待处理举报' : '暂无匹配的记录'
          "
        />
        <article v-for="row in result?.records" :key="row.id" class="record club-line">
          <div>
            <div class="record-head"
              ><strong>{{ heading(row) }}</strong
              ><ElTag v-if="row.status" :type="tone(row.status)">{{
                states[row.status] || row.status
              }}</ElTag></div
            >
            <div class="record-note"
              >#{{ row.id }} · {{ row.created_at.slice(0, 16) }}
              <span v-if="row.type"> · {{ labels[row.type] }}</span
              ><span v-if="row.is_pinned"> · 置顶</span
              ><span v-if="row.is_featured"> · 精华</span></div
            >
            <p v-if="row.excerpt">{{ row.excerpt }}</p>
            <p v-if="tab === 'log'"
              >{{ row.reason }}
              <span class="record-note">
                · 管理员 #{{ row.admin_id
                }}{{ row.report_id ? ' · 举报 #' + row.report_id : '' }}</span
              ></p
            >
          </div>
          <div class="record-actions"
            ><ElButton type="primary" plain @click="open(row)">{{
              tab === 'report' && row.status === 'open' ? '查看举报' : '查看内容'
            }}</ElButton></div
          >
        </article>
      </section>
      <ElPagination
        v-if="result?.total"
        class="mt-4"
        v-model:current-page="page"
        :total="result.total"
        :page-size="20"
        :layout="compact ? 'total,prev,slot,next' : 'total,prev,pager,next'"
        @current-change="list"
        ><span>{{ page }}</span></ElPagination
      >
    </ElCard>
    <ElDrawer
      v-model="drawer"
      :title="detail?.report ? '举报详情' : '内容详情'"
      :size="compact ? '100%' : 'min(600px,94vw)'"
      :close-on-click-modal="false"
      :before-close="close"
      destroy-on-close
    >
      <section v-loading="inspecting" class="shan-admin">
        <ElAlert v-if="detailError" :title="detailError" type="error" :closable="false" />
        <template v-if="detail">
          <div v-if="detail.report" class="report-note record">
            <strong
              >举报 #{{ detail.report.id }} · {{ states[detail.report.status] }} ·
              {{ reasons[detail.report.reason] || detail.report.reason }}</strong
            >
            <p>{{ detail.report.note || '未填写补充说明' }}</p>
            <ElAlert
              v-if="detail.report.target_version !== detail.target.version"
              type="warning"
              :closable="false"
              title="内容在举报后已变更，请核对当前版本再操作。"
            />
          </div>
          <article class="record">
            <div class="record-note"
              >{{ labels[detail.kind] }} #{{ detail.target.id }} · 版本
              {{ detail.target.version }} · {{ states[detail.target.status] }}</div
            >
            <h2 class="record-title">{{ detail.target.title || '无标题主题' }}</h2>
            <div v-if="detail.kind !== 'topic'" class="record-note"
              >来源主题 #{{ detail.target.topic_id }} ·
              {{ states[detail.target.topic_status] || '不可用' }}</div
            >
            <p class="club-text">{{ detail.target.body || '无附言' }}</p>
            <div class="record-note"
              >待处理举报 {{ detail.pending }} 条 · 最近更新
              {{ detail.target.updated_at.slice(0, 16) }}</div
            >
            <details v-for="source in detail.context" :key="source.kind" class="context">
              <summary
                >展开来源{{ labels[source.kind] }} #{{ source.id }} ·
                {{ states[source.status] }}</summary
              >
              <p class="club-text">{{ source.body || '无附言' }}</p>
            </details>
            <details v-if="detail.images.length" class="context" @toggle="toggleImages">
              <summary>查看主题配图（{{ detail.images.length }} 张）</summary>
              <div v-if="showImages" class="attachments">
                <a
                  v-for="(src, i) in detail.images"
                  :key="src"
                  :href="src"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  <img
                    :src="src"
                    :alt="`主题配图 ${i + 1}`"
                    loading="lazy"
                    referrerpolicy="no-referrer"
                  />
                </a>
              </div>
            </details>
            <p v-else-if="detail.imageCount" class="record-note"
              >配图 {{ detail.imageCount }} 张 · 当前不可公开查看</p
            >
            <div v-if="detail.books.length" class="linked-books">
              <RouterLink
                v-for="b in detail.books"
                :key="b.id"
                :to="{ path: '/admin/books', query: { book: b.id } }"
                class="text-theme"
                >关联作品 · {{ b.title }} #{{ b.id }}</RouterLink
              >
            </div>
            <details v-if="detail.history?.length" class="context">
              <summary>最近 {{ detail.history.length }} 条版务记录</summary>
              <div v-for="log in detail.history" :key="log.id" class="log-row">
                <strong>{{ verbs[log.action] }}</strong> · {{ log.created_at.slice(0, 16) }} ·
                管理员 #{{ log.admin_id }}
                <p>{{ log.reason }}</p>
              </div>
            </details>
            <a
              v-if="detail.visible"
              target="_blank"
              rel="noopener noreferrer"
              class="text-theme"
              :href="`/club/t/${detail.target.topic_id}/`"
              >查看公开主题 ↗</a
            >
          </article>
          <OperationResult v-model="op" @success="saved" />
          <template v-if="actions.length && op?.state !== 'pending'">
            <ElInput
              v-model.trim="reason"
              :disabled="busy"
              type="textarea"
              :rows="3"
              maxlength="200"
              show-word-limit
              placeholder="处置理由（必填，不填写身份资料）"
            />
            <p v-if="detail.report" class="record-note my-3"
              >处理或驳回仅关闭这条举报；隐藏并结案还会改变内容可见性。</p
            >
            <div class="record-actions mt-3"
              ><ElButton
                v-for="a in actions"
                :key="a"
                :type="a === 'hide' ? 'danger' : 'primary'"
                plain
                :disabled="!reason || busy"
                @click="moderate(a)"
                >{{ actionName(a) }}</ElButton
              ></div
            >
          </template>
        </template>
      </section>
    </ElDrawer>
  </main>
</template>
<script setup lang="ts">
  import {
    permits,
    confirmAction,
    sendCommand,
    type OpResult,
    useConsoleQuery
  } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  import { useConsoleLayout } from '../useConsoleLayout'
  import OperationResult from '../OperationResult.vue'
  defineOptions({ name: 'AdminClub' })
  type Day = {
    day: string
    discussion: number
    recommendation: number
    reply: number
    closed: number
    minutes: number | null
  }
  type Item = {
    id: string
    target_type: string
    target_id: string
    target_version: number
    topic_id: string
    topic_status: string
    type: string
    status: string
    version: number
    title: string
    body: string
    excerpt: string
    created_at: string
    updated_at: string
    reason: string
    note: string
    admin_id: number
    report_id: string
    action: string
    is_pinned: number
    is_featured: number
  }
  type Detail = {
    kind: string
    target: Item
    report: Item | null
    books: { id: string; title: string }[]
    context: { kind: string; id: string; body: string; status: string }[]
    images: string[]
    history: Item[] | null
    pending: number
    imageCount: number
    visible: boolean
    restorable: boolean
    writable: boolean
  }
  const labels: Record<string, string> = {
    report: '举报',
    topic: '主题',
    reply: '回复',
    repost: '转发',
    repost_reply: '转发评论',
    log: '版务记录',
    overdue: '超过 24 小时',
    pinned: '置顶',
    featured: '精华',
    discussion: '讨论',
    recommendation: '推书'
  }
  const states: Record<string, string> = {
    visible: '可见',
    hidden: '已隐藏',
    deleted: '已删除',
    open: '待处理',
    resolved: '已处理',
    dismissed: '已驳回'
  }
  const reasons: Record<string, string> = {
    spam: '广告',
    abuse: '骚扰',
    inappropriate: '不当内容',
    spoiler: '剧透',
    other: '其他'
  }
  const verbs: Record<string, string> = {
    hide: '隐藏',
    restore: '恢复',
    pin: '置顶',
    unpin: '取消置顶',
    feature: '加精',
    unfeature: '取消精华',
    resolve: '标记已处理',
    dismiss: '驳回举报'
  }
  const content = ['topic', 'reply', 'repost', 'repost_reply']
  const tabs = computed(() => ['report', ...content, ...(permits('club.logs.read') ? ['log'] : [])])
  const { compact } = useConsoleLayout()
  const {
    result: summary,
    load: overview,
    failure: summaryFailure
  } = useConsoleQuery<{ pending: number; overdue: number; writable: boolean; trend: Day[] }>()
  const { result, loading, failure, load } = useConsoleQuery<V2Page<Item>>()
  const {
    result: detail,
    loading: inspecting,
    failure: detailError,
    load: inspect,
    clear
  } = useConsoleQuery<Detail>()
  const totals = computed(() =>
    ['discussion', 'recommendation', 'reply'].map((key) => ({
      label: labels[key],
      value: summary.value?.trend.reduce(
        (n, d) => n + d[key as 'discussion' | 'recommendation' | 'reply'],
        0
      )
    }))
  )
  const tab = ref('report'),
    keyword = ref(''),
    topic = ref(''),
    reasonFilter = ref(''),
    actionFilter = ref(''),
    status = ref('open'),
    filter = ref(''),
    id = ref(''),
    target = ref(''),
    admin = ref(''),
    start = ref(''),
    end = ref(''),
    page = ref(1)
  const more = ref(false),
    expanded = ref(false),
    drawer = ref(false),
    busy = ref(false),
    reason = ref(''),
    path = ref('')
  const op = ref<OpResult>()
  const showImages = ref(false)
  function toggleImages(event: Event) {
    showImages.value = (event.target as HTMLDetailsElement).open
  }
  const options = computed(() =>
    tab.value === 'report'
      ? [...content, 'overdue']
      : tab.value === 'log'
        ? content
        : tab.value === 'topic'
          ? ['discussion', 'recommendation', 'pinned', 'featured']
          : []
  )
  const tone = (s: string) => (s === 'open' ? 'warning' : s === 'visible' ? 'success' : 'info')
  function heading(r: Item) {
    if (!r.target_type) return r.title || labels[tab.value]
    const prefix = tab.value === 'report' ? reasons[r.reason] || r.reason : verbs[r.action]
    return `${prefix} · ${labels[r.target_type]} #${r.target_id}`
  }
  function select(t: string, value = '') {
    tab.value = t
    status.value = t === 'report' ? 'open' : ''
    filter.value = value
    keyword.value = topic.value = reasonFilter.value = actionFilter.value = ''
    id.value = target.value = admin.value = start.value = end.value = ''
    more.value = false
    search()
  }
  function filterChanged() {
    if (filter.value === 'overdue') status.value = 'open'
    search()
  }
  function search() {
    page.value = 1
    list()
  }
  function list() {
    void load('/club/list', {
      tab: tab.value,
      status: status.value,
      filter: filter.value,
      id: id.value,
      keyword: keyword.value,
      topic: topic.value,
      action: actionFilter.value,
      reason: reasonFilter.value,
      target: target.value,
      admin: admin.value,
      start: start.value || '',
      end: end.value || '',
      current: page.value
    })
  }
  function refresh() {
    list()
    void overview('/club/overview')
  }
  function open(row: Item) {
    if (busy.value) return
    showImages.value = false
    path.value =
      tab.value === 'log'
        ? `/club/${row.target_type}/${row.target_id}`
        : `/club/${tab.value}/${row.id}`
    drawer.value = true
    reason.value = ''
    op.value = undefined
    void inspect(path.value)
  }
  function close(done: () => void) {
    if (!busy.value) {
      clear()
      reason.value = ''
      done()
    }
  }
  const actions = computed(() => {
    const d = detail.value
    if (!d?.writable) return []
    const r = d.target
    const manage = permits('club.content.manage')
    if (d.report)
      return d.report.status === 'open' && permits('club.reports.manage')
        ? ['resolve', 'dismiss', ...(d.visible && manage ? ['hide'] : [])]
        : []
    const a: string[] = []
    if (manage && d.visible) a.push('hide')
    if (manage && r.status === 'hidden' && d.restorable) a.push('restore')
    if (permits('club.flags.manage') && d.kind === 'topic' && r.status === 'visible')
      a.push(r.is_pinned ? 'unpin' : 'pin', r.is_featured ? 'unfeature' : 'feature')
    return a
  })
  const actionName = (a: string) => (a === 'hide' && detail.value?.report ? '隐藏并结案' : verbs[a])
  function saved() {
    reason.value = ''
    showImages.value = false
    refresh()
    void inspect(path.value)
  }
  async function moderate(action: string) {
    const d = detail.value
    if (!d || !reason.value || busy.value) return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `${actionName(action)}：${labels[d.kind]} #${d.target.id}（版本 ${d.target.version}）？`
        ))
      )
        return
      op.value = await sendCommand(path.value, {
        action,
        version: d.target.version,
        reason: reason.value
      })
      if (op.value.state === 'success') saved()
    } finally {
      busy.value = false
    }
  }
  onMounted(refresh)
</script>
<style scoped>
  .club-summary,
  .week-detail {
    display: grid;
    gap: 12px;
    grid-template-columns: 1fr 1fr 2fr;
    margin-bottom: 16px;
  }
  .club-summary > *,
  .day {
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    text-align: left;
    padding: 16px;
    border-radius: 10px;
    color: var(--el-text-color-regular);
  }
  .club-summary button {
    cursor: pointer;
  }
  .club-summary strong {
    display: block;
    font-size: 28px;
    margin-top: 6px;
    color: var(--el-text-color-primary);
  }
  .club-summary .late {
    color: var(--el-color-danger);
  }
  .week-values,
  .club-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 10px 20px;
    margin-top: 12px;
  }
  .week-values b {
    font-size: 18px;
    color: var(--el-text-color-primary);
  }
  .week-detail {
    grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr));
  }
  .day {
    display: grid;
    gap: 6px;
  }
  .club-tabs {
    margin: 0 0 18px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    gap: 4px 18px;
  }
  .club-tabs button {
    min-height: 44px;
    color: var(--el-text-color-regular);
    cursor: pointer;
    border-bottom: 2px solid transparent;
  }
  .club-tabs button[aria-pressed='true'] {
    font-weight: 600;
    border-color: currentColor;
    color: var(--el-color-primary);
  }
  .report-note {
    background: var(--el-color-warning-light-9);
    padding: 16px;
    border-radius: 10px;
  }
  .club-text {
    white-space: pre-wrap;
    line-height: 1.75;
    font-size: 16px;
  }
  .context {
    border-top: 1px solid var(--el-border-color-lighter);
    overflow-wrap: anywhere;
  }
  .context summary,
  .linked-books a {
    cursor: pointer;
    min-height: 44px;
    padding-block: 10px;
    line-height: 1.5;
  }
  .log-row,
  .context p {
    padding: 6px 0;
    line-height: 1.6;
  }
  .attachments {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(105px, 1fr));
    gap: 8px;
  }
  .attachments img {
    width: 100%;
    height: 112px;
    object-fit: contain;
    background: var(--el-fill-color-light);
    border-radius: 6px;
  }
  .linked-books {
    display: grid;
  }
  @media (width>=900px) {
    .club-line {
      grid-template-columns: minmax(0, 1fr) 120px;
      gap: 36px;
      align-items: center;
    }
  }
  @media (width<900px) {
    .club-summary {
      grid-template-columns: 1fr 1fr;
    }
    .week {
      grid-column: 1/-1;
    }
    .club-summary > * {
      padding: 12px;
    }
    .week-values {
      gap: 8px 12px;
    }
  }
</style>
