<template>
  <div class="page-wrap shan-admin">
    <ElPageHeader content="审计归档状态" @back="$router.back()" />
    <p class="intro">按归档区间倒序展示最近 100 份记录，展开可查看文件 SHA-256。</p>

    <ElCard shadow="never">
      <template #header>
        <div class="archive-toolbar">
          <div class="toolbar-copy">
            <div class="toolbar-title">归档目录</div>
            <div class="toolbar-note">归档区间和生成时间均按北京时间显示</div>
          </div>
          <div class="toolbar-actions">
            <ElButton type="primary" :loading="loading" @click="load">刷新</ElButton>
          </div>
        </div>
      </template>

      <div v-if="loadError" class="load-error">
        <ElAlert :title="loadError" type="error" :closable="false" show-icon />
        <ElButton type="primary" plain @click="load">重试</ElButton>
      </div>

      <div v-if="compact" class="record-list" v-loading="loading">
        <ElEmpty v-if="!archives.length" :description="emptyDescription" />
        <article v-for="row in archives" :key="row.id" class="record">
          <strong>归档 {{ row.event_count.toLocaleString('zh-CN') }} 条</strong>
          <div>{{ shanghaiTime(row.period_start) }} 至 {{ shanghaiTime(row.period_end) }}</div>
          <div class="record-note">生成于 {{ shanghaiTime(row.created_at) }}</div>
          <details
            ><summary>文件与校验值</summary><p>{{ row.file_name }}</p
            ><code>SHA-256：{{ row.sha256 || '—' }}</code></details
          >
        </article>
      </div>
      <ElTable v-else :data="archives" v-loading="loading" row-key="id" stripe>
        <template #empty>
          <ElEmpty :description="emptyDescription" />
        </template>
        <ElTableColumn type="expand">
          <template #default="{ row }">
            <div class="archive-detail">
              <div class="detail-label">SHA-256</div>
              <code class="sha-value">{{ row.sha256 || '—' }}</code>
              <ElAlert
                type="info"
                :closable="false"
                title="归档完整性在下载时由服务端校验"
                description="目录展示生成时登记的 SHA-256，下载时服务端会重新校验文件与内部事件链。"
              />
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="归档区间（北京时间）" min-width="330">
          <template #default="{ row }">
            <span class="time-range">
              {{ shanghaiTime(row.period_start) }}<span aria-hidden="true"> — </span
              >{{ shanghaiTime(row.period_end) }}
            </span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="事件数" width="120" align="right">
          <template #default="{ row }">{{ row.event_count.toLocaleString('zh-CN') }}</template>
        </ElTableColumn>
        <ElTableColumn label="生成时间（北京时间）" min-width="190">
          <template #default="{ row }">{{ shanghaiTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="文件名" min-width="220" show-overflow-tooltip prop="file_name" />
      </ElTable>
    </ElCard>
  </div>
</template>

<script setup lang="ts">
  import { fetchV2Archives, type V2AuditArchive } from '@/api/admin-v2'
  import { useConsoleLayout } from '../useConsoleLayout'

  defineOptions({ name: 'AdminArchives' })
  const { compact } = useConsoleLayout()

  const loading = ref(false)
  const loadError = ref('')
  const archives = ref<V2AuditArchive[]>([])
  const emptyDescription = computed(() =>
    loading.value ? '正在加载归档…' : loadError.value ? '归档列表加载失败' : '暂无审计归档记录'
  )

  let activeRequest: AbortController | undefined
  let skipInitialActivation = true

  const load = async () => {
    activeRequest?.abort()
    const controller = new AbortController()
    activeRequest = controller
    loading.value = true
    loadError.value = ''
    archives.value = []

    try {
      const result = await fetchV2Archives(controller.signal)
      if (controller.signal.aborted) return
      archives.value = result
    } catch (error) {
      if (controller.signal.aborted) return
      loadError.value = error instanceof Error ? error.message : '审计归档加载失败，请重试。'
    } finally {
      if (activeRequest === controller) loading.value = false
    }
  }

  const abortActiveRequest = () => {
    activeRequest?.abort()
    activeRequest = undefined
    loading.value = false
  }

  const shanghaiTime = (value: string) => {
    const date = new Date(value)
    if (!Number.isFinite(date.getTime())) return '时间格式无效'
    return date.toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
  }

  onMounted(() => void load())
  onActivated(() => {
    if (skipInitialActivation) {
      skipInitialActivation = false
      return
    }
    void load()
  })
  onDeactivated(abortActiveRequest)
  onBeforeUnmount(abortActiveRequest)
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .intro {
    margin: 8px 0 16px;
    line-height: 1.7;
    color: var(--el-text-color-secondary);
  }

  .archive-toolbar {
    display: flex;
    gap: 16px;
    align-items: center;
    justify-content: space-between;
  }

  .toolbar-copy {
    min-width: 0;
  }

  .toolbar-title {
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  .toolbar-note {
    margin-top: 4px;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  .toolbar-actions {
    display: flex;
    flex: 0 0 auto;
    gap: 8px;
  }

  .load-error {
    display: flex;
    gap: 12px;
    align-items: center;
    margin-bottom: 16px;
  }

  .load-error .el-alert {
    flex: 1;
    min-width: 0;
  }

  .time-range {
    white-space: nowrap;
  }

  .archive-detail {
    display: grid;
    gap: 8px;
    padding: 8px 24px;
  }

  .detail-label {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-secondary);
  }

  .sha-value {
    display: block;
    padding: 10px 12px;
    line-height: 1.6;
    color: var(--el-text-color-primary);
    overflow-wrap: anywhere;
    background: var(--el-fill-color-light);
    border-radius: 6px;
  }

  @media (width <= 640px) {
    .archive-toolbar,
    .load-error {
      flex-direction: column;
      align-items: stretch;
    }

    .toolbar-actions {
      align-self: flex-start;
    }

    .time-range {
      white-space: normal;
    }
  }
</style>
