<template>
  <ElDrawer
    v-model="visible"
    :size="compact ? '100%' : '620px'"
    title="授权提交记录"
    @closed="emit('closed')"
  >
    <section class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" type="error" :closable="false" :title="failure" />
      <template v-if="result">
        <h2 class="record-title">{{ result.title }}</h2>
        <p class="record-note">仅显示已核准的非个人字段，每个值最多 300 字。查看操作计入审计。</p>
        <ElEmpty v-if="!result.records.length" description="暂无记录" />
        <article v-for="entry in result.records" :key="entry.id" class="record">
          <p class="record-note">#{{ entry.id }} · {{ entry.create_time }}</p>
          <p v-for="(label, key) in result.labels" :key="key"
            >{{ label }}：{{ entry[key] || '—' }}</p
          >
        </article>
        <div class="record-actions">
          <ElButton :disabled="result.current <= 1" @click="go(result.current - 1)"
            >上一页</ElButton
          >
          <span>{{ result.current }}</span>
          <ElButton :disabled="!result.more" @click="go(result.current + 1)">下一页</ElButton>
        </div>
      </template>
    </section>
  </ElDrawer>
</template>
<script setup lang="ts">
  import { useConsoleQuery } from '@/api/console'
  import { useConsoleLayout } from '../useConsoleLayout'
  const props = defineProps<{ id: number }>()
  const emit = defineEmits<{ closed: [] }>()
  const { compact } = useConsoleLayout(),
    visible = ref(true)
  const { load, loading, result, failure, clear } = useConsoleQuery<{
    title: string
    current: number
    more: boolean
    labels: Record<string, string>
    records: Record<string, string>[]
  }>()
  const go = (current: number) => load(`/submissions/${props.id}`, { current })
  onMounted(() => go(1))
  onDeactivated(() => {
    clear()
    emit('closed')
  })
</script>
