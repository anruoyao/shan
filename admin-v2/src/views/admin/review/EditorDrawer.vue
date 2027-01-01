<template>
  <ElDrawer
    v-model="visible"
    :title="chapter ? '章节审稿' : '作品审阅与管理'"
    append-to-body
    destroy-on-close
    :size="compact ? '100%' : 'min(720px, 94vw)'"
    :close-on-click-modal="false"
    :before-close="close"
  >
    <section class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" type="error" :title="failure" :closable="false" />
      <template v-if="item">
        <article class="record">
          <div class="record-note"
            >{{ item.author || '未署名' }} · 作品 #{{ item.id }}
            {{ chapter ? ' · ' + item.title : '' }}</div
          >
          <div class="record-head"
            ><h2 class="record-title">{{ item.xtitle || item.title }}</h2
            ><ElTag>{{ states[item.status] }}</ElTag></div
          >
          <div v-if="chapter" class="record-note"
            >首发：{{ item.first_published_at || '无记录' }} · 预约：{{
              item.appointments?.[0]?.update_time || '无'
            }}</div
          >
          <div v-else class="record-note"
            >栏目 {{ item.scode }} · 责编 {{ item.ucode || '未分配' }} · 标签
            {{ item.tags || '无' }} · {{ item.subtitle === '1' ? '已完结' : '连载中' }} · 专题
            {{ item.topics === null ? '需核对' : item.topics?.join('、') || '无' }}</div
          >
          <ElAlert
            v-if="item.topicWarning"
            type="warning"
            :closable="false"
            :title="item.topicWarning"
          />
          <ElAlert v-if="item.blocked" type="warning" :closable="false" :title="item.blocked" />
          <div v-if="item.sharedPending" class="record-note"
            >本区未分配待审稿 · 审校不会自动更换责编。</div
          >
          <div v-if="!item.writable" class="record-note">当前为只读模式，未开启编辑写入。</div>
        </article>
        <nav v-if="modes.length > 1" class="editor-modes" aria-label="审稿与维护">
          <button
            v-for="entry in modes"
            :key="entry"
            type="button"
            :aria-pressed="mode === entry"
            :disabled="busy || op?.state === 'pending'"
            @click="switchMode(entry)"
            >{{ entry }}</button
          >
        </nav>
        <div v-if="mode === '审阅'">
          <img v-if="!chapter && item.cover" class="cover" alt="书籍封面" :src="item.cover" />
          <p v-if="!chapter" class="record-note mt-3"
            >App 站内频道：{{ channels[item.app_channel] || '未知' }}</p
          >
          <div v-if="chapter" class="manuscript">{{
            chapterPreview || '当前章节没有可预览的纯文本。'
          }}</div>
          <template v-else>
            <h3 class="record-note mt-3">作品简介</h3>
            <p class="synopsis">{{ item.description || '暂无简介' }}</p>
            <template v-if="item.body && item.body !== item.description">
              <h3 class="record-note mt-3">作品附文</h3>
              <p class="synopsis">{{ item.body }}</p>
            </template>
          </template>
          <blockquote v-if="item.author_say" class="record-note"
            >作者的话：{{ item.author_say }}</blockquote
          >
        </div>
        <ReviewMessagePanel
          v-else-if="mode === '发站内信'"
          ref="messagePanel"
          :key="path"
          :path="path"
          @back="switchMode('审阅')"
        />
        <ElForm v-else-if="mode === '编辑'" label-position="top" :disabled="busy || !item.writable">
          <ElFormItem v-if="chapter" label="章节标题"
            ><ElInput v-model="draft.xtitle" maxlength="255"
          /></ElFormItem>
          <template v-else>
            <ElFormItem label="书名"><ElInput v-model="draft.title" maxlength="255" /></ElFormItem>
            <ElFormItem label="连载进度">
              <ElRadioGroup v-model="draft.subtitle">
                <ElRadioButton
                  v-if="item.subtitle !== '' && item.subtitle !== '1'"
                  :value="item.subtitle"
                  >保留原值 · 连载</ElRadioButton
                >
                <ElRadioButton value="">连载中</ElRadioButton
                ><ElRadioButton value="1">已完结</ElRadioButton>
              </ElRadioGroup>
            </ElFormItem>
            <ElFormItem label="作品署名（不更改作者账号）"
              ><ElInput v-model="draft.author" maxlength="30"
            /></ElFormItem>
            <ElFormItem label="关键词"
              ><ElInput v-model="draft.keywords" maxlength="200"
            /></ElFormItem>
            <ElFormItem v-if="item.categories?.length && !item.canTag" label="主栏目">
              <ElSelect v-model="draft.scode"
                ><ElOption
                  v-for="c in item.categories"
                  :key="c.scode"
                  :label="c.name"
                  :value="c.scode"
              /></ElSelect>
            </ElFormItem>
            <ElFormItem label="作品简介（站点与渠道展示）"
              ><ElInput v-model="draft.description" type="textarea" :rows="3" maxlength="500"
            /></ElFormItem>
            <ElFormItem v-if="item.plain" label="作品附文（选填）"
              ><ElInput v-model="draft.body" type="textarea" :rows="6" maxlength="4000"
            /></ElFormItem>
            <ElFormItem v-if="permits('media.read')" label="作品封面">
              <img class="cover" v-if="draft.cover" :src="draft.cover" alt="所选封面" />
              <MediaPicker v-model="draft.cover" />
            </ElFormItem>
          </template>
          <ElFormItem label="排序"
            ><ElInputNumber v-model="draft.sorting" :min="0" :max="2147483647" :precision="0"
          /></ElFormItem>
          <template v-if="chapter">
            <ElFormItem v-if="item.plain" label="章节正文">
              <p class="record-note mb-2">按换行分段，保存不改变审核状态或预约时间。</p>
              <ElInput
                v-model="draft.body"
                type="textarea"
                :autosize="{ minRows: 12, maxRows: 22 }"
              />
            </ElFormItem>
            <fieldset v-else-if="item.proofSegments?.length" class="proof-segments">
              <legend>章节正文 · 保留原排版</legend>
              <p class="record-note mb-2">可逐段校对文字，原有样式与标签不变。</p>
              <ElFormItem
                v-for="(part, i) in item.proofSegments"
                :key="part.index"
                :label="`正文片段 ${i + 1}`"
              >
                <ElInput
                  v-model="segmentDraft[part.index]"
                  type="textarea"
                  :autosize="{ minRows: 2, maxRows: 8 }"
                />
              </ElFormItem>
            </fieldset>
            <ElAlert
              v-else
              type="info"
              :title="item.proofReason || '正文需在旧后台编辑。'"
              :closable="false"
            />
          </template>
        </ElForm>
        <ElForm v-else-if="mode === '标签与分类'" label-position="top" :disabled="busy">
          <ElFormItem label="主栏目"
            ><ElSelect v-model="draft.scode" filterable>
              <ElOption
                v-for="c in item.categories"
                :key="c.scode"
                :label="c.name"
                :value="c.scode"
              /> </ElSelect
          ></ElFormItem>
          <ElFormItem label="作品标签 · 用逗号隔开"
            ><ElInput v-model="draft.tags" :rows="3" type="textarea" maxlength="500"
          /></ElFormItem>
          <p class="record-note"
            >保留的标签也会跟随新栏目。清空将移除全部标签关联；不会修改作品关键词或正文。</p
          >
        </ElForm>
        <div v-else-if="mode === '专题'" class="desk-info">
          <p>核对作品的全部专题。取消选中即移出该专题，清空后不再出现在任何专题索引中。</p>
          <ElSelect
            v-model="topics"
            multiple
            filterable
            clearable
            :disabled="busy"
            aria-label="作品专题"
            placeholder="选择专题"
          >
            <ElOption
              v-for="option in item.topicChoices"
              :key="option.code"
              :value="option.code"
              :label="`${option.label} #${option.code}${option.status ? '' : '（停用）'}`"
              :disabled="!option.status && !item.topics?.includes(option.code)"
            />
          </ElSelect>
        </div>
        <div v-else-if="mode === '转派责编'" class="desk-info">
          <p
            >会改变原责编与新责编对这本书的访问范围，不变更作者、历史稿费及合同。待确认签约需先处理。</p
          >
          <ElSelect
            v-model="assign"
            filterable
            :disabled="busy"
            aria-label="新责编"
            placeholder="选择同区责编"
          >
            <ElOption
              v-for="option in item.editors"
              :key="option.code"
              :value="option.code"
              :label="`${option.label} #${option.code}`"
              :disabled="option.code === Number(item.ucode)"
            />
          </ElSelect>
        </div>
        <div v-else-if="mode === '调整预约'" class="desk-info">
          <p>调整未来的预约时间，不改变审核状态。按北京时间填写。</p>
          <ElDatePicker
            v-model="schedule"
            type="datetime"
            value-format="YYYY-MM-DD HH:mm:ss"
            placeholder="选择未来时间"
            :disabled="busy"
            :clearable="false"
          />
        </div>
        <div v-else-if="mode === 'App 频道'">
          <p class="record-note mb-3">仅更改 App 内的分类展示，不涉及渠道授权或对外分发。</p>
          <ElRadioGroup v-model="draft.app_channel" :disabled="busy || !item.writable">
            <ElRadioButton v-for="(name, i) in channels" :key="i" :value="i">{{
              name
            }}</ElRadioButton>
          </ElRadioGroup>
        </div>
        <div v-else class="zone-grid">
          <label v-for="(name, field) in zones" :key="field"
            >{{ name
            }}<ElSwitch
              v-model="draft[field]"
              :active-value="1"
              :inactive-value="0"
              :disabled="busy || !item.writable"
          /></label>
        </div>
      </template>
    </section>
    <template #footer>
      <div class="shan-admin">
        <OperationResult v-model="op" @success="refresh" />
        <div
          v-if="item && item.writable && mode !== '发站内信' && op?.state !== 'pending'"
          class="record-actions"
        >
          <template v-if="mode === '审阅' && item.canReview">
            <ElButton
              v-if="item.status !== 1"
              type="primary"
              :loading="busy"
              @click="submit('approve', '审核通过')"
              >审核通过</ElButton
            >
            <ElButton
              v-if="item.status !== 0"
              type="danger"
              plain
              :disabled="busy"
              @click="submit('withdraw', '撤至未公开')"
              >撤至未公开</ElButton
            >
            <ElButton
              v-if="chapter && item.status !== 2"
              :disabled="busy"
              @click="submit('resubmit', '转为待审')"
              >转为待审</ElButton
            >
          </template>
          <ElButton
            v-if="mode === '审阅' && item.canRetire"
            :disabled="busy"
            plain
            :type="item.removedAt ? 'primary' : 'danger'"
            @click="
              item.removedAt ? submit('restore', '移出回收站') : submit('retire', '移入回收站')
            "
            >{{ item.removedAt ? '移出回收站' : '移入回收站' }}</ElButton
          >
          <ElButton
            v-if="mode !== '审阅'"
            type="primary"
            :loading="busy"
            :disabled="!dirty"
            @click="submit(actions[mode], '保存' + mode)"
            >保存修改</ElButton
          >
        </div>
      </div>
    </template>
  </ElDrawer>
</template>
<script setup lang="ts">
  import {
    confirmAction,
    sendCommand,
    type OpResult,
    useConsoleQuery,
    permits
  } from '@/api/console'
  import MediaPicker from '../media/MediaPicker.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  import OperationResult from '../OperationResult.vue'
  import { chapterPreviewText } from './chapterPreview'
  import ReviewMessagePanel from './ReviewMessagePanel.vue'
  const { compact } = useConsoleLayout()
  const emit = defineEmits<{ saved: [] }>()
  const states = ['未公开', '已公开', '待审核', '已审待发布', '预约未完成']
  const zones = { bjlj: '编辑力荐', rdjx: '热读精选', hrlz: '火热连载', qljz: '潜力佳作' }
  const channels = ['未分配', '男频', '女频']
  type Manuscript = {
    id: number
    xid?: number
    title: string
    author: string
    xtitle: string
    subtitle: string
    keywords: string
    tags: string
    scode: number
    categories?: { scode: number; name: string }[]
    app_channel: number
    canChannel: boolean
    canSchedule?: boolean
    editors?: { code: number; label: string }[]
    topics?: number[] | null
    topicChoices?: { code: number; label: string; status: number }[]
    topicsVersion?: string
    topicWarning?: string
    cover?: string
    uid: number
    ucode: string
    body: string
    proofSegments?: { index: number; text: string }[]
    proofReason?: string
    author_say: string
    status: number
    sorting: number
    version: string
    first_published_at: string
    appointments: { update_time: string }[]
    blocked: string
    description: string
    plain: boolean
    writable: boolean
    canEdit: boolean
    canReview: boolean
    canMessage: boolean
    sharedPending?: boolean
    removedAt?: string
    canTag?: boolean
    canRetire?: boolean
    canPromote: boolean
  } & Record<keyof typeof zones, number>
  const { result: item, load, clear, loading, failure } = useConsoleQuery<Manuscript>()
  const chapterPreview = computed(() => chapterPreviewText(item.value?.body ?? ''))
  const visible = ref(false),
    busy = ref(false),
    chapter = ref(false)
  const path = ref(''),
    mode = ref('审阅')
  const draft = ref<Partial<Manuscript>>({})
  const segmentDraft = ref<Record<number, string>>({})
  const messagePanel = ref<InstanceType<typeof ReviewMessagePanel>>()
  const topics = ref<number[]>([]),
    assign = ref<number>(),
    schedule = ref('')
  const actions: Record<string, string> = {
    编辑: 'edit',
    标签与分类: 'tags',
    推荐区: 'promote',
    'App 频道': 'app',
    转派责编: 'assign',
    专题: 'topics',
    调整预约: 'schedule'
  }
  const op = ref<OpResult>()
  const modes = computed(() =>
    item.value?.removedAt
      ? ['审阅']
      : [
          '审阅',
          ...(item.value?.canEdit ? ['编辑'] : []),
          ...(item.value?.canMessage ? ['发站内信'] : []),
          ...(item.value?.canTag ? ['标签与分类'] : []),
          ...(item.value?.canPromote ? ['推荐区'] : []),
          ...(item.value?.canChannel ? ['App 频道'] : []),
          ...(item.value?.topicChoices?.length ? ['专题'] : []),
          ...(item.value?.editors?.length ? ['转派责编'] : []),
          ...(item.value?.canSchedule ? ['调整预约'] : [])
        ]
  )
  const changes = computed(() => {
    if (mode.value === '审阅' || mode.value === '发站内信') return {}
    if (mode.value === '标签与分类')
      return draft.value.tags === item.value?.tags && draft.value.scode === item.value?.scode
        ? {}
        : { tags: draft.value.tags, scode: draft.value.scode }
    if (mode.value === '专题')
      return topics.value.join(',') === item.value?.topics?.join(',')
        ? {}
        : { topics: topics.value, topicsVersion: item.value?.topicsVersion }
    if (mode.value === '转派责编') return assign.value ? { assign: assign.value } : {}
    if (mode.value === '调整预约')
      return schedule.value && schedule.value !== item.value?.appointments?.[0]?.update_time
        ? { schedule: schedule.value }
        : {}
    const fields: (keyof Manuscript)[] =
      mode.value === '推荐区'
        ? ['bjlj', 'rdjx', 'hrlz', 'qljz']
        : mode.value === 'App 频道'
          ? ['app_channel']
          : chapter.value
            ? ['xtitle', 'body', 'sorting']
            : [
                'title',
                'author',
                'subtitle',
                'keywords',
                'sorting',
                'description',
                'body',
                'cover',
                'scode'
              ]
    const fieldsChanged = Object.fromEntries(
      fields.filter((k) => draft.value[k] !== item.value?.[k]).map((k) => [k, draft.value[k]])
    )
    if (mode.value === '编辑' && chapter.value) {
      const segmentChanges = (item.value?.proofSegments || [])
        .filter((part) => segmentDraft.value[part.index] !== part.text)
        .map((part) => [part.index, segmentDraft.value[part.index]])
      if (segmentChanges.length) fieldsChanged.segments = Object.fromEntries(segmentChanges)
    }
    return fieldsChanged
  })
  const dirty = computed(() => Object.keys(changes.value).length > 0)
  function resetDraft() {
    draft.value = { ...item.value }
    segmentDraft.value = Object.fromEntries(
      (item.value?.proofSegments || []).map((s) => [s.index, s.text])
    )
    topics.value = [...(item.value?.topics || [])]
    schedule.value = item.value?.appointments?.[0]?.update_time || ''
    assign.value = undefined
  }
  async function switchMode(next: string) {
    if (next === mode.value || busy.value) return
    if (messagePanel.value && !(await messagePanel.value.beforeLeave())) return
    if (dirty.value && !(await confirmAction('切换后未保存的修改会丢失，确定切换吗？', '放弃修改')))
      return
    resetDraft()
    mode.value = next
  }
  async function close(done: () => void) {
    if (!busy.value) {
      if (messagePanel.value && !(await messagePanel.value.beforeLeave())) return
      if (
        item.value &&
        dirty.value &&
        !(await confirmAction('存在尚未保存的内容，仍关闭？', '放弃修改'))
      )
        return
      clear()
      draft.value = {}
      segmentDraft.value = {}
      done()
    }
  }
  async function reload() {
    mode.value = '审阅'
    await load(path.value)
    resetDraft()
  }
  async function open(book: string | number, xid?: string | number) {
    if (busy.value) return
    op.value = undefined
    visible.value = true
    chapter.value = !!xid
    path.value = `/review/${book}${xid ? '/' + xid : ''}`
    await reload()
  }
  function refresh() {
    emit('saved')
    void reload()
  }
  async function submit(action: string, title: string) {
    const row = item.value
    if (!row || busy.value || !row.writable) return
    busy.value = true
    try {
      const label = `${row.xtitle || row.title} · #${row.xid || row.id}`
      const update = Object.values(actions).includes(action)
      const change = update ? { changes: changes.value } : {}
      const extra =
        (
          {
            approve: chapter.value ? ' 按提交时有效预约决定立即公开或等候发布。' : '',
            retire: ' 仅移出审稿队列，旧站状态置为未公开，保留正文、引用和全部业务记录。',
            restore: ' 未公开稿将回到待审。若旧站已另行处理，仅移除标记，不覆盖当前状态。',
            tags: ` 主栏目 ${row.scode} → ${draft.value.scode}；标签 ${row.tags || '无'} → ${draft.value.tags || '无'}。`,
            topics: ` 专题：${row.topics?.join('、') || '无'} → ${topics.value.join('、') || '无'}。`,
            assign: ` 责编：${row.ucode || '未分配'} → ${assign.value}。`,
            schedule: ` 预约时间改为 ${schedule.value}（北京时间）。`
          } as Record<string, string>
        )[action] ?? (update ? ` 本次将更新 ${Object.keys(changes.value).length} 项。` : '')
      const notice =
        action === 'promote' && row.uid > 4 ? '变更成功后，系统会通过站内信通知作者。' : ''
      if (!(await confirmAction(`${title}「${label}」？${extra}${notice}`))) return
      op.value = await sendCommand(path.value, { version: row.version, action, ...change })
      if (op.value.state === 'success') refresh()
    } finally {
      busy.value = false
    }
  }
  defineExpose({ open })
</script>
<style scoped>
  .editor-modes {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin: 12px 0 18px;
  }

  .editor-modes button {
    min-height: 44px;
    padding: 8px 14px;
    color: var(--el-text-color-regular);
    cursor: pointer;
    background: var(--el-fill-color-light);
    border-radius: 6px;
  }

  .editor-modes button[aria-pressed='true'] {
    color: var(--el-color-white);
    background: var(--el-color-primary);
  }

  .cover {
    width: 96px;
    max-height: 150px;
    margin: 8px 0;
    object-fit: contain;
  }

  .manuscript {
    padding: 16px 0 32px;
    font-size: 17px;
    line-height: 1.8;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
  }

  .synopsis {
    margin: 8px 0 16px;
    line-height: 1.8;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
  }

  .proof-segments {
    min-width: 0;
    padding: 12px;
    border: 1px solid var(--el-border-color-light);
    border-radius: 8px;
  }

  .proof-segments legend {
    padding-inline: 5px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  .zone-grid label {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 0;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
</style>
