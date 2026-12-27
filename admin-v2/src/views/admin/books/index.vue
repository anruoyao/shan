<template>
  <div class="page-wrap shan-admin">
    <header class="page-line">
      <h1
        >作品管理
        <small class="record-note">{{
          loading || !connected || loadError ? '' : ` · ${total} 本`
        }}</small></h1
      >
      <div class="record-actions">
        <ElButton v-if="canManageDisplay" text @click="openDisplayRecovery">复核展示操作</ElButton>
        <ElButton
          v-if="permits('books.create') && canStartBook"
          type="primary"
          @click="draft?.open()"
          >新建作品</ElButton
        >
      </div>
    </header>
    <ElCard shadow="never">
      <form class="filter-bar" @submit.prevent="search">
        <ElInput
          v-model="keyword"
          aria-label="作品关键词"
          maxlength="100"
          clearable
          placeholder="书名、作者或作品编号"
          @clear="search"
        />
        <ElSelect
          v-model="bookStatus"
          aria-label="作品状态"
          placeholder="全部状态"
          @change="search"
        >
          <ElOption label="全部状态" value="" />
          <ElOption label="待审核" value="2" /><ElOption label="已公开" value="1" /><ElOption
            label="未公开"
            value="0"
          />
        </ElSelect>
        <ElButton type="primary" native-type="submit">查询</ElButton>
        <ElButton :aria-expanded="moreFilters" @click="moreFilters = !moreFilters"
          >{{ moreFilters ? '收起' : '筛选'
          }}{{ zone || owner || Object.values(extra).some(Boolean) ? ' ·' : '' }}</ElButton
        >
        <template v-if="moreFilters">
          <ElSelect v-model="zone" aria-label="推荐专区" placeholder="全部专区">
            <ElOption label="全部专区" value="" />
            <ElOption v-for="(name, key) in zones" :key="key" :label="name" :value="key" />
          </ElSelect>
          <ElInput
            v-model="owner"
            maxlength="19"
            inputmode="numeric"
            clearable
            aria-label="作者编号"
            placeholder="作者编号"
          />
          <ElSelect v-model="extra.category" aria-label="栏目" clearable placeholder="全部栏目">
            <ElOption
              v-for="c in categories"
              :key="c.scode"
              :value="String(c.scode)"
              :label="c.name"
            />
          </ElSelect>
          <ElInput
            v-model.trim="extra.topic"
            clearable
            maxlength="10"
            inputmode="numeric"
            placeholder="专题编号"
            aria-label="专题编号"
          />
          <ElInput
            v-model.trim="extra.editor"
            clearable
            placeholder="责编编码（0 未分配）"
            inputmode="numeric"
            maxlength="10"
          />
          <ElSelect
            v-model="extra.ownership"
            aria-label="作品归属"
            clearable
            placeholder="全部归属"
          >
            <ElOption value="author" label="作者名下" /><ElOption
              value="desk"
              label="站内书（无归属）"
            />
          </ElSelect>
          <ElSelect
            v-model="extra.app"
            clearable
            placeholder="App 站内频道"
            aria-label="App 站内频道"
          >
            <ElOption value="0" label="未分配频道" /><ElOption value="1" label="男频" /><ElOption
              value="2"
              label="女频"
            />
          </ElSelect>
          <ElSelect v-model="extra.order" aria-label="排序" clearable placeholder="编号倒序">
            <ElOption value="sorting" label="排序值从小到大" /><ElOption
              value="update_time"
              label="最近更新优先"
            />
          </ElSelect>
          <ElButton @click="reset">重置</ElButton>
        </template>
      </form>
      <ElAlert v-if="loadError" type="error" :closable="false" :title="loadError" class="mb-3" />
      <ElAlert
        v-if="!connected && !loading && !loadError"
        type="warning"
        :closable="false"
        title="作品查询需要旧站只读连接及可读取的作品表。"
        class="mb-3"
      />
      <div v-if="compact" v-loading="loading" class="record-list">
        <ElEmpty
          v-if="!rows.length && !loading && !loadError && connected"
          description="没有匹配的作品"
        />
        <article v-for="book in rows" :key="book.id" class="record">
          <div class="record-head"
            ><button
              type="button"
              class="record-title text-left cursor-pointer"
              @click="detail = book"
              >{{ book.title || '未命名作品' }}</button
            ><ElTag :type="String(book.status) === '1' ? 'success' : 'warning'">{{
              statusText(book.status)
            }}</ElTag></div
          >
          <div
            >{{ book.author || '未署名' }} <span class="record-note"> · #{{ book.id }}</span></div
          >
          <div class="record-note">更新于 {{ book.update_time || '—' }}</div>
          <div class="record-actions">
            <ElButton v-if="canReadChapters" type="primary" plain @click="openChapters(book)"
              >查看章节</ElButton
            >
            <ElButton text @click="detail = book">更多 ···</ElButton>
          </div>
        </article>
      </div>
      <ElTable v-else :data="rows" v-loading="loading" row-key="id" stripe>
        <ElTableColumn v-if="wide" prop="id" label="作品编号" width="94" />
        <ElTableColumn prop="title" label="作品名称" min-width="172"
          ><template #default="{ row }"
            ><button class="book-link" type="button" @click="detail = row">{{
              row.title || '未命名作品'
            }}</button
            ><div v-if="!wide" class="record-note"
              >#{{ row.id }} · {{ row.author || '未署名' }}</div
            ></template
          ></ElTableColumn
        >
        <ElTableColumn v-if="wide" prop="author" label="作者" min-width="106" />
        <ElTableColumn v-if="wide" prop="uid" label="作者编号" width="106" />
        <ElTableColumn label="状态" width="96"
          ><template #default="{ row }">{{ statusText(row.status) }}</template></ElTableColumn
        >
        <ElTableColumn prop="update_time" label="最近更新" width="174" />
        <ElTableColumn label="操作" width="150">
          <template #default="{ row }">
            <ElButton v-if="canReadChapters" link type="primary" @click="openChapters(row)"
              >查看目录</ElButton
            >
            <ElButton link type="primary" @click="detail = row">更多</ElButton>
          </template>
        </ElTableColumn>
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
    <ElDrawer
      :model-value="!!detail"
      title="作品详情"
      :size="compact ? '100%' : '500px'"
      @close="detail = undefined"
    >
      <article v-if="detail" class="shan-admin desk-info">
        <DetailHeading kind="book" :src="detail.cover" :name="detail.title" :code="detail.id">
          <p
            >作者：{{ detail.author || '未署名'
            }}<span v-if="Number(detail.uid)">（{{ detail.uid }}）</span></p
          >
          <template #status>
            <ElTag :type="String(detail.status) === '1' ? 'success' : 'warning'">{{
              statusText(detail.status)
            }}</ElTag>
          </template>
        </DetailHeading>
        <dl class="desk-field">
          <dt>栏目编号</dt><dd>{{ detail.scode || '—' }}</dd> <dt>责编编号</dt
          ><dd>{{ Number(detail.ucode) ? detail.ucode : '未分配' }}</dd> <dt>最近更新</dt
          ><dd>{{ detail.update_time || '—' }}</dd>
        </dl>
        <h3 class="record-title mt-3">作品操作</h3>
        <div class="record-actions book-actions">
          <ElButton type="primary" :icon="EditPen" @click="editor?.open(detail.id)"
            >资料与审核</ElButton
          >
          <ElButton
            v-if="permits('analytics.books.read')"
            :icon="DataLine"
            @click="stats?.open(String(detail.id))"
            >作品数据</ElButton
          >
          <ElButton v-if="canReadChapters" :icon="Reading" @click="openChapters(detail)"
            >查看目录</ElButton
          >
          <ElButton v-if="canCreateChapter" :icon="DocumentAdd" @click="draft?.open(detail.id)"
            >新增章节</ElButton
          >
          <ElButton
            v-if="canManageDisplay && detail.displayManageable"
            :icon="SetUp"
            @click="openDisplaySettings(detail)"
            >展示设置</ElButton
          >
          <ElButton
            v-for="item in related"
            :key="item.path"
            :icon="item.icon"
            @click="relatedPage(item.path, detail.id)"
            >{{ item.title }}</ElButton
          >
        </div>
      </article>
    </ElDrawer>
    <ElDialog
      v-model="chaptersVisible"
      :title="chapterTitle"
      :fullscreen="compact"
      destroy-on-close
      width="min(960px, 96vw)"
      @close="closeChapters"
    >
      <form class="filter-bar" @submit.prevent="searchChapters">
        <ElInput
          v-model="chapterKeyword"
          clearable
          maxlength="100"
          placeholder="章节名称前缀"
          @clear="searchChapters"
        />
        <ElSelect
          v-model="chapterFilter"
          aria-label="章节状态"
          placeholder="全部章节"
          @change="searchChapters"
        >
          <ElOption label="全部章节" value="" />
          <ElOption
            v-for="value in ['2', '3', '1', '0', '4']"
            :key="value"
            :value="value"
            :label="chapterStatus(value)"
          />
        </ElSelect>
        <ElButton type="primary" native-type="submit">查询</ElButton>
        <ElButton v-if="canCreateChapter && selectedBook" @click="draft?.open(selectedBook.id)"
          >新增章节</ElButton
        >
      </form>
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
      <div v-if="compact" class="record-list chapter-list" v-loading="chaptersLoading">
        <ElEmpty
          v-if="!chaptersLoading && !chapterError && chaptersConnected && !chapters.length"
          description="没有匹配的章节"
        />
        <article v-for="chapter in chapters" :key="chapter.id" class="record">
          <strong>{{ chapter.title || '未命名章节' }}</strong>
          <div class="record-actions chapter-row"
            ><span class="record-note"
              >#{{ chapter.id }} · {{ chapterStatus(chapter.status) }}</span
            >
            <div class="record-actions">
              <ElButton
                v-if="canReadBody && selectedBook"
                text
                type="primary"
                @click="editor?.open(selectedBook.id, chapter.id)"
                >审阅正文</ElButton
              >
              <ElButton v-if="canReviewChapters" text @click="loadPreview(chapter)"
                >审核预览</ElButton
              >
            </div></div
          >
        </article>
      </div>
      <ElTable
        v-else
        :data="chapters"
        v-loading="chaptersLoading"
        row-key="id"
        max-height="420"
        stripe
      >
        <ElTableColumn prop="id" label="章节编号" width="150" />
        <ElTableColumn prop="title" label="章节名称" min-width="300" show-overflow-tooltip />
        <ElTableColumn label="状态" min-width="140"
          ><template #default="{ row }">{{ chapterStatus(row.status) }}</template></ElTableColumn
        >
        <ElTableColumn v-if="canReviewChapters || canReadBody" label="审核" width="186">
          <template #default="{ row }">
            <ElButton
              v-if="canReadBody && selectedBook"
              link
              type="primary"
              @click="editor?.open(selectedBook.id, row.id)"
              >审阅正文</ElButton
            >
            <ElButton
              v-if="canReviewChapters"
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
          :layout="pager"
          @current-change="loadChapters"
          @size-change="searchChapters"
          ><span
            >{{ chapterCurrent }} / {{ Math.max(1, Math.ceil(chapterTotal / chapterSize)) }}</span
          ></ElPagination
        ></div
      >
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
    <EditorDrawer ref="editor" @saved="afterEdit" />
    <BookInsights ref="stats" />
    <DraftDrawer ref="draft" @created="afterEdit" />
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
  import {
    Connection,
    DataLine,
    DocumentAdd,
    EditPen,
    Reading,
    SetUp,
    Stamp,
    Wallet
  } from '@element-plus/icons-vue'
  import DetailHeading from '../DetailHeading.vue'
  import BookDisplayDialog from './BookDisplayDialog.vue'
  import EditorDrawer from '../review/EditorDrawer.vue'
  import BookInsights from '../dashboard/BookInsights.vue'
  import DraftDrawer from '../review/DraftDrawer.vue'
  import { permits, useConsoleQuery } from '@/api/console'
  import { useUserStore } from '@/store/modules/user'
  import { useConsoleLayout } from '../useConsoleLayout'
  import { useRoute, useRouter } from 'vue-router'
  defineOptions({ name: 'AdminBooks' })
  const { compact, wide, pager } = useConsoleLayout()
  const detail = ref<V2Book>()
  const stats = ref<InstanceType<typeof BookInsights>>()
  const bookStatus = ref('')
  const moreFilters = ref(false)
  const zone = ref('')
  const owner = ref('')
  const blank = () => ({ editor: '', category: '', topic: '', order: '', ownership: '', app: '' })
  const extra = reactive(blank())
  const { result: categories, load: loadCategories } =
    useConsoleQuery<{ scode: number; name: string }[]>()
  watch(moreFilters, (show) => {
    if (show && !categories.value) void loadCategories('/review/categories')
  })
  const draft = ref<InstanceType<typeof DraftDrawer>>()
  const canStartBook = computed(() => 'linked' in userStore.info && userStore.info.linked === true)
  const canCreateChapter = computed(
    () => canReadChapters.value && canReadBody.value && permits('chapters.create')
  )
  const zones = {
    top: '置顶',
    recommend: '畅销精品',
    headline: '人气风向',
    choice: '编辑力荐',
    hot: '热读精选',
    series: '火热连载',
    potential: '潜力佳作'
  }
  const userStore = useUserStore()
  const router = useRouter()
  const related = computed(() =>
    [
      { path: 'contracts', title: '签约', icon: Stamp },
      { path: 'channels', title: '渠道授权', icon: Connection },
      { path: 'royalties', title: '稿费', icon: Wallet }
    ].filter((o) => permits(o.path + '.read'))
  )
  function relatedPage(path: string, id: string | number) {
    detail.value = undefined
    void router.push({ path: '/admin/' + path, query: { book: String(id) } })
  }
  const editor = ref<InstanceType<typeof EditorDrawer>>()
  const canReadBody = computed(() => permits('chapters.read.body'))
  function afterEdit() {
    detail.value = undefined
    if (chaptersVisible.value) void loadChapters()
    void load()
  }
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
        {
          current: current.value,
          size: size.value,
          keyword: keyword.value,
          status: bookStatus.value,
          zone: zone.value,
          ...extra,
          owner: owner.value
        },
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
    Object.assign(extra, blank())
    bookStatus.value = zone.value = owner.value = ''
    search()
  }
  const statusText = (status: unknown) =>
    ({ '0': '未公开', '1': '已公开', '2': '待审核' })[String(status)] || '未知状态'
  const displayDialogVisible = ref(false)
  const displayBook = ref<V2Book>()
  const openDisplaySettings = (book: V2Book) => {
    if (!canManageDisplay.value || book.displayManageable !== true) return
    detail.value = undefined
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
  const chapterFilter = ref('')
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
    if (compact.value)
      nextTick(() => document.querySelector('.review-preview')?.scrollIntoView({ block: 'start' }))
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
        {
          current: chapterCurrent.value,
          size: chapterSize.value,
          keyword: chapterKeyword.value,
          status: chapterFilter.value
        },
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
    detail.value = undefined
    selectedBook.value = book
    chapterKeyword.value = ''
    chapterFilter.value = ''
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
  const route = useRoute()
  const takeFilters = () => {
    owner.value = typeof route.query.owner === 'string' ? route.query.owner : ''
    bookStatus.value = route.query.status === '2' ? '2' : ''
    Object.assign(extra, blank())
    keyword.value = typeof route.query.book === 'string' ? route.query.book : ''
    zone.value = ''
    for (const key of ['category', 'topic'] as const) {
      const value = route.query[key]
      if (typeof value === 'string' && /^[1-9][0-9]{0,9}$/.test(value)) extra[key] = value
    }
    moreFilters.value = !!(owner.value || extra.category || extra.topic)
    search()
  }
  watch(
    () => route.fullPath,
    () => {
      if (route.path === '/admin/books') takeFilters()
    }
  )
  onMounted(takeFilters)
  onActivated(() => {
    if (!bookRequest) void load()
  })
  const abortRequests = () => {
    detail.value = undefined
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

  .book-actions.record-actions {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }
  .book-actions .el-button {
    min-width: 0;
    min-height: 44px;
    padding-inline: 6px;
    line-height: 1.4;
  }

  .book-link {
    text-align: left;
    line-height: 1.5;
    white-space: normal;
    overflow-wrap: anywhere;
    color: var(--el-color-primary);
    cursor: pointer;
  }
  .chapter-list {
    max-height: max(40dvh, calc(100dvh - 330px));
    overflow: auto;
  }
  .chapter-row {
    justify-content: space-between;
  }
  .chapter-list .record {
    padding: 10px 0;
    gap: 2px;
  }
  .chapter-row .record-actions {
    gap: 6px;
  }
  .chapter-row .el-button {
    padding-inline: 6px;
  }
  .chapter-list .el-button {
    min-height: 44px;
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
