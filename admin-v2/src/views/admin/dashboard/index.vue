<template>
  <main class="shan-admin overview" v-loading="loading && !base && !report">
    <header class="heading">
      <div class="heading-copy"
        ><h1>编辑值班台</h1
        ><p v-if="report" class="sub"
          >北京时间 {{ report.at }} 更新 · {{ area ? `作品区域 ${area}` : '当前授权范围'
          }}<span v-if="report.summaryAt"> · 阅读汇总截至 {{ report.summaryAt }}</span></p
        ></div
      >
      <div class="tools">
        <ElSegmented v-model="days" :options="periods" aria-label="统计日期范围" />
        <ElButton :loading="loading" @click="load()"
          ><ArtSvgIcon icon="ri:refresh-line" />刷新</ElButton
        >
      </div>
    </header>
    <ElAlert v-if="error" :closable="false" type="error" :title="error" />
    <ElAlert
      v-if="
        base?.attention &&
        (base.attention.overdueArchive || base.attention.pending + base.attention.previous > 0)
      "
      type="warning"
      :closable="false"
    >
      <RouterLink to="/admin/system"
        >{{ base.attention.overdueArchive ? '审计归档滞后。' : '' }}待复核操作
        {{ base.attention.pending + base.attention.previous }} 项，前往运行与复核 →</RouterLink
      >
    </ElAlert>
    <ElAlert
      v-if="report?.warnings.length"
      :closable="false"
      type="warning"
      :title="report.warnings.join('；')"
    />
    <nav v-if="links.length" class="panel queue" aria-label="值班待办及常用入口">
      <RouterLink
        v-for="item in links"
        :key="item.name"
        :to="item.to"
        :class="{ pending: item.task && item.value }"
      >
        <span><ArtSvgIcon :icon="item.icon" />{{ item.name }}</span>
        <strong>{{ number(item.value) }}<ArtSvgIcon icon="ri:arrow-right-up-line" /></strong>
      </RouterLink>
    </nav>
    <template v-if="report">
      <section v-if="report.coverage" class="panel">
        <div class="bar"
          ><h2>读者活动</h2
          ><ElSegmented v-model="surface" :options="surfaces" aria-label="读者活动来源"
        /></div>
        <template v-if="report.activity">
          <div class="metrics">
            <div v-for="item in activeMetrics" :key="item.name">
              <span>{{ item.name }}</span
              ><strong>{{ number(item.members + item.guests) }}</strong>
              <small>账号 {{ number(item.members) }} · 访客 {{ number(item.guests) }}</small>
            </div>
          </div>
          <p class="sub"
            ><i :class="{ fresh: !report.coverage.stale }"></i
            >{{ report.coverage.stale ? '最近 5 分钟无入账，可能存在延迟' : '约每 45 秒刷新' }} ·
            最近入账 {{ report.coverage.latest }} · 保留期首个观测时段
            {{ report.coverage.first }} 起，未覆盖时段不补算</p
          >
        </template>
        <p v-else class="notice"
          >所选端最近 30
          日尚未采集到活动。在线、活跃、阅读与时长暂不显示，历史人气不代替真实阅读。</p
        >
      </section>
      <div class="columns" :class="{ single: !report.rankings || !showTrend }">
        <div class="stack" v-if="showTrend">
          <section class="panel">
            <div class="bar"
              ><h2>{{ days === '1' ? '分时趋势' : '每日趋势' }}</h2>
              <ElSegmented
                v-if="modes.length > 1"
                v-model="mode"
                :options="modes"
                aria-label="趋势指标"
              />
            </div>
            <div class="trend-summary">
              <div v-if="report.publications !== null"
                ><span>章节首发</span><strong>{{ number(report.publications) }}</strong></div
              >
              <template v-if="report.activity">
                <div v-for="m in readingMetrics" :key="m.key"
                  ><span>{{ m.name }}</span
                  ><strong>{{ number(sum(m.key)) }}</strong></div
                >
              </template>
            </div>
            <TrendChart :days="days" :points="report.trend" :mode="mode" />
            <p class="sub">{{
              mode === 'publish'
                ? '按现存章节首次公开时间统计，不含仅编辑、未公开或无首发时间的章节。与读者端筛选无关。'
                : `${surfaceName}，缺测时段留空。访问为前台页面浏览；同章阅读累计满 30 秒记一次有效阅读，间隔半小时后重新计算。`
            }}</p>
          </section>
          <section v-if="report.activity" class="panel">
            <div class="bar"
              ><h2>阅读时长</h2><span class="sub">{{ period }} · {{ surfaceName }}</span></div
            >
            <div class="audiences">
              <article v-for="group in groups" :key="group.key">
                <h3
                  >{{ group.name
                  }}<small>有效读者 {{ number(report.activity[group.key].readers) }}</small></h3
                >
                <strong>{{ duration(report.activity[group.key].average) }}</strong
                ><span> / 人均</span>
                <template v-if="report.readerBoard">
                  <ol v-if="report.readerBoard[group.key].length">
                    <li v-for="(reader, i) in report.readerBoard[group.key]" :key="i"
                      ><span
                        >{{ i + 1 }}.
                        {{ reader.hint ? `账号 ····${reader.hint}` : '匿名访客' }}</span
                      ><b>{{ duration(reader.seconds) }}</b></li
                    > </ol
                  ><p v-else class="sub">本组不足 5 人，不展示个体排行。</p>
                </template>
              </article>
            </div>
          </section>
        </div>
        <section v-if="report.rankings" class="panel rankings">
          <div class="bar"
            ><h2>小说排行</h2>
            <ElSelect
              v-if="boards.length"
              v-model="board"
              aria-label="小说排行指标"
              class="ranking-choice"
            >
              <ElOption v-for="item in boards" :key="item" :label="titles[item]" :value="item" />
            </ElSelect>
          </div>
          <p class="sub">{{ period }} · {{ legacyBoard ? '全部来源' : surfaceName }} · 前 10 名</p>
          <ol v-if="ranking.length" class="book-list">
            <li v-for="(item, idx) in ranking" :key="item.id">
              <button
                type="button"
                :aria-label="`查看${item.title}的作品数据`"
                @click="stats?.open(item.id, days, legacyBoard ? 'all' : surface)"
              >
                <b>{{ String(idx + 1).padStart(2, '0') }}</b>
                <span
                  >{{ item.title || `作品 #${item.id}`
                  }}<i :style="{ width: `${(item.value / ranking[0].value) * 100}%` }"></i
                ></span>
                <strong>{{
                  board === 'duration' ? duration(item.value) : number(item.value)
                }}</strong>
              </button>
            </li>
          </ol>
          <ElEmpty v-else :image-size="70" description="此区间没有可展示的排行" />
          <p class="sub">{{ descriptions[board] }}</p>
        </section>
      </div>
      <LegacyCounters v-if="permits('analytics.legacy.read')" class="panel" />
      <details class="panel rules"
        ><summary>统计口径与覆盖范围</summary>
        <p
          >区间为 {{ report.begin }} 至
          {{ report.at }}，北京时间。读者活动只计已接入且实际发来前台活动的电脑网页、移动网页和
          App。不含 API 预取和未接入的客户端。</p
        >
        <p
          >在线为最近 5 分钟的活动主体；日、周、月活为今天、含今天近 7、30
          个自然日内分别去重的账号和访客会话数，不是精确人数。登录前后、不同浏览器和会话到期可能产生不同主体。</p
        >
        <p
          >同一主体同一作品详情或同一正文章节 60
          秒内合并打开。仅计可见且活跃的阅读页，跨标签不叠加，闲置两分钟暂停。人均为区间内达到有效阅读的各主体阅读秒数的平均值。访客不展示可追踪编号。</p
        >
      </details>
      <ElEmpty
        v-if="!links.length && !report.coverage && !showTrend && !report.rankings"
        description="当前账号尚未分配业务数据权限"
      />
    </template>
    <BookInsights ref="stats" />
  </main>
</template>

<script setup lang="ts">
  import { fetchInsights, fetchV2Dashboard, type Insights, type Ranking } from '@/api/admin-v2'
  import TrendChart from './TrendChart.vue'
  import BookInsights from './BookInsights.vue'
  import LegacyCounters from './LegacyCounters.vue'
  import { permits } from '@/api/console'
  import { useUserStore } from '@/store/modules/user'
  import { periods, surfaces, number, duration } from './metrics'
  defineOptions({ name: 'AdminDashboard' })
  const area = useUserStore().selectedArea
  const stats = ref<InstanceType<typeof BookInsights>>()
  const days = ref('1'),
    surface = ref('all')
  const period = computed(() => periods.find((p) => p.value === days.value)?.label)
  const surfaceName = computed(() => surfaces.find((p) => p.value === surface.value)?.label)
  const report = ref<Insights>()
  const base = ref<Awaited<ReturnType<typeof fetchV2Dashboard>>>()
  const loading = ref(false),
    error = ref('')
  const mode = ref<'read' | 'publish' | 'traffic'>('publish')
  const modes = computed(() => [
    ...(report.value?.publications != null ? [{ label: '首发', value: 'publish' }] : []),
    ...(report.value?.activity
      ? [
          { label: '阅读', value: 'read' },
          { label: '访问', value: 'traffic' }
        ]
      : [])
  ])
  const showTrend = computed(() => modes.value.length > 0)
  const links = computed(() =>
    [
      {
        name: '待审作品',
        value: report.value?.pendingBooks,
        to: '/admin/books?status=2',
        icon: 'ri:inbox-2-line',
        task: true
      },
      {
        name: '待审章节',
        value: report.value?.pendingChapters,
        to: '/admin/review',
        icon: 'ri:draft-line',
        task: true
      },
      {
        name: '待处置举报',
        value: report.value?.pendingReports,
        to: '/admin/club',
        icon: 'ri:chat-check-line',
        task: true
      },
      { name: '在管作品', value: base.value?.books, to: '/admin/books', icon: 'ri:book-open-line' },
      {
        name: '在管作者',
        value: base.value?.authors,
        to: '/admin/authors',
        icon: 'ri:quill-pen-line'
      },
      {
        name: '今日审计',
        value: base.value?.auditsToday,
        to: '/admin/audit',
        icon: 'ri:shield-check-line'
      }
    ].filter((item) => item.value != null)
  )
  const groups = [
    { key: 'members', name: '登录账号' },
    { key: 'guests', name: '访客' }
  ] as const
  const activeMetrics = computed(() => {
    const labels = {
      online: '在线 · 近 5 分钟',
      daily: '今日活跃',
      weekly: '近 7 日活跃',
      monthly: '近 30 日活跃'
    }
    const activity = report.value?.activity
    return activity
      ? (Object.keys(labels) as (keyof typeof labels)[]).map((k) => ({
          name: labels[k],
          members: activity.members[k],
          guests: activity.guests[k]
        }))
      : []
  })
  const readingMetrics = [
    { key: 'bookOpens', name: '作品打开' },
    { key: 'chapterOpens', name: '章节打开' },
    { key: 'reads', name: '有效阅读' }
  ] as const
  const sum = (key: (typeof readingMetrics)[number]['key']) =>
    report.value?.trend.reduce<number | null>(
      (n, v) => (v[key] === null ? n : (n ?? 0) + v[key]),
      null
    )
  const titles: Record<Ranking, string> = {
    readers: '有效读者',
    opens: '作品打开',
    chapters: '章节打开',
    duration: '阅读时长',
    favorites: '新增收藏',
    orders: '金币订阅'
  }
  const descriptions: Record<Ranking, string> = {
    readers: '按去重有效读者排序，同数时优先展示总阅读时长较长的作品。',
    opens: '作品详情打开次数，不含章节和目录。',
    chapters: '可阅读正文章节的打开次数，不计算付费拦截页。',
    duration: '区间内累计活跃阅读时长。',
    favorites: '区间内创建且仍保留的去重收藏，已取消的不计入。',
    orders: '按金币订阅订单数量排序，并非收入金额。'
  }
  const board = ref<Ranking>('readers')
  const boards = computed(() =>
    (Object.keys(titles) as Ranking[]).filter((k) => report.value?.rankings?.[k])
  )
  const ranking = computed(() => report.value?.rankings?.[board.value] ?? [])
  const legacyBoard = computed(() => board.value === 'orders' || board.value === 'favorites')
  let request: AbortController | undefined
  let timer: ReturnType<typeof setTimeout> | undefined
  let active = false
  const stop = () => {
    clearTimeout(timer)
    request?.abort()
    request = undefined
    loading.value = false
  }
  const load = async () => {
    stop()
    if (document.hidden || !active) return
    const current = new AbortController()
    request = current
    loading.value = true
    const [a, b] = await Promise.allSettled([
      fetchV2Dashboard(current.signal),
      fetchInsights({ days: days.value, surface: surface.value }, current.signal)
    ])
    if (current.signal.aborted) return
    base.value = a.status === 'fulfilled' ? a.value : undefined
    report.value = b.status === 'fulfilled' ? b.value : undefined
    error.value = [a, b].some((r) => r.status === 'rejected')
      ? '部分指标未载入，请检查连接或刷新重试。'
      : ''
    if (!boards.value.includes(board.value))
      board.value =
        boards.value.find((k) => report.value?.rankings?.[k]?.length) ??
        boards.value[0] ??
        'readers'
    if (!modes.value.some((m) => m.value === mode.value))
      mode.value = report.value?.activity ? 'read' : 'publish'
    loading.value = false
    timer = setTimeout(load, 45000)
  }
  const activate = () => {
    if (!active) {
      active = true
      void load()
    }
  }
  const deactivate = () => {
    active = false
    stop()
    report.value = undefined
    base.value = undefined
  }
  const visibility = () => {
    if (document.hidden) stop()
    else if (active) void load()
  }
  watch([days, surface], () => {
    report.value = undefined
    void load()
  })
  onMounted(() => {
    document.addEventListener('visibilitychange', visibility)
    activate()
  })
  onActivated(activate)
  onDeactivated(deactivate)
  onBeforeUnmount(() => {
    deactivate()
    document.removeEventListener('visibilitychange', visibility)
  })
</script>

<style scoped lang="scss">
  .overview {
    --ink: var(--shan-ink, #365ec8);
    --mist: var(--el-color-primary-light-9);
    --rule: var(--el-border-color-lighter);
    display: grid;
    gap: 16px;
    grid-template-columns: minmax(0, 1fr);
    font-variant-numeric: tabular-nums;
    padding: 4px;
    line-height: 1.55;
  }
  .heading,
  .bar,
  .tools,
  h3,
  .audiences li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
  }
  h1 {
    font-weight: 650;
    font-size: 23px;
    letter-spacing: 0.04em;
  }
  h2 {
    font-size: 17px;
    font-weight: 620;
  }
  h3,
  span,
  .queue a {
    font-size: 14px;
  }
  .sub,
  small,
  .notice,
  span {
    color: var(--el-text-color-regular);
  }
  .sub,
  small,
  .notice,
  .rules {
    font-size: 13px;
  }
  .notice {
    margin-top: 14px;
    line-height: 1.8;
  }
  .sub {
    margin-top: 5px;
    line-height: 1.7;
    overflow-wrap: anywhere;
  }
  .sub i {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    margin-right: 7px;
    background: #d79934;
  }
  .sub i.fresh {
    background: var(--el-color-primary);
  }
  .panel,
  .columns > *,
  .stack > * {
    min-width: 0;
  }
  .panel {
    background: var(--el-bg-color);
    padding: 20px 22px;
    border: 1px solid var(--rule);
    border-radius: 12px;
  }
  .queue,
  .metrics,
  .trend-summary,
  .audiences {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 14px;
  }
  .queue {
    padding: 0;
    overflow: hidden;
    gap: 0;
  }
  .queue a {
    padding: 18px 22px;
    display: grid;
    gap: 4px;
    border-right: 1px solid var(--rule);
    color: inherit;
  }
  .queue a:last-child {
    border-right: 0;
  }
  .queue a:hover,
  .book-list button:hover {
    background: var(--el-fill-color-lighter);
    color: var(--ink);
  }
  .queue a span,
  .queue a strong {
    display: flex;
    align-items: center;
    gap: 7px;
  }
  .queue a strong {
    justify-content: space-between;
    font-size: 26px;
    font-weight: 600;
  }
  .queue a strong :deep(svg) {
    font-size: 16px;
    color: var(--el-text-color-placeholder);
  }
  .queue .pending {
    background: var(--mist);
    color: var(--ink);
  }
  .pending span {
    color: inherit;
  }
  .metrics,
  .trend-summary,
  .audiences {
    margin: 18px 0 10px;
  }
  .metrics strong,
  .trend-summary strong {
    display: block;
    margin: 2px 0;
    font-size: 26px;
    font-weight: 600;
  }
  .metrics > div:first-child strong {
    color: var(--ink);
  }
  .metrics small,
  h3 small {
    display: block;
    font-size: 12px;
    font-weight: 400;
  }
  .columns {
    display: grid;
    grid-template-columns: minmax(0, 1.65fr) minmax(310px, 1fr);
    gap: 16px;
    align-items: start;
  }
  .stack {
    display: grid;
    gap: 16px;
    grid-template-columns: minmax(0, 1fr);
  }
  .columns.single {
    grid-template-columns: minmax(0, 1fr);
  }
  .trend-summary {
    grid-template-columns: repeat(auto-fit, minmax(84px, 1fr));
    gap: 8px;
  }
  .trend-summary strong,
  .audiences strong {
    font-size: 21px;
    font-weight: 580;
  }
  .audiences {
    margin-bottom: 0;
    gap: 18px 28px;
    overflow-wrap: anywhere;
  }
  .ranking-choice {
    width: 168px;
    max-width: 100%;
  }
  .audiences h3 {
    margin-bottom: 6px;
  }
  .audiences li {
    border-top: 1px solid var(--rule);
    padding: 9px 0;
    font-size: 13px;
  }
  .audiences ol {
    margin-top: 12px;
  }
  .book-list {
    margin: 12px 0;
  }
  .book-list button {
    width: 100%;
    text-align: left;
    color: inherit;
    cursor: pointer;
    display: grid;
    grid-template-columns: minmax(20px, max-content) minmax(0, 1fr) auto;
    align-items: center;
    gap: 10px;
    min-height: 48px;
    padding: 9px 0;
    font-size: 14px;
  }
  .book-list b {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
  .book-list li:nth-child(-n + 3) b {
    color: var(--ink);
  }
  .book-list span {
    display: grid;
    min-width: 0;
    gap: 5px;
    overflow-wrap: anywhere;
    color: inherit;
  }
  .book-list i {
    height: 3px;
    background: var(--el-color-primary-light-7);
    border-radius: 6px;
    max-width: 100%;
  }
  .book-list li:nth-child(-n + 3) i {
    background: var(--el-color-primary);
  }
  .book-list strong {
    font-weight: 600;
  }
  .rules summary {
    cursor: pointer;
    font-size: 14px;
  }
  .rules p {
    margin-top: 8px;
    color: var(--el-text-color-regular);
  }
  @media (min-width: 1101px) {
    .overview,
    .stack,
    .columns {
      gap: 12px;
    }
    .heading-copy {
      display: flex;
      align-items: baseline;
      gap: 18px;
      flex-wrap: wrap;
    }
    .panel:not(.queue) {
      padding: 14px 18px;
    }
    .queue a {
      padding: 11px 15px;
      gap: 1px;
    }
    .queue a strong {
      font-size: 24px;
    }
    .trend-summary,
    .metrics {
      margin: 10px 0 6px;
    }
    .metrics strong,
    .trend-summary strong {
      line-height: 1.3;
    }
    .metrics > div {
      padding-left: 15px;
      border-left: 1px solid var(--rule);
    }
    .metrics > div:first-child {
      padding-left: 0;
      border-left: 0;
    }
    .overview :deep(.chart) {
      margin-top: 6px;
      height: 218px;
    }
  }
  @media (max-width: 1100px) {
    .columns {
      grid-template-columns: minmax(0, 1fr);
    }
    .queue {
      grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    }
    .queue a {
      padding: 16px;
    }
  }
  @media (max-width: 767px) {
    .overview {
      gap: 12px;
      padding: 0;
    }
    .panel {
      padding: 15px;
    }
    .queue,
    .metrics,
    .trend-summary {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .queue {
      padding: 0;
    }
    .queue a {
      padding: 10px 12px;
      gap: 2px;
      border-bottom: 1px solid var(--rule);
    }
    .queue a,
    .metrics > div,
    .trend-summary > div {
      min-width: 0;
      overflow-wrap: anywhere;
    }
    .queue a:nth-child(2n) {
      border-right: 0;
    }
    .queue a:last-child:nth-child(odd) {
      display: flex;
      align-items: center;
      justify-content: space-between;
      grid-column: span 2;
      border: 0;
    }
    .tools {
      width: 100%;
    }
    .tools :deep(.el-segmented) {
      flex: 1 0 min(195px, 100%);
      max-width: min(244px, 100%);
    }
    .bar :deep(.el-segmented) {
      width: min(100%, clamp(180px, 55vw, 232px));
    }
    .metrics {
      margin-top: 12px;
    }
    .metrics strong,
    .queue a strong {
      font-size: 22px;
    }
    .metrics small {
      font-size: 12px;
    }
    .heading :deep(.el-button),
    :deep(.el-segmented) {
      min-height: 44px;
      max-width: 100%;
      height: auto;
    }
    :deep(.el-segmented__group),
    :deep(.el-segmented__item) {
      min-width: 0;
    }
    :deep(.el-segmented__item-label) {
      white-space: normal;
      overflow-wrap: anywhere;
      line-height: 1.4;
    }
    .heading :deep(.el-segmented__item),
    .bar :deep(.el-segmented__item) {
      padding: 3px 4px;
      min-height: 44px;
    }
    .rules summary {
      min-height: 32px;
      line-height: 32px;
    }
  }
</style>
