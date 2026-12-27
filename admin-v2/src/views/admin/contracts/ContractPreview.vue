<template>
  <ElDialog
    v-model="visible"
    append-to-body
    align-center
    class="contract-viewer"
    width="min(970px, 95vw)"
    :fullscreen="compact"
    :close-on-click-modal="false"
    @open-auto-focus="focusPages"
    @close="reset"
    @closed="emit('close')"
  >
    <template #header="{ titleId }">
      <h2 :id="titleId">合同预览</h2>
      <span v-if="source" class="proof-type" :class="{ notice: source !== 'archive' || cancelled }">
        {{ cancelled ? '已取消 · ' : '' }}{{ descriptions[source] }}
      </span>
    </template>
    <div v-if="loading" class="preview-status" role="status" aria-live="polite">
      <ElIcon class="is-loading" :size="26"><Loading /></ElIcon> 正在排版合同，请稍候…
    </div>
    <div v-else-if="failure" class="preview-status" role="alert">
      {{ failure }}
      <ElButton type="primary" plain @click="load">重新预览</ElButton>
    </div>
    <template v-else-if="pages.length">
      <nav aria-label="合同翻页与缩放">
        <button aria-label="上一页" :disabled="current === 1" @click="jump(current - 1)"
          ><ArrowLeft
        /></button>
        <label class="page-index">
          <select
            :value="current"
            aria-label="跳至页码"
            @change="jump(Number(($event.target as HTMLSelectElement).value))"
          >
            <option v-for="(_, i) of pages" :key="i" :value="i + 1">{{ i + 1 }}</option>
          </select>
          / {{ pages.length }}
        </label>
        <button aria-label="下一页" :disabled="current === pages.length" @click="jump(current + 1)"
          ><ArrowRight
        /></button>
        <span class="divider"></span>
        <button aria-label="缩小" :disabled="zoom <= 60" @click="scale(zoom - 20)"
          ><Minus
        /></button>
        <button class="fit" aria-label="适应宽度" title="适应宽度" @click="scale(100)">{{
          zoom === 100 ? '适宽' : zoom + '%'
        }}</button>
        <button aria-label="放大" :disabled="zoom >= 300" @click="scale(zoom + 20)"
          ><Plus
        /></button>
      </nav>
      <div
        ref="viewport"
        class="paper-stage"
        role="region"
        aria-label="合同分页"
        tabindex="0"
        @scroll.passive="trackPage"
        @keydown.left.prevent="jump(current - 1)"
        @keydown.right.prevent="jump(current + 1)"
      >
        <div class="sheets" :style="{ width: zoom + '%' }">
          <figure v-for="(page, i) in pages" :key="i">
            <img
              :src="'data:image/png;base64,' + page"
              :alt="`合同第 ${i + 1} 页，共 ${pages.length} 页`"
              loading="lazy"
              decoding="async"
              draggable="false"
              @error="failedImage"
            />
          </figure>
        </div>
      </div>
    </template>
    <template #footer>仅供核对，请勿外传。版式以 WPS 打开的原件为准。</template>
  </ElDialog>
</template>

<script setup lang="ts">
  import { ArrowLeft, ArrowRight, Loading, Minus, Plus } from '@element-plus/icons-vue'
  import request from '@/utils/http'
  import { explain } from '@/api/console'
  import { useConsoleLayout } from '../useConsoleLayout'

  const props = defineProps<{ path: string; cancelled: boolean }>()
  const emit = defineEmits<{ close: [] }>()
  const { compact } = useConsoleLayout()
  const descriptions = {
    archive: '存档原件',
    draft: '待签草稿 · 尚未签署',
    snapshot: '历史快照 · 非原件'
  }
  type Source = keyof typeof descriptions
  const visible = ref(true)
  const loading = ref(true)
  const failure = ref('')
  const source = ref<Source>()
  const pages = shallowRef<string[]>([])
  const viewport = ref<HTMLElement>()
  const current = ref(1)
  const zoom = ref(100)
  let task: AbortController | undefined
  let pageTop = -1

  function reset() {
    task?.abort()
    source.value = undefined
    pages.value = []
    current.value = 1
    pageTop = -1
    zoom.value = 100
  }
  function failedImage() {
    reset()
    failure.value = '页面显示失败，请重新加载。'
  }
  function focusPages() {
    viewport.value?.focus({ preventScroll: true })
  }
  async function load() {
    reset()
    const job = (task = new AbortController())
    failure.value = ''
    loading.value = true
    try {
      const data = await request.get<{ source: Source; pages: string[] }>({
        url: `/api/v2/admin${props.path}/preview`,
        timeout: 27000,
        signal: job.signal,
        showErrorMessage: false
      })
      if (job.signal.aborted) return
      if (!data?.pages?.length || !descriptions[data.source])
        throw new Error('预览未生成，请刷新后重试。')
      pages.value = data.pages
      source.value = data.source
    } catch (e) {
      if (!job.signal.aborted) failure.value = explain(e)
    } finally {
      if (!job.signal.aborted) {
        loading.value = false
        await nextTick()
        focusPages()
      }
    }
  }

  // Reserve the full A4 sheet before decoding to keep page navigation stable on mobile.
  function jump(page: number) {
    const el = viewport.value
    const sheet = el?.querySelectorAll('figure')[page - 1]
    if (!el || !sheet) return
    el.scrollTo({ top: sheet.offsetTop - 10, left: 0 })
    // On a tall phone several sheets can be visible at the bottom scroll limit.
    pageTop = el.scrollTop
    current.value = page
  }
  function trackPage() {
    const el = viewport.value
    if (!el || el.scrollTop === pageTop) return
    pageTop = -1
    const sheets = Array.from(el.querySelectorAll('figure'))
    // A portrait phone can show more than one page; track the sheet under its centre.
    const line = el.scrollTop + el.clientHeight / 2
    current.value =
      el.scrollTop === 0
        ? 1
        : el.scrollTop + el.clientHeight >= el.scrollHeight - 2
          ? pages.value.length
          : Math.max(1, sheets.filter((p) => p.offsetTop <= line).length)
  }
  async function scale(value: number) {
    const el = viewport.value
    if (!el) return
    const x = (el.scrollLeft + el.clientWidth / 2) / el.scrollWidth
    const y = (el.scrollTop + el.clientHeight / 2) / el.scrollHeight
    zoom.value = value
    await nextTick()
    el.scrollTo(x * el.scrollWidth - el.clientWidth / 2, y * el.scrollHeight - el.clientHeight / 2)
  }
  onMounted(load)
  onBeforeUnmount(reset)
</script>

<style lang="scss">
  .el-dialog.contract-viewer {
    display: flex;
    flex-direction: column;
    height: min(94dvh, 1260px);
    padding: 0;
    overflow: hidden;
    &.is-fullscreen {
      width: 100% !important;
      height: 100dvh;
      border-radius: 0 !important;
    }
    .el-dialog__body {
      padding: 0 !important;
    }
    .el-dialog__header {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 10px;
      padding: 13px 46px 12px 18px;
      border-bottom: 1px solid var(--el-border-color-lighter);
    }
    h2 {
      margin: 0;
      font-size: 17px;
      font-weight: 600;
    }
    .proof-type {
      padding: 2px 8px;
      border-radius: 4px;
      color: var(--el-color-primary-dark-2);
      background: var(--el-color-primary-light-9);
      font-size: 12px;
    }
    .notice {
      background: var(--el-color-warning-light-9);
      color: var(--el-color-warning-dark-2);
    }
    .el-dialog__headerbtn {
      top: 2px;
      right: 2px;
      width: 44px;
      height: 44px;
    }
    .el-dialog__body,
    .preview-status {
      display: flex;
      flex: 1;
      flex-direction: column;
      min-height: 0;
    }
    .preview-status {
      align-items: center;
      justify-content: center;
      gap: 14px;
      padding: 24px;
      text-align: center;
    }
    .el-dialog__footer {
      padding: 8px 12px max(8px, env(safe-area-inset-bottom));
      text-align: center;
      color: var(--el-text-color-regular);
      font-size: 12px;
    }
    nav,
    nav button,
    .page-index {
      display: flex;
      align-items: center;
      justify-content: center;
      font-variant-numeric: tabular-nums;
    }
    nav {
      gap: clamp(0px, 1vw, 8px);
      padding: 3px 0;
    }
    nav button {
      width: 44px;
      height: 44px;
      color: var(--el-text-color-primary);
      border-radius: 6px;
      cursor: pointer;
    }
    nav button:disabled {
      color: var(--el-text-color-disabled);
      cursor: default;
    }
    nav button:hover:not(:disabled) {
      color: var(--el-color-primary);
      background: var(--el-color-primary-light-9);
    }
    nav svg {
      width: 18px;
    }
    .fit {
      width: 50px;
      font-size: 13px;
    }
    .page-index {
      gap: 7px;
      white-space: nowrap;
    }
    select {
      padding: 6px;
      border-radius: 5px;
      background: var(--el-fill-color-light);
      color: var(--el-text-color-primary);
      cursor: pointer;
    }
    .divider {
      height: 18px;
      width: 1px;
      background: var(--el-border-color);
    }
    .paper-stage {
      position: relative;
      flex: 1;
      min-height: 0;
      padding: 10px clamp(6px, 3vw, 40px);
      overflow: auto;
      overscroll-behavior: contain;
      background: var(--el-fill-color-darker);
      outline-offset: -2px;
    }
    .sheets {
      display: grid;
      grid-template-columns: minmax(0, 1fr);
      gap: 14px;
      margin-inline: auto;
    }
    figure {
      width: 100%;
      margin: 0;
      aspect-ratio: 210 / 297;
      background: #fff;
      box-shadow: 0 2px 9px #10234121;
    }
    figure img {
      display: block;
      width: 100%;
      height: 100%;
      object-fit: contain;
    }
    @media (width <= 420px) {
      nav {
        gap: 0;
      }
      .el-dialog__footer {
        font-size: 11px;
      }
    }
  }
</style>
