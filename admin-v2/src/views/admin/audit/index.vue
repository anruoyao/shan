<template>
  <div class="page-wrap">
    <ElPageHeader content="全站操作审计" />
    <p class="mt-2 mb-4 text-gray-500">按人员、作品、作者、操作和时间查询。此页面只读，日志没有删除入口。</p>
    <ElCard shadow="never">
      <ElForm :model="filters" label-width="92px" class="filter-grid">
        <ElFormItem label="操作人"><ElInput v-model="filters.actor" clearable placeholder="姓名或账号编号" /></ElFormItem>
        <ElFormItem label="作品"><ElInput v-model="filters.book" clearable placeholder="作品名或作品编号" /></ElFormItem>
        <ElFormItem label="作者"><ElInput v-model="filters.author" clearable placeholder="作者名或编号" /></ElFormItem>
        <ElFormItem label="操作类型"><ElInput v-model="filters.action" clearable placeholder="如 book.updated" /></ElFormItem>
        <ElFormItem label="操作来源"><ElSelect v-model="filters.source" clearable><ElOption label="新管理后台" value="admin_v2" /><ElOption label="旧管理后台" value="legacy_admin" /><ElOption label="作者端" value="author_portal" /><ElOption label="移动接口" value="app_api" /></ElSelect></ElFormItem>
        <ElFormItem label="处理结果"><ElSelect v-model="filters.result" clearable><ElOption label="成功" value="success" /><ElOption label="失败/拒绝" value="denied" /></ElSelect></ElFormItem>
        <ElFormItem label="开始时间"><ElDatePicker v-model="filters.from" type="datetime" value-format="YYYY-MM-DDTHH:mm:ss" placeholder="最近三个月" /></ElFormItem>
        <ElFormItem label="结束时间"><ElDatePicker v-model="filters.to" type="datetime" value-format="YYYY-MM-DDTHH:mm:ss" placeholder="现在" /></ElFormItem>
        <ElFormItem label="对象关键词"><ElInput v-model="filters.q" clearable placeholder="作品、作者或对象名" @keyup.enter="search" /></ElFormItem>
        <ElFormItem><ElButton type="primary" @click="search">查询</ElButton><ElButton @click="reset">重置</ElButton></ElFormItem>
      </ElForm>
      <ElTable :data="rows" v-loading="loading" row-key="event_id" stripe>
        <ElTableColumn type="expand"><template #default="{ row }"><div class="event-detail">
          <div><b>记录编号：</b>{{ row.event_id }}　<b>来源地址：</b>{{ row.ip_address || '未知' }}　<b>请求编号：</b>{{ row.request_id }}</div>
          <div class="detail-description">{{ row.description || '无补充说明' }}</div>
          <ElRow :gutter="16"><ElCol :xs="24" :md="12"><h4>变更前</h4><pre>{{ pretty(row.before_json) }}</pre></ElCol><ElCol :xs="24" :md="12"><h4>变更后</h4><pre>{{ pretty(row.after_json) }}</pre></ElCol></ElRow>
          <details v-if="Object.keys(row.detail_json || {}).length"><summary>其他记录信息</summary><pre>{{ pretty(row.detail_json) }}</pre></details>
        </div></template></ElTableColumn>
        <ElTableColumn label="发生时间" min-width="180"><template #default="{ row }">{{ localTime(row.occurred_at) }}</template></ElTableColumn>
        <ElTableColumn label="操作人" min-width="160"><template #default="{ row }">{{ row.actor_label }}<small v-if="row.actor_id"> ({{ row.actor_id }})</small></template></ElTableColumn>
        <ElTableColumn label="操作内容" min-width="240" show-overflow-tooltip><template #default="{ row }">{{ row.description || actionLabel(row.action) }}</template></ElTableColumn>
        <ElTableColumn label="相关对象" min-width="220" show-overflow-tooltip><template #default="{ row }">{{ row.book_label || row.author_label || row.object_label || '—' }}</template></ElTableColumn>
        <ElTableColumn label="结果" width="100"><template #default="{ row }"><ElTag :type="row.result === 'success' ? 'success' : 'danger'">{{ row.result === 'success' ? '成功' : '未成功' }}</ElTag></template></ElTableColumn>
        <ElTableColumn label="来源" width="120"><template #default="{ row }">{{ sourceLabel(row.source) }}</template></ElTableColumn>
      </ElTable>
      <div class="mt-4 flex justify-end"><ElPagination v-model:current-page="current" v-model:page-size="size" :total="total" :page-sizes="[10, 20, 50, 100]" layout="total, sizes, prev, pager, next" @current-change="load" @size-change="search" /></div>
    </ElCard>
  </div>
</template>

<script setup lang="ts">
  import { fetchV2Audit, type V2AuditEvent } from '@/api/admin-v2'
  defineOptions({ name: 'AdminAudit' })
  const loading = ref(false)
  const rows = ref<V2AuditEvent[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const filters = reactive({ actor: '', book: '', author: '', action: '', source: '', result: '', from: '', to: '', q: '' })
  const load = async () => {
    loading.value = true
    try {
      const result = await fetchV2Audit({ current: current.value, size: size.value, ...filters, from: filters.from ? new Date(filters.from).toISOString() : undefined, to: filters.to ? new Date(filters.to).toISOString() : undefined })
      rows.value = result.records
      total.value = result.total
    } finally { loading.value = false }
  }
  const search = () => { current.value = 1; void load() }
  const reset = () => { Object.assign(filters, { actor: '', book: '', author: '', action: '', source: '', result: '', from: '', to: '', q: '' }); search() }
  const pretty = (value: unknown) => JSON.stringify(value || {}, null, 2)
  const localTime = (value: string) => new Date(value).toLocaleString('zh-CN', { hour12: false })
  const sourceLabel = (value: string) => ({ admin_v2: '新管理后台', legacy_admin: '旧管理后台', author_portal: '作者端', app_api: '移动接口', system: '系统' })[value] || value || '未知'
  const actionLabel = (value: string) => value || '操作记录'
  onMounted(load)
</script>

<style scoped>
  .page-wrap { padding: 4px; }
  .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); column-gap: 16px; }
  .event-detail { padding: 8px 24px; line-height: 1.8; word-break: break-word; }
  .detail-description { margin: 12px 0; }
  .event-detail pre { max-height: 320px; overflow: auto; padding: 12px; border-radius: 6px; background: var(--el-fill-color-light); white-space: pre-wrap; }
</style>
