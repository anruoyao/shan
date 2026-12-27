<template>
  <div ref="canvas" class="chart" role="img" aria-label="当前区间趋势，逐项数据见下方明细"></div>
  <details>
    <summary>查看{{ days === '1' ? '分时' : '逐日' }}明细</summary>
    <div class="trend-data">
      <table>
        <thead
          ><tr
            ><th>时间</th><th v-for="key in enabled" :key="key">{{ names[key] }}</th></tr
          ></thead
        >
        <tbody
          ><tr v-for="row in points" :key="row.label"
            ><td>{{ row.label }}</td
            ><td v-for="key in enabled" :key="key">{{ row[key] ?? '—' }}</td></tr
          ></tbody
        >
      </table>
    </div>
  </details>
</template>

<script setup lang="ts">
  import { echarts } from '@/plugins/echarts'
  import { useResizeObserver } from '@vueuse/core'
  import { useSettingStore } from '@/store/modules/setting'
  import type { InsightPoint } from '@/api/admin-v2'

  const props = defineProps<{
    points: InsightPoint[]
    days: string
    mode: 'read' | 'publish' | 'traffic'
  }>()
  const names = {
    published: '章节首发',
    active: '活跃主体',
    visits: '访问',
    reads: '有效阅读',
    bookOpens: '作品打开',
    chapterOpens: '章节打开'
  }
  type Metric = keyof typeof names
  const enabled = computed(() =>
    (Object.keys(names) as Metric[]).filter((k) => props.points.some((row) => row[k] !== null))
  )
  const lines: Record<typeof props.mode, Metric[]> = {
    publish: ['published'],
    traffic: ['visits', 'active'],
    read: ['chapterOpens', 'reads', 'bookOpens']
  }
  const canvas = ref<HTMLDivElement>()
  const settings = useSettingStore()
  let chart: ReturnType<typeof echarts.init> | undefined
  const draw = () => {
    const el = canvas.value
    if (!el || !el.clientWidth) return
    chart ??= echarts.init(el)
    const style = getComputedStyle(el)
    const color = style.getPropertyValue('--el-text-color-regular')
    const narrow = el.clientWidth < 440
    const bar = props.mode === 'publish'
    chart.resize()
    chart.setOption(
      {
        animation: false,
        color: [settings.systemThemeColor, settings.isDark ? '#bcabff' : '#8663cc', '#de9036'],
        textStyle: { fontFamily: 'inherit', color },
        grid: { left: 5, top: 12, right: 12, bottom: narrow ? 60 : 42, containLabel: true },
        tooltip: { trigger: 'axis', confine: true, renderMode: 'richText' },
        legend: {
          bottom: 0,
          itemHeight: 8,
          itemWidth: 14,
          itemGap: 12,
          textStyle: { color, fontSize: 12 }
        },
        xAxis: {
          type: 'category',
          data: props.points.map((r) => r.label),
          axisTick: { show: false },
          axisLine: { show: false },
          axisLabel: { color, hideOverlap: true }
        },
        yAxis: {
          type: 'value',
          minInterval: 1,
          splitNumber: 4,
          axisLabel: { color },
          splitLine: {
            lineStyle: { type: 'dashed', color: style.getPropertyValue('--el-border-color-light') }
          }
        },
        series: lines[props.mode].map((key, i) => ({
          name: names[key],
          type: bar ? 'bar' : 'line',
          barMaxWidth: 36,
          symbol: 'circle',
          symbolSize: 6,
          data: props.points.map((row) => row[key]),
          itemStyle: bar ? { borderRadius: [4, 4, 0, 0] } : {},
          lineStyle: { width: 2.5 },
          areaStyle: !i && !bar ? { opacity: 0.07 } : undefined,
          showSymbol: props.points.length <= 7,
          connectNulls: false
        }))
      },
      true
    )
  }
  useResizeObserver(canvas, draw)
  watch(() => [props.points, props.mode, settings.systemThemeColor, settings.isDark], draw, {
    flush: 'post'
  })
  onMounted(draw)
  onActivated(draw)
  onBeforeUnmount(() => chart?.dispose())
</script>

<style scoped>
  .chart {
    height: 254px;
    width: 100%;
    margin-top: 16px;
  }
  summary {
    padding: 12px 0;
    cursor: pointer;
    color: var(--el-text-color-regular);
    font-size: 13px;
  }
  .trend-data {
    overflow: auto;
    max-height: 320px;
  }
  table {
    min-width: 100%;
    white-space: nowrap;
    font-size: 13px;
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  td,
  th {
    padding: 7px;
    border-bottom: 1px solid var(--el-border-color-light);
  }
</style>
