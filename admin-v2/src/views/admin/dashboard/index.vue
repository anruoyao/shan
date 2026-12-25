<template>
  <div class="page-wrap">
    <ElPageHeader content="管理总览" />
    <p class="mt-2 mb-5 text-gray-500">概览仅展示当前账号获准查看的数据范围。</p>
    <ElAlert v-if="loadError" type="error" :title="loadError" :closable="false" class="mb-3">
      <ElButton size="small" @click="load">重试</ElButton>
    </ElAlert>
    <ElRow :gutter="16" v-loading="loading">
      <ElCol :xs="24" :sm="12" :lg="8">
        <ElCard shadow="hover"
          ><div class="label">可查看作者</div
          ><div class="value">{{ data.authors ?? '—' }}</div></ElCard
        >
      </ElCol>
      <ElCol :xs="24" :sm="12" :lg="8">
        <ElCard shadow="hover"
          ><div class="label">可查看作品</div
          ><div class="value">{{ data.books ?? '—' }}</div></ElCard
        >
      </ElCol>
      <ElCol :xs="24" :sm="12" :lg="8">
        <ElCard shadow="hover"
          ><div class="label">今日审计事件</div
          ><div class="value">{{ data.auditsToday ?? '—' }}</div></ElCard
        >
      </ElCol>
    </ElRow>
    <ElAlert
      class="mt-5"
      type="info"
      :closable="false"
      title="操作日志采用追加写入。历史归档只读；当前版本的作者和作品页为只读查询，不会绕过原后台的业务规则。"
    />
  </div>
</template>

<script setup lang="ts">
  import { fetchV2Dashboard } from '@/api/admin-v2'

  defineOptions({ name: 'AdminConsole' })
  const loading = ref(false)
  const loadError = ref('')
  const data = reactive<{
    authors: number | null
    books: number | null
    auditsToday: number | null
  }>({
    authors: null,
    books: null,
    auditsToday: null
  })
  let activeRequest: AbortController | undefined
  let skipInitialActivation = true

  const load = async () => {
    activeRequest?.abort()
    const controller = new AbortController()
    activeRequest = controller
    loading.value = true
    loadError.value = ''
    Object.assign(data, { authors: null, books: null, auditsToday: null })

    try {
      const result = await fetchV2Dashboard(controller.signal)
      if (controller.signal.aborted) return
      Object.assign(data, result)
    } catch (error) {
      if (controller.signal.aborted) return
      loadError.value = error instanceof Error ? error.message : '管理总览加载失败，请重试。'
    } finally {
      if (activeRequest === controller) loading.value = false
    }
  }
  const abortActiveRequest = () => {
    activeRequest?.abort()
    activeRequest = undefined
    loading.value = false
  }

  onMounted(() => void load())
  onActivated(() => {
    if (skipInitialActivation) {
      skipInitialActivation = false
      return
    }
    if (!activeRequest) void load()
  })
  onDeactivated(abortActiveRequest)
  onBeforeUnmount(abortActiveRequest)
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .label {
    font-size: 14px;
    color: var(--el-text-color-secondary);
  }

  .value {
    margin-top: 14px;
    font-size: 30px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
</style>
