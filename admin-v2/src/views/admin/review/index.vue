<template>
  <main class="shan-admin">
    <header class="page-line">
      <h1>审稿工作台</h1>
      <ElRadioGroup v-model="kind" @change="switchKind">
        <ElRadioButton v-if="permits('chapters.read')" value="chapter">章节</ElRadioButton>
        <ElRadioButton value="book">作品</ElRadioButton>
      </ElRadioGroup>
    </header>
    <ElCard shadow="never">
      <form class="filter-bar" @submit.prevent="search">
        <ElInput
          v-model.trim="keyword"
          maxlength="100"
          clearable
          placeholder="标题或署名前缀、编号"
          @clear="search"
        />
        <ElSelect v-model="status" aria-label="审核状态" @change="search">
          <ElOption v-for="n in availableStates" :key="n" :label="states[n]" :value="n" />
        </ElSelect>
        <ElButton type="primary" native-type="submit">查询</ElButton>
      </form>
      <ElAlert v-if="failure" :title="failure" type="error" :closable="false" />
      <div v-if="batchAllowed && result?.records.length" class="record-actions mb-3">
        <ElCheckbox
          :model-value="selected.length === result.records.length"
          :indeterminate="selected.length > 0 && selected.length < result.records.length"
          @change="selectPage"
          >仅选本页</ElCheckbox
        >
        <ElButton :disabled="!selected.length" plain @click="preview"
          >批量处理（{{ selected.length }}）</ElButton
        >
      </div>
      <div v-loading="loading" class="record-list">
        <ElEmpty
          v-if="result && !result.total"
          :description="`没有${states[status]}的${kind === 'chapter' ? '章节' : '作品'}`"
        />
        <article v-for="row in result?.records" :key="row.xid || row.id" class="record queue-line">
          <div
            ><div class="record-actions">
              <ElCheckbox
                v-if="batchAllowed"
                :model-value="selected.includes(row.xid || row.id)"
                @change="toggle(row.xid || row.id, $event)"
                :aria-label="`选择${row.xtitle || row.title}`"
              />
              <h2 class="record-title">{{ row.xtitle || row.title }}</h2></div
            >
            <span class="record-note"
              >{{ row.xtitle ? `《${row.title}》 · ` : '' }}{{ row.author || '未署名' }} · #{{
                row.xid || row.id
              }}</span
            ></div
          >
          <div class="record-note">{{
            row.removed_at
              ? '回收于 ' + row.removed_at
              : row.scheduled
                ? '预约 ' + row.scheduled
                : row.updated_at
                  ? '更新 ' + row.updated_at
                  : '未记录更新时间'
          }}</div>
          <div class="record-actions"
            ><ElButton
              v-if="!row.xid || permits('chapters.read.body')"
              plain
              type="primary"
              @click="editor?.open(row.id, row.xid)"
              >{{ row.xid ? '审阅正文' : '查看作品' }}</ElButton
            ><span v-else class="record-note">仅目录权限</span></div
          >
        </article>
      </div>
      <ElPagination
        v-if="result?.total"
        class="mt-4"
        v-model:current-page="page"
        :total="result.total"
        :page-size="20"
        :layout="compact ? 'total,prev,slot,next' : 'total,prev,pager,next'"
        @current-change="refresh"
        ><span>{{ page }}</span></ElPagination
      >
    </ElCard>
    <EditorDrawer ref="editor" @saved="refresh" />
    <BatchDrawer ref="batch" @changed="refresh" />
  </main>
</template>
<script setup lang="ts">
  import { permits, useConsoleQuery } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  import EditorDrawer from './EditorDrawer.vue'
  import BatchDrawer from './BatchDrawer.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  defineOptions({ name: 'AdminReview' })
  const { compact } = useConsoleLayout()
  const editor = ref<InstanceType<typeof EditorDrawer>>()
  const states = ['未公开', '已公开', '待审核', '已审待发布', '预约未完成', '回收站']
  const kind = ref(permits('chapters.read') ? 'chapter' : 'book'),
    keyword = ref(''),
    status = ref(2),
    page = ref(1)
  type ReviewItem = {
    id: number
    title: string
    author: string
    xid?: number
    xtitle?: string
    updated_at?: string
    scheduled?: string
    removed_at?: string
  }
  const { result, loading, failure, load } = useConsoleQuery<
    V2Page<ReviewItem> & { binEnabled: boolean }
  >()
  const availableStates = computed(() => [
    ...(kind.value === 'chapter' ? [2, 3, 1, 0, 4] : [2, 1, 0]),
    ...(result.value?.binEnabled && permits(`${kind.value}s.retire`) ? [5] : [])
  ])
  const batch = ref<InstanceType<typeof BatchDrawer>>()
  const selected = ref<number[]>([])
  const batchAllowed = computed(
    () =>
      status.value !== 5 &&
      (kind.value === 'chapter'
        ? permits('chapters.read.body') && permits('chapters.review')
        : permits('books.review') || permits('books.display.manage'))
  )
  function selectPage(yes: unknown) {
    selected.value = yes ? (result.value?.records.map((r) => r.xid || r.id) ?? []) : []
  }
  function toggle(id: number, checked: unknown) {
    selected.value = checked ? [...selected.value, id] : selected.value.filter((n) => n !== id)
  }
  function preview() {
    const targets = result.value?.records.filter((r) => selected.value.includes(r.xid || r.id))
    if (targets?.length) batch.value?.open(targets, status.value)
  }
  function refresh() {
    selected.value = []
    void load('/review', {
      kind: kind.value,
      keyword: keyword.value,
      status: status.value,
      current: page.value
    })
  }
  function search() {
    page.value = 1
    refresh()
  }
  function switchKind() {
    status.value = 2
    search()
  }
  onMounted(refresh)
  onActivated(() => {
    if (!loading.value) refresh()
  })
</script>
<style scoped>
  @media (width>=900px) {
    .queue-line {
      grid-template-columns: minmax(0, 1fr) 200px 110px;
      align-items: center;
    }
  }
</style>
