<template>
  <div class="page-wrap shan-admin">
    <ElPageHeader content="操作审计" @back="$router.back()" />
    <p class="mt-2 mb-4 text-gray-500"
      >{{ site ? '全站授权范围' : '本人及获授权作品' }} · 近三个月 · 北京时间 · 只读{{
        superUser ? '' : ' · 已脱敏，仅支持按编号检索对象'
      }}</p
    >
    <ElCard shadow="never">
      <ElButton
        v-if="compact"
        class="mb-3"
        :aria-expanded="expanded"
        @click="expanded = !expanded"
        >{{ expanded ? '收起筛选' : '筛选操作记录' }}</ElButton
      >
      <ElForm v-show="!compact || expanded" :model="filters" label-width="92px" class="filter-grid">
        <ElFormItem label="操作人"
          ><ElInput
            v-model="filters.actor"
            clearable
            maxlength="100"
            :placeholder="superUser ? '姓名或账号编号' : '账号编号'"
        /></ElFormItem>
        <ElFormItem label="当时角色"
          ><ElInput v-model="filters.role" clearable maxlength="64" placeholder="角色码，如 author"
        /></ElFormItem>
        <ElFormItem label="作品"
          ><ElInput
            v-model="filters.book"
            clearable
            maxlength="100"
            :placeholder="superUser ? '作品名或作品编号' : '作品编号'"
        /></ElFormItem>
        <ElFormItem label="章节编号"
          ><ElInput
            v-model="filters.chapter"
            clearable
            maxlength="19"
            inputmode="numeric"
            placeholder="章节编号（精确匹配）"
        /></ElFormItem>
        <ElFormItem label="作者"
          ><ElInput
            v-model="filters.author"
            clearable
            maxlength="100"
            :placeholder="superUser ? '作者名或编号' : '作者编号'"
        /></ElFormItem>
        <ElFormItem label="操作类型"
          ><ElInput
            v-model="filters.action"
            clearable
            maxlength="100"
            placeholder="如 book.updated"
        /></ElFormItem>
        <ElFormItem label="操作来源"
          ><ElSelect v-model="filters.source" clearable
            ><ElOption
              v-for="source in visibleSources"
              :key="source.value"
              :label="source.label"
              :value="source.value" /></ElSelect
        ></ElFormItem>
        <ElFormItem label="处理结果"
          ><ElSelect v-model="filters.result" clearable
            ><ElOption
              v-for="result in results"
              :key="result.value"
              :label="result.label"
              :value="result.value" /></ElSelect
        ></ElFormItem>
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
        <ElFormItem label="请求编号"
          ><ElInput
            v-model="filters.request"
            clearable
            maxlength="32"
            placeholder="完整请求编号"
            @keyup.enter="search"
        /></ElFormItem>
        <ElFormItem v-if="fields" label="操作编号"
          ><ElInput
            v-model="filters.operation"
            clearable
            maxlength="32"
            placeholder="32 位操作编号"
            @keyup.enter="search"
        /></ElFormItem>
        <ElFormItem v-if="superUser" label="对象关键词"
          ><ElInput
            v-model="filters.q"
            clearable
            maxlength="100"
            placeholder="作品、作者或对象名前缀"
            @keyup.enter="search"
        /></ElFormItem>
        <ElFormItem
          ><ElButton type="primary" @click="search">查询</ElButton
          ><ElButton @click="reset">重置</ElButton></ElFormItem
        >
      </ElForm>
      <ElAlert
        v-if="loadError"
        :title="loadError"
        type="error"
        :closable="false"
        show-icon
        class="mb-3"
      />
      <div v-if="compact" class="record-list" v-loading="loading">
        <ElEmpty v-if="!loading && !loadError && !rows.length" description="当前筛选范围没有记录" />
        <article v-for="row in rows" :key="row.event_id" class="record">
          <div class="record-head"
            ><strong>{{ row.description || actionLabel(row.action) }}</strong
            ><ElTag :type="row.result === 'success' ? 'success' : 'warning'">{{
              resultLabel(row.result)
            }}</ElTag></div
          >
          <div>{{ row.actor_label }} · {{ sourceLabel(row.source) }}</div>
          <div>{{ row.book_label || row.author_label || row.object_label || '—' }}</div>
          <div class="record-note">{{ localTime(row.occurred_at) }}</div>
          <details
            ><summary>查看记录</summary>
            <p>对象 {{ row.object_type }} {{ row.object_id }} · 操作人 {{ row.actor_id }}</p
            ><p>角色 {{ row.actor_roles?.join('、') || '—' }}</p> <p>记录 {{ row.event_id }}</p
            ><p>请求 {{ row.request_id }}</p
            ><p>操作 {{ row.action }}</p
            ><p v-if="row.ip_address">来源 {{ row.ip_address }}</p>
            <template v-if="fields"
              ><h4>变更前</h4><pre>{{ pretty(row.before_json) }}</pre
              ><h4>变更后</h4><pre>{{ pretty(row.after_json) }}</pre>
              <pre v-if="Object.keys(row.detail_json || {}).length">{{
                pretty(row.detail_json)
              }}</pre>
            </template>
          </details>
        </article>
      </div>
      <ElTable v-else :data="rows" v-loading="loading" row-key="event_id" stripe>
        <template #empty
          ><ElEmpty v-if="!loading && !loadError" description="当前筛选范围没有记录"
        /></template>
        <ElTableColumn type="expand"
          ><template #default="{ row }"
            ><div class="event-detail">
              <div
                ><b>记录编号</b> {{ row.event_id }}
                <template v-if="row.ip_address"><b>来源地址</b> {{ row.ip_address }}</template>
                <b>请求编号</b> {{ row.request_id }}</div
              >
              <div
                ><b>当时角色</b> {{ row.actor_roles?.join('、') || '—' }} <b>对象</b>
                {{ row.object_type || '—' }} {{ row.object_id || '' }}</div
              >
              <div class="detail-description"
                >{{ row.action }} · {{ row.description || '仅展示操作元数据' }}</div
              >
              <ElRow v-if="fields" :gutter="16"
                ><ElCol :xs="24" :md="12"
                  ><h4>变更前</h4><pre>{{ pretty(row.before_json) }}</pre></ElCol
                ><ElCol :xs="24" :md="12"
                  ><h4>变更后</h4><pre>{{ pretty(row.after_json) }}</pre>
                </ElCol></ElRow
              >
              <details v-if="Object.keys(row.detail_json || {}).length"
                ><summary>其他记录信息</summary><pre>{{ pretty(row.detail_json) }}</pre>
              </details>
            </div></template
          ></ElTableColumn
        >
        <ElTableColumn label="发生时间" min-width="180"
          ><template #default="{ row }">{{ localTime(row.occurred_at) }}</template></ElTableColumn
        >
        <ElTableColumn label="操作人" min-width="160"
          ><template #default="{ row }"
            >{{ row.actor_label }}<small v-if="row.actor_id"> ({{ row.actor_id }})</small></template
          ></ElTableColumn
        >
        <ElTableColumn label="操作内容" min-width="240" show-overflow-tooltip
          ><template #default="{ row }">{{
            row.description || actionLabel(row.action)
          }}</template></ElTableColumn
        >
        <ElTableColumn label="相关对象" min-width="220" show-overflow-tooltip
          ><template #default="{ row }">{{
            row.book_label || row.author_label || row.object_label || '—'
          }}</template></ElTableColumn
        >
        <ElTableColumn label="结果" width="100"
          ><template #default="{ row }"
            ><ElTag
              :type="
                row.result === 'success'
                  ? 'success'
                  : row.result === 'denied' || row.result === 'unknown'
                    ? 'warning'
                    : 'danger'
              "
              >{{ resultLabel(row.result) }}</ElTag
            ></template
          ></ElTableColumn
        >
        <ElTableColumn label="来源" width="120"
          ><template #default="{ row }">{{ sourceLabel(row.source) }}</template></ElTableColumn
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
  import { fetchV2Audit, type V2AuditEvent } from '@/api/admin-v2'
  import { useUserStore } from '@/store/modules/user'
  import { useConsoleLayout } from '../useConsoleLayout'

  defineOptions({ name: 'AdminAudit' })
  const { compact, pager } = useConsoleLayout()
  const expanded = ref(false)
  const userStore = useUserStore()
  const superUser = computed(() => userStore.info.roles?.includes('super_admin'))
  const fields = ref(false),
    site = ref(false)
  const route = useRoute()
  const sources = [
    { value: 'admin_v2', label: '新管理后台' },
    { value: 'legacy_admin', label: '旧管理后台' },
    { value: 'legacy_author', label: '旧站作者端' },
    { value: 'legacy_app', label: 'App 作者端' },
    { value: 'legacy_member_web', label: '旧站会员端' },
    { value: 'legacy_member_app', label: 'App 会员端' },
    { value: 'legacy_payment_provider', label: '支付结算服务' },
    { value: 'system', label: '系统任务' },
    { value: 'channel_api', label: '渠道接口' }
  ]
  const visibleSources = computed(() =>
    sources.filter(
      ({ value }) => value !== 'channel_api' || userStore.info.roles?.includes('super_admin')
    )
  )
  const results = [
    { value: 'success', label: '成功' },
    { value: 'failed', label: '失败' },
    { value: 'denied', label: '拒绝' },
    { value: 'pending', label: '操作登记' },
    { value: 'unknown', label: '待核实' }
  ]
  const loading = ref(false)
  const loadError = ref('')
  const rows = ref<V2AuditEvent[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const emptyFilters = {
    actor: '',
    role: '',
    operation: '',
    request: '',
    book: '',
    chapter: '',
    author: '',
    action: '',
    source: '',
    result: '',
    from: '',
    to: '',
    q: ''
  }
  const filters = reactive({ ...emptyFilters })
  let activeRequest: AbortController | undefined
  const load = async () => {
    activeRequest?.abort()
    const controller = new AbortController()
    activeRequest = controller
    loading.value = true
    loadError.value = ''
    rows.value = []
    try {
      const result = await fetchV2Audit(
        {
          current: current.value,
          size: size.value,
          ...filters,
          from: filters.from ? new Date(filters.from + '+08:00').toISOString() : undefined,
          to: filters.to ? new Date(filters.to + '+08:00').toISOString() : undefined
        },
        controller.signal
      )
      if (controller.signal.aborted) return
      rows.value = result.records
      fields.value = result.fields
      site.value = result.site
      total.value = result.total
    } catch (error) {
      if (controller.signal.aborted) return
      loadError.value = error instanceof Error ? error.message : '审计记录加载失败，请重试。'
    } finally {
      if (activeRequest === controller) loading.value = false
    }
  }
  const search = () => {
    current.value = 1
    void load()
  }
  const reset = () => {
    Object.assign(filters, emptyFilters)
    search()
  }
  const pretty = (value: unknown) => JSON.stringify(value || {}, null, 2)
  const localTime = (value: string) =>
    new Date(value).toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
  const sourceLabel = (value: string) =>
    sources.find((source) => source.value === value)?.label || value || '未知'
  const resultLabel = (value: string) =>
    results.find((result) => result.value === value)?.label || value || '未知'
  const actionLabel = (value: string) => value || '操作记录'
  watch(
    () => route.fullPath,
    () => {
      if (route.path !== '/admin/audit') return
      const { operation, book } = route.query
      if (typeof operation === 'string' && /^[a-f0-9]{32}$/.test(operation))
        Object.assign(filters, emptyFilters, { operation })
      else if (typeof book === 'string' && /^\d+$/.test(book))
        Object.assign(filters, emptyFilters, { book })
      search()
    },
    { immediate: true }
  )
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

  .filter-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    column-gap: 16px;
  }

  .event-detail {
    padding: 8px 24px;
    line-height: 1.8;
    word-break: break-word;
  }

  .detail-description {
    margin: 12px 0;
  }

  .event-detail pre {
    max-height: 320px;
    padding: 12px;
    overflow: auto;
    white-space: pre-wrap;
    background: var(--el-fill-color-light);
    border-radius: 6px;
  }
</style>
