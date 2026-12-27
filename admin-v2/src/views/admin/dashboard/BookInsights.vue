<template>
  <ElDrawer
    v-model="visible"
    title="作品数据"
    :size="compact ? '100%' : 'min(680px,92vw)'"
    destroy-on-close
    @closed="clear"
  >
    <section class="shan-admin book-data" v-loading="loading">
      <div class="page-line">
        <ElSegmented v-model="days" :options="periods" aria-label="作品数据日期范围" />
        <ElSegmented v-model="surface" :options="surfaces" aria-label="作品数据来源" />
      </div>
      <ElAlert v-if="failure" type="error" :closable="false" :title="failure" />
      <section v-if="result">
        <h2 class="record-title">{{ result.title }}</h2>
        <div class="record-note"
          >{{ result.author || '未署名' }} · #{{ book }} · 北京时间 {{ result.at }}</div
        >
        <ElAlert
          v-if="result.warnings.length"
          type="warning"
          :closable="false"
          :title="result.warnings.join('；')"
        />
        <dl v-if="result.activity" class="numbers">
          <div v-for="item in values" :key="item[0]"
            ><dt>{{ item[0] }}</dt
            ><dd>{{ item[1] }}</dd></div
          >
        </dl>
        <ElEmpty v-else :image-size="65" description="本区间、所选端没有该书的阅读记录" />
        <div class="record-note">以下三项来自原业务表，不按终端区分</div>
        <dl class="numbers">
          <div v-if="result.publications !== null"
            ><dt>章节首发</dt><dd>{{ num(result.publications) }}</dd></div
          >
          <div
            ><dt>新增收藏</dt><dd>{{ num(result.favorites) }}</dd></div
          >
          <div
            ><dt>金币订单</dt><dd>{{ num(result.orders) }}</dd></div
          >
        </dl>
        <template v-if="modes.length">
          <div class="page-line"
            ><h3>区间趋势</h3
            ><ElSegmented v-model="mode" :options="modes" aria-label="作品趋势指标"
          /></div>
          <TrendChart :points="result.trend" :mode="mode" :days="days" />
        </template>
        <p class="record-note"
          >{{ result.begin }} 至
          {{
            result.at
          }}。有效读者按主体去重；阅读时长是前台累计时长，缺测时段不补零。收藏仅计仍保留的记录，金币订单不是收入。首发以仍有首次公开时间的章节为准。</p
        >
      </section>
    </section>
    <template #footer
      ><ElButton @click="refresh">刷新</ElButton
      ><ElButton type="primary" @click="visible = false">返回</ElButton></template
    >
  </ElDrawer>
</template>
<script setup lang="ts">
  import type { InsightPoint } from '@/api/admin-v2'
  import { useConsoleQuery } from '@/api/console'
  import { useConsoleLayout } from '../useConsoleLayout'
  import TrendChart from './TrendChart.vue'
  import { periods, surfaces, duration, number as num } from './metrics'
  const { compact } = useConsoleLayout()
  const visible = ref(false),
    book = ref(''),
    days = ref('7'),
    surface = ref('all')
  const { result, loading, failure, load, clear } = useConsoleQuery<{
    title: string
    author: string
    at: string
    begin: string
    trend: InsightPoint[]
    warnings: string[]
    orders: number | null
    favorites: number | null
    publications: number | null
    activity: {
      opens: number
      chapters: number
      duration: number
      readers: number
      reads: number
    } | null
  }>()
  const mode = ref<'read' | 'traffic' | 'publish'>('read')
  const modes = computed(() => [
    ...(result.value?.activity
      ? [
          { value: 'read', label: '阅读' },
          { value: 'traffic', label: '访问' }
        ]
      : []),
    ...(result.value?.publications != null ? [{ value: 'publish', label: '首发' }] : [])
  ])
  const values = computed(() => {
    const a = result.value?.activity
    return a
      ? [
          ['作品打开', num(a.opens)],
          ['章节打开', num(a.chapters)],
          ['有效阅读', num(a.reads)],
          ['有效读者', num(a.readers)],
          ['阅读时长', duration(a.duration)]
        ]
      : []
  })
  async function refresh() {
    if (!visible.value) return
    await load('/insights/book/' + book.value, { days: days.value, surface: surface.value })
    if (result.value && !modes.value.some((m) => m.value === mode.value))
      mode.value = result.value.activity ? 'read' : 'publish'
  }
  function open(id: string, period = '7', platform = 'all') {
    book.value = id
    days.value = period
    surface.value = platform
    mode.value = 'read'
    visible.value = true
    void refresh()
  }
  watch([days, surface], refresh, { flush: 'sync' })
  onDeactivated(() => {
    visible.value = false
    clear()
  })
  defineExpose({ open })
</script>
<style scoped>
  @media (max-width: 767px) {
    .book-data :deep(.el-segmented) {
      width: 100%;
      min-width: 0;
    }
    .book-data :deep(.el-segmented__item) {
      min-width: 0;
      min-height: 44px;
      padding: 3px 4px;
    }
    .book-data :deep(.el-segmented__item-label) {
      white-space: normal;
      overflow-wrap: anywhere;
    }
  }
  .book-data {
    min-height: 190px;
    line-height: 1.65;
    overflow-wrap: anywhere;
  }
  .numbers {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(115px, 1fr));
    gap: 10px;
    margin: 12px 0 22px;
  }
  .numbers div {
    padding: 10px 12px;
    background: var(--el-fill-color-light);
    border-radius: 8px;
  }
  dt {
    font-size: 13px;
    color: var(--el-text-color-regular);
  }
  dd {
    font-size: 20px;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
  }
</style>
