<template>
  <div class="page-wrap">
    <ElPageHeader content="管理总览" />
    <p class="mt-2 mb-5 text-gray-500">概览仅展示当前账号获准查看的数据范围。</p>
    <ElRow :gutter="16" v-loading="loading">
      <ElCol :xs="24" :sm="12" :lg="8">
        <ElCard shadow="hover"><div class="label">可查看作者</div><div class="value">{{ data.authors ?? '—' }}</div></ElCard>
      </ElCol>
      <ElCol :xs="24" :sm="12" :lg="8">
        <ElCard shadow="hover"><div class="label">可查看作品</div><div class="value">{{ data.books ?? '—' }}</div></ElCard>
      </ElCol>
      <ElCol :xs="24" :sm="12" :lg="8">
        <ElCard shadow="hover"><div class="label">今日审计事件</div><div class="value">{{ data.auditsToday ?? '—' }}</div></ElCard>
      </ElCol>
    </ElRow>
    <ElAlert class="mt-5" type="info" :closable="false" title="操作日志采用追加写入。历史归档只读；当前版本的作者和作品页为只读查询，不会绕过原后台的业务规则。" />
  </div>
</template>

<script setup lang="ts">
  import { fetchV2Dashboard } from '@/api/admin-v2'

  defineOptions({ name: 'AdminConsole' })
  const loading = ref(false)
  const data = reactive<{ authors: number | null; books: number | null; auditsToday: number | null }>({
    authors: null,
    books: null,
    auditsToday: null
  })
  onMounted(async () => {
    loading.value = true
    try {
      Object.assign(data, await fetchV2Dashboard())
    } finally {
      loading.value = false
    }
  })
</script>

<style scoped>
  .page-wrap { padding: 4px; }
  .label { color: var(--el-text-color-secondary); font-size: 14px; }
  .value { margin-top: 14px; color: var(--el-text-color-primary); font-size: 30px; font-weight: 600; }
</style>
