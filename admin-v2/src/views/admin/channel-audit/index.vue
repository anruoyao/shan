<template>
  <div class="page-wrap shan-admin">
    <ElPageHeader content="渠道接口审计" @back="$router.back()" />
    <p class="intro"
      >展示十二个合作方接口的来源
      IP、响应状态和原因、返回对象编号及摘要哈希。可查询最近三个月的在线记录。</p
    >
    <ElAlert v-if="loadError" type="error" :closable="false" :title="loadError" class="mb-4" />
    <ElRow :gutter="8" class="summary-row">
      <ElCol :xs="24" :sm="8"
        ><ElCard shadow="never"
          ><div class="metric-label">请求总数</div
          ><div class="metric-value">{{ loading || loadError ? '—' : summary.total }}</div></ElCard
        ></ElCol
      >
      <ElCol :xs="24" :sm="8"
        ><ElCard shadow="never"
          ><div class="metric-label">成功/空结果</div
          ><div class="metric-value success">{{
            loading || loadError ? '—' : summary.success
          }}</div></ElCard
        ></ElCol
      >
      <ElCol :xs="24" :sm="8"
        ><ElCard shadow="never"
          ><div class="metric-label">失败或格式未识别</div
          ><div class="metric-value danger">{{
            loading || loadError ? '—' : summary.failed
          }}</div></ElCard
        ></ElCol
      >
    </ElRow>
    <ElCard shadow="never" class="chart-card">
      <template #header><span>按日请求量（UTC 日期）</span></template>
      <div v-if="summary.daily.length" class="daily-chart" aria-label="按日请求量图表">
        <div
          v-for="item in summary.daily"
          :key="item.day"
          class="bar-wrap"
          :title="`${item.day}: ${item.count}`"
        >
          <div
            class="bar"
            :style="{ height: `${Math.max(6, (item.count / dailyMax) * 100)}%` }"
          ></div>
          <small>{{ item.day.slice(5) }}</small>
        </div>
      </div>
      <ElEmpty
        v-else
        :description="
          loading ? '正在加载' : loadError ? '统计加载失败' : '当前筛选范围暂无渠道审计记录'
        "
      />
    </ElCard>
    <ElCard shadow="never">
      <ElButton
        v-if="compact"
        class="mb-3"
        :aria-expanded="expanded"
        @click="expanded = !expanded"
        >{{ expanded ? '收起筛选' : '筛选请求' }}</ElButton
      >
      <ElForm v-show="!compact || expanded" :model="filters" label-width="86px" class="filter-grid">
        <ElFormItem label="接口"
          ><ElSelect v-model="filters.endpoint" clearable placeholder="全部已接入接口"
            ><ElOption
              v-for="endpoint in endpoints"
              :key="endpoint"
              :label="endpoint"
              :value="endpoint" /></ElSelect
        ></ElFormItem>
        <ElFormItem label="渠道编号"
          ><ElInput v-model="filters.channel" clearable maxlength="3" placeholder="如 1"
        /></ElFormItem>
        <ElFormItem label="来源 IP"
          ><ElInput v-model="filters.ip" clearable maxlength="45" placeholder="完整 IPv4 或 IPv6"
        /></ElFormItem>
        <ElFormItem label="作品编号"
          ><ElInput v-model="filters.book" clearable maxlength="19" placeholder="已记录的作品编号"
        /></ElFormItem>
        <ElFormItem label="结果"
          ><ElSelect v-model="filters.result" clearable
            ><ElOption label="成功/空结果" value="success" /><ElOption
              label="失败/格式未识别"
              value="failed" /></ElSelect
        ></ElFormItem>
        <ElFormItem label="响应类型"
          ><ElSelect v-model="filters.kind" clearable
            ><ElOption label="成功" value="success" /><ElOption
              label="空结果"
              value="empty" /><ElOption label="错误" value="error" /><ElOption
              label="格式未识别"
              value="non_json" /><ElOption label="未知" value="unknown" /></ElSelect
        ></ElFormItem>
        <ElFormItem label="关键词"
          ><ElInput
            v-model="filters.q"
            clearable
            placeholder="接口名、渠道编号或 IP 前缀"
            @keyup.enter="search"
        /></ElFormItem>
        <ElFormItem label="开始时间"
          ><ElDatePicker
            v-model="filters.from"
            type="datetime"
            value-format="YYYY-MM-DDTHH:mm:ss"
            placeholder="最近三个月"
        /></ElFormItem>
        <ElFormItem label="结束时间"
          ><ElDatePicker
            v-model="filters.to"
            type="datetime"
            value-format="YYYY-MM-DDTHH:mm:ss"
            placeholder="现在"
        /></ElFormItem>
        <ElFormItem
          ><ElButton type="primary" @click="search">查询</ElButton
          ><ElButton @click="reset">重置</ElButton></ElFormItem
        >
      </ElForm>
      <div v-if="compact" class="record-list" v-loading="loading">
        <ElEmpty v-if="!loading && !loadError && !rows.length" description="没有匹配的请求" />
        <article v-for="row in rows" :key="row.event_id" class="record">
          <div class="record-head"
            ><strong>{{ row.endpoint }}</strong
            ><ElTag :type="row.result === 'success' ? 'success' : 'danger'">{{
              kindLabel(row.response_kind)
            }}</ElTag></div
          >
          <div
            >渠道 {{ row.channel_id || '未知' }} ·
            {{ row.channel_verified ? '已鉴权' : '未验证' }} · {{ row.item_count ?? '—' }} 条</div
          >
          <div>响应原因：{{ reasonLabel(row.reason) }}</div>
          <div class="record-note">{{ localTime(row.occurred_at) }} · {{ row.duration_ms }} ms</div>
          <details
            ><summary>响应详情</summary>
            <p
              >来源 {{ row.ip_address }} · HTTP / 业务码 {{ row.http_status || '—' }} /
              {{ row.app_code || '—' }}</p
            >
            <p>作品 {{ row.book_id || '—' }} · 对象 {{ row.item_ids?.join('、') || '—' }}</p>
            <p>{{ row.content_type }} · {{ row.bytes }} 字节 · {{ row.response_shape }}</p>
            <p>请求 {{ row.request_id }}</p
            ><p>{{ row.digest_algorithm }}：{{ row.digest }}</p>
          </details>
        </article>
      </div>
      <ElTable v-else :data="rows" v-loading="loading" row-key="event_id" stripe>
        <ElTableColumn type="expand"
          ><template #default="{ row }"
            ><div class="event-detail"
              ><div
                ><b>请求编号</b> {{ row.request_id }} <b>摘要哈希</b> {{ row.digest }} ({{
                  row.digest_algorithm
                }})</div
              ><div
                ><b>Content-Type</b> {{ row.content_type || '未知' }} <b>响应形态</b>
                {{ row.response_shape }} <b>耗时</b> {{ row.duration_ms }} ms</div
              ><div
                ><b>作品编号</b> {{ row.book_id || '—' }} <b>返回对象数</b>
                {{ row.item_count ?? '未知' }} <b>对象编号（最多 50 个）</b>
                {{ row.item_ids?.join('、') || '—' }}</div
              ></div
            ></template
          ></ElTableColumn
        >
        <ElTableColumn label="发生时间（北京时间）" min-width="190"
          ><template #default="{ row }">{{ localTime(row.occurred_at) }}</template></ElTableColumn
        >
        <ElTableColumn label="来源 IP" min-width="130" prop="ip_address" />
        <ElTableColumn label="渠道" width="130">
          <template #default="{ row }">
            {{ row.channel_id || '未知' }}
            <ElTag
              v-if="row.channel_id"
              size="small"
              :type="row.channel_verified ? 'success' : 'warning'"
            >
              {{ row.channel_verified ? '已鉴权' : '未验证' }}
            </ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="接口" min-width="190" show-overflow-tooltip prop="endpoint" />
        <ElTableColumn label="返回对象数" width="110"
          ><template #default="{ row }">{{ row.item_count ?? '—' }}</template></ElTableColumn
        >
        <ElTableColumn label="HTTP/业务码" width="120"
          ><template #default="{ row }"
            >{{ row.http_status || '—' }} / {{ row.app_code || '—' }}</template
          ></ElTableColumn
        >
        <ElTableColumn label="响应类型" width="120"
          ><template #default="{ row }"
            ><ElTag :type="row.result === 'success' ? 'success' : 'danger'">{{
              kindLabel(row.response_kind)
            }}</ElTag></template
          ></ElTableColumn
        >
        <ElTableColumn label="响应原因" min-width="145"
          ><template #default="{ row }">{{ reasonLabel(row.reason) }}</template></ElTableColumn
        >
        <ElTableColumn label="字节数" width="100"
          ><template #default="{ row }">{{ row.bytes.toLocaleString() }}</template></ElTableColumn
        >
      </ElTable>
      <div v-if="!loadError" class="mt-4 flex justify-end"
        ><ElPagination
          v-model:current-page="current"
          v-model:page-size="size"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          :layout="pager"
          @current-change="load"
          @size-change="search"
          ><span>{{ current }} / {{ Math.max(1, Math.ceil(total / size)) }}</span></ElPagination
        ></div
      >
    </ElCard>
  </div>
</template>

<script setup lang="ts">
  import {
    fetchV2ChannelAudit,
    type V2ChannelAuditEvent,
    type V2ChannelAuditReason,
    type V2ChannelAuditSummary
  } from '@/api/admin-v2'
  import { useConsoleLayout } from '../useConsoleLayout'

  defineOptions({ name: 'AdminChannelAudit' })
  const { compact, pager } = useConsoleLayout()
  const expanded = ref(false)
  const endpoints = [
    'api/list.php',
    'api/book.php',
    'api/chapter.php',
    'api/article.php',
    'api/hy/getBookList.php',
    'api/hy/getBookInfo.php',
    'api/hy/getChapterList.php',
    'api/hy/getChapterInfo.php',
    'api/zy/books',
    'api/zy/books/:id',
    'api/zy/books/:book_id/chapters',
    'api/zy/books/:book_id/chapters/:chapter_id'
  ]
  const reasonLabels: Record<V2ChannelAuditReason, string> = {
    book_unavailable: '作品不可用',
    chapter_unavailable: '章节不可用',
    authentication_failed: '认证失败',
    invalid_request: '请求参数无效',
    empty_catalog: '书单为空',
    empty_chapters: '章节列表为空',
    not_configured: '渠道未配置',
    internal_error: '内部错误',
    method_not_allowed: '请求方法不支持'
  }
  const reasonLabel = (value?: V2ChannelAuditReason | '') => (value && reasonLabels[value]) || '—'
  const loading = ref(false)
  const loadError = ref('')
  const rows = ref<V2ChannelAuditEvent[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const summary = ref<V2ChannelAuditSummary>({ total: 0, success: 0, failed: 0, daily: [] })
  const filters = reactive({
    endpoint: '',
    channel: '',
    ip: '',
    book: '',
    result: '',
    kind: '',
    q: '',
    from: '',
    to: ''
  })
  const dailyMax = computed(() => Math.max(1, ...summary.value.daily.map((item) => item.count)))
  let activeRequest: AbortController | undefined
  const load = async () => {
    activeRequest?.abort()
    const controller = new AbortController()
    activeRequest = controller
    loading.value = true
    loadError.value = ''
    rows.value = []
    summary.value = { total: 0, success: 0, failed: 0, daily: [] }
    try {
      const result = await fetchV2ChannelAudit(
        {
          current: current.value,
          size: size.value,
          ...filters,
          from: filters.from ? new Date(filters.from).toISOString() : undefined,
          to: filters.to ? new Date(filters.to).toISOString() : undefined
        },
        controller.signal
      )
      if (controller.signal.aborted) return
      rows.value = result.records
      total.value = result.total
      summary.value = result.summary
    } catch (error) {
      if (controller.signal.aborted) return
      loadError.value = error instanceof Error ? error.message : '渠道审计加载失败，请重试。'
    } finally {
      if (activeRequest === controller) loading.value = false
    }
  }
  const search = () => {
    current.value = 1
    void load()
  }
  const reset = () => {
    Object.assign(filters, {
      endpoint: '',
      channel: '',
      ip: '',
      book: '',
      result: '',
      kind: '',
      q: '',
      from: '',
      to: ''
    })
    search()
  }
  const localTime = (value: string) =>
    new Date(value).toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
  const kindLabel = (value: string) =>
    ({ success: '成功', empty: '空结果', error: '错误', non_json: '格式未识别', unknown: '未知' })[
      value
    ] ||
    value ||
    '未知'
  onMounted(load)
  onActivated(() => {
    if (!activeRequest) void load()
  })
  onDeactivated(() => {
    activeRequest?.abort()
    activeRequest = undefined
    loading.value = false
  })
  onBeforeUnmount(() => activeRequest?.abort())
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .intro {
    margin: 8px 0 16px;
    color: var(--el-text-color-secondary);
  }

  .summary-row {
    margin-bottom: 16px;
  }

  .metric-label {
    color: var(--el-text-color-secondary);
  }

  .metric-value {
    margin-top: 8px;
    font-size: 28px;
    font-weight: 700;
  }

  .metric-value.success {
    color: var(--el-color-success);
  }

  .metric-value.danger {
    color: var(--el-color-danger);
  }

  .chart-card {
    margin-bottom: 16px;
  }

  .daily-chart {
    display: flex;
    gap: 8px;
    align-items: flex-end;
    min-height: 150px;
    padding: 12px 4px 0;
    overflow-x: auto;
  }

  .bar-wrap {
    display: flex;
    flex: 0 0 32px;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    height: 130px;
    color: var(--el-text-color-secondary);
  }

  .bar {
    width: 18px;
    min-height: 6px;
    background: var(--el-color-primary);
    border-radius: 4px 4px 0 0;
  }

  .bar-wrap small {
    margin-top: 6px;
    font-size: 10px;
    white-space: nowrap;
  }

  .filter-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    column-gap: 16px;
  }

  .event-detail {
    padding: 8px 24px;
    line-height: 1.8;
    word-break: break-word;
  }
</style>
