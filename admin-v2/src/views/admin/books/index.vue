<template>
  <div class="page-wrap">
    <ElPageHeader content="作品管理" />
    <p class="mt-2 mb-4 text-gray-500">查看权限范围内的作品信息和章节目录。</p>
    <ElCard shadow="never">
      <ElForm inline @submit.prevent="search">
        <ElFormItem label="关键词"
          ><ElInput v-model="keyword" clearable placeholder="书名或作者" @keyup.enter="search"
        /></ElFormItem>
        <ElFormItem
          ><ElButton type="primary" @click="search">查询</ElButton
          ><ElButton @click="reset">重置</ElButton>
          <ElButton v-if="canManageDisplay" @click="openDisplayRecovery"
            >复核展示操作</ElButton
          ></ElFormItem
        >
      </ElForm>
      <ElAlert v-if="loadError" type="error" :closable="false" :title="loadError" class="mb-3" />
      <ElAlert
        v-if="!connected && !loading && !loadError"
        type="warning"
        :closable="false"
        title="作品查询需要旧站只读连接及可读取的作品表。"
        class="mb-3"
      />
      <ElTable :data="rows" v-loading="loading" row-key="id" stripe>
        <ElTableColumn prop="id" label="作品编号" width="120" />
        <ElTableColumn prop="title" label="作品名称" min-width="260" show-overflow-tooltip />
        <ElTableColumn prop="author" label="作者" min-width="180" />
        <ElTableColumn prop="uid" label="作者账号编号" min-width="160" />
        <ElTableColumn label="状态" width="120"
          ><template #default="{ row }">{{ statusText(row.status) }}</template></ElTableColumn
        >
        <ElTableColumn prop="update_time" label="最近更新" min-width="180" />
        <ElTableColumn v-if="canManageDisplay" label="展示设置" width="130" fixed="right">
          <template #default="{ row }">
            <ElButton
              v-if="row.displayManageable === true"
              link
              type="primary"
              :aria-label="`打开作品 ${row.title || row.id} 的展示设置`"
              @click="openDisplaySettings(row)"
            >
              展示设置
            </ElButton>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="canReadChapters" label="章节" width="110" fixed="right">
          <template #default="{ row }"
            ><ElButton link type="primary" @click="openChapters(row)">查看目录</ElButton></template
          >
        </ElTableColumn>
      </ElTable>
      <div v-if="!loadError" class="mt-4 flex justify-end"
        ><ElPagination
          v-model:current-page="current"
          v-model:page-size="size"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          @current-change="load"
          @size-change="search"
      /></div>
    </ElCard>
    <ElDialog
      v-model="chaptersVisible"
      :title="chapterTitle"
      width="min(960px, 96vw)"
      @close="closeChapters"
    >
      <ElForm inline @submit.prevent="searchChapters">
        <ElFormItem label="章节名称"
          ><ElInput
            v-model="chapterKeyword"
            clearable
            placeholder="章节名称前缀"
            @keyup.enter="searchChapters"
        /></ElFormItem>
        <ElFormItem><ElButton type="primary" @click="searchChapters">查询</ElButton></ElFormItem>
      </ElForm>
      <ElAlert
        v-if="chapterError"
        type="error"
        :closable="false"
        :title="chapterError"
        class="mb-3"
      />
      <ElAlert
        v-if="!chaptersConnected && !chaptersLoading && !chapterError"
        type="warning"
        :closable="false"
        title="当前旧站连接暂未提供章节目录所需的表和字段。"
        class="mb-3"
      />
      <ElTable :data="chapters" v-loading="chaptersLoading" row-key="id" max-height="420" stripe>
        <ElTableColumn prop="id" label="章节编号" width="150" />
        <ElTableColumn prop="title" label="章节名称" min-width="300" show-overflow-tooltip />
        <ElTableColumn label="状态" min-width="140"
          ><template #default="{ row }">{{ chapterStatus(row.status) }}</template></ElTableColumn
        >
        <ElTableColumn v-if="canReviewChapters" label="审核" width="116" fixed="right">
          <template #default="{ row }">
            <ElButton
              link
              type="primary"
              :aria-pressed="previewChapter?.id === row.id"
              @click="loadPreview(row)"
            >
              审核预览
            </ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <div v-if="!chapterError" class="mt-4 flex justify-end"
        ><ElPagination
          v-model:current-page="chapterCurrent"
          v-model:page-size="chapterSize"
          :total="chapterTotal"
          :page-sizes="[10, 20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          @current-change="loadChapters"
          @size-change="searchChapters"
      /></div>
      <section
        v-if="canReviewChapters && previewChapter"
        class="review-preview"
        aria-label="章节审核预览"
      >
        <h3 class="review-preview__title"
          >{{ previewChapter.title || '章节' }} · #{{ previewChapter.id }}</h3
        >
        <p class="review-preview__note">按读取时的旧站规则判断，不会执行审核或发布。</p>
        <div aria-live="polite" :aria-busy="previewLoading">
          <p v-if="previewLoading" class="my-2">正在读取审核预览…</p>
          <template v-else-if="previewError">
            <ElAlert :title="previewError" type="error" :closable="false" show-icon />
            <ElButton class="mt-2" @click="loadPreview(previewChapter)">重试预览</ElButton>
          </template>
          <template v-else-if="preview">
            <ElTag
              :type="
                preview.expectedStatus === 1
                  ? 'success'
                  : preview.expectedStatus === 3
                    ? 'warning'
                    : 'info'
              "
            >
              {{ previewDecision }}
            </ElTag>
            <dl class="review-preview__details">
              <div
                ><dt>当前状态</dt><dd>{{ chapterStatus(preview.status) }}</dd></div
              >
              <div>
                <dt>预约信息（北京时间）</dt>
                <dd>{{ previewAppointment }}</dd>
              </div>
              <div
                ><dt>判断时刻（北京时间）</dt><dd>{{ beijingTime(preview.evaluatedAt) }}</dd></div
              >
            </dl>
          </template>
        </div>
      </section>
    </ElDialog>
    <BookDisplayDialog
      v-model="displayDialogVisible"
      :book-id="displayBook ? String(displayBook.id) : ''"
      :book-title="displayBook?.title"
      :write-configured="displayWriteConfigured"
    />
  </div>
</template>

<script setup lang="ts">
  import {
    fetchV2Books,
    fetchV2ChapterReviewPreview,
    fetchV2Chapters,
    type V2Book,
    type V2Chapter,
    type V2ChapterReviewPreview
  } from '@/api/admin-v2'
  import BookDisplayDialog from './BookDisplayDialog.vue'
  import { useUserStore } from '@/store/modules/user'
  defineOptions({ name: 'AdminBooks' })
  const userStore = useUserStore()
  const isSuperAdmin = computed(() => userStore.info.roles?.includes('super_admin') === true)
  const canReadChapters = computed(
    () => isSuperAdmin.value || userStore.info.buttons?.includes('chapters.read') === true
  )
  const canReviewChapters = computed(
    () =>
      canReadChapters.value &&
      (isSuperAdmin.value || userStore.info.buttons?.includes('chapters.review.read') === true)
  )
  const canManageDisplay = computed(
    () => isSuperAdmin.value || userStore.info.buttons?.includes('books.display.manage') === true
  )
  const loading = ref(false)
  const loadError = ref('')
  const keyword = ref('')
  const rows = ref<V2Book[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const connected = ref(true)
  const displayWriteConfigured = ref<boolean>()
  let bookRequest: AbortController | undefined
  const load = async () => {
    bookRequest?.abort()
    const controller = new AbortController()
    bookRequest = controller
    loading.value = true
    loadError.value = ''
    displayWriteConfigured.value = undefined
    rows.value = []
    try {
      const result = await fetchV2Books(
        { current: current.value, size: size.value, keyword: keyword.value },
        controller.signal
      )
      if (controller.signal.aborted) return
      rows.value = result.records
      total.value = result.total
      connected.value = result.connected !== false
      displayWriteConfigured.value = result.displayWriteConfigured
    } catch (error) {
      if (controller.signal.aborted) return
      loadError.value = error instanceof Error ? error.message : '作品加载失败，请重试。'
    } finally {
      if (bookRequest === controller) loading.value = false
    }
  }
  const search = () => {
    current.value = 1
    void load()
  }
  const reset = () => {
    keyword.value = ''
    search()
  }
  const statusText = (status: unknown) =>
    status === undefined || status === null || status === '' ? '—' : String(status)
  const displayDialogVisible = ref(false)
  const displayBook = ref<V2Book>()
  const openDisplaySettings = (book: V2Book) => {
    if (!canManageDisplay.value || book.displayManageable !== true) return
    displayBook.value = book
    displayDialogVisible.value = true
  }
  const openDisplayRecovery = () => {
    if (!canManageDisplay.value) return
    displayBook.value = undefined
    displayDialogVisible.value = true
  }
  const chaptersVisible = ref(false)
  const selectedBook = ref<V2Book>()
  const chapters = ref<V2Chapter[]>([])
  const chaptersLoading = ref(false)
  const chaptersConnected = ref(true)
  const chapterError = ref('')
  const chapterKeyword = ref('')
  const chapterCurrent = ref(1)
  const chapterSize = ref(20)
  const chapterTotal = ref(0)
  const chapterTitle = computed(
    () => `${selectedBook.value?.title || selectedBook.value?.id || ''} · 章节目录`
  )
  const previewChapter = ref<V2Chapter>()
  const preview = ref<V2ChapterReviewPreview>()
  const previewError = ref('')
  const previewLoading = ref(false)
  const previewDecision = computed(() => {
    if (preview.value?.expectedStatus === 1) return '按当前规则将立即公开'
    if (preview.value?.expectedStatus === 3) return '按当前规则仍会等待预约'
    if (preview.value?.status === 1) return '已公开，无需再次审核'
    return '当前状态下不能通过审核'
  })
  const beijingTime = (time: string) => {
    const date = new Date(time)
    return Number.isNaN(date.getTime())
      ? '—'
      : date.toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
  }
  const previewAppointment = computed(() => {
    if (preview.value?.latestAppointmentAt) return beijingTime(preview.value.latestAppointmentAt)
    return preview.value?.hasAppointment ? '有预约记录，未展示时间' : '无预约'
  })
  let previewRequest: AbortController | undefined
  const clearPreview = () => {
    previewRequest?.abort()
    previewRequest = undefined
    previewChapter.value = undefined
    preview.value = undefined
    previewError.value = ''
    previewLoading.value = false
  }
  const loadPreview = async (chapter: V2Chapter) => {
    if (!selectedBook.value || !chaptersVisible.value || !canReviewChapters.value) return
    const bookId = String(selectedBook.value.id)
    clearPreview()
    const controller = new AbortController()
    previewRequest = controller
    previewChapter.value = chapter
    previewLoading.value = true
    try {
      const result = await fetchV2ChapterReviewPreview(bookId, chapter.id, controller.signal)
      if (controller.signal.aborted) return
      if (result.bookId !== bookId || result.chapterId !== chapter.id) {
        throw new Error('预览未返回所选章节，请重试。')
      }
      preview.value = result
    } catch (error) {
      if (controller.signal.aborted) return
      previewError.value = error instanceof Error ? error.message : '审核预览加载失败，请重试。'
    } finally {
      if (previewRequest === controller) previewLoading.value = false
    }
  }
  let chapterRequest: AbortController | undefined
  const loadChapters = async () => {
    if (!selectedBook.value || !chaptersVisible.value) return
    clearPreview()
    chapterRequest?.abort()
    const controller = new AbortController()
    chapterRequest = controller
    chaptersLoading.value = true
    chapterError.value = ''
    chapters.value = []
    try {
      const result = await fetchV2Chapters(
        selectedBook.value.id,
        { current: chapterCurrent.value, size: chapterSize.value, keyword: chapterKeyword.value },
        controller.signal
      )
      if (controller.signal.aborted) return
      chapters.value = result.records
      chapterTotal.value = result.total
      chaptersConnected.value = result.connected !== false
    } catch (error) {
      if (controller.signal.aborted) return
      chapterError.value = error instanceof Error ? error.message : '章节目录加载失败，请重试。'
    } finally {
      if (chapterRequest === controller) chaptersLoading.value = false
    }
  }
  const searchChapters = () => {
    chapterCurrent.value = 1
    void loadChapters()
  }
  const openChapters = (book: V2Book) => {
    selectedBook.value = book
    chapterKeyword.value = ''
    chapterCurrent.value = 1
    chaptersVisible.value = true
    void loadChapters()
  }
  const chapterStatus = (status: unknown) =>
    ({ '0': '未通过', '1': '已公开', '2': '待审核', '3': '已审核待发布', '4': '预约未完成' })[
      String(status)
    ] || statusText(status)
  const closeChapters = () => {
    chapterRequest?.abort()
    chapterRequest = undefined
    chaptersLoading.value = false
    clearPreview()
  }
  watch(canReviewChapters, (allowed) => {
    if (!allowed) clearPreview()
  })
  onMounted(load)
  onActivated(() => {
    if (!bookRequest) void load()
  })
  const abortRequests = () => {
    bookRequest?.abort()
    closeChapters()
    bookRequest = undefined
    loading.value = false
    chaptersVisible.value = false
  }
  onDeactivated(abortRequests)
  onBeforeUnmount(abortRequests)
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .review-preview {
    padding: 14px 16px;
    margin-top: 16px;
    border: 1px solid var(--el-border-color-light);
    border-radius: var(--el-border-radius-base);
  }

  .review-preview__title {
    font-weight: 600;
    color: var(--el-text-color-primary);
    overflow-wrap: anywhere;
  }

  .review-preview__note {
    margin: 4px 0 10px;
    color: var(--el-text-color-secondary);
  }

  .review-preview__details {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 8px;
    margin: 10px 0 0;
  }

  .review-preview__details dt {
    color: var(--el-text-color-secondary);
  }

  .review-preview__details dd {
    margin: 2px 0 0;
    color: var(--el-text-color-primary);
  }
</style>
