<template>
  <section class="shan-admin resources">
    <header class="page-line"
      ><h1>{{ title }}</h1>
      <ElSelect
        v-if="items.length > 1"
        v-model="code"
        aria-label="切换管理内容"
        :disabled="busy || op?.state === 'pending'"
        class="compact-picker"
      >
        <ElOption v-for="item in items" :key="item.code" :value="item.code" :label="item.title" />
      </ElSelect>
    </header>
    <ElAlert v-if="nav.failure.value" type="error" :title="nav.failure.value" :closable="false"
      ><ElButton @click="init">重新加载</ElButton></ElAlert
    >
    <ElEmpty v-else-if="!nav.loading.value && !items.length" description="当前账号无可用的管理项" />
    <div v-else-if="code" class="resource-content">
      <nav v-if="items.length > 1" aria-label="管理内容">
        <button
          v-for="item in items"
          :key="item.code"
          type="button"
          :disabled="busy || op?.state === 'pending'"
          :aria-current="item.code === code ? 'page' : undefined"
          @click="code = item.code"
          >{{ item.title }}</button
        >
      </nav>
      <div class="resource-body">
        <WapPanel v-if="code === 'search'" :category="0" />
        <ParameterPanel v-else-if="code === 'parameters'" />
        <DeskPage
          v-else
          ref="desk"
          :key="code"
          :title="currentTitle"
          :loading="loading"
          :failure="failure"
          :total="result?.total"
          :hide-search="single"
          placeholder="编号或关键字"
          @query="query"
          @reset="node = ''"
        >
          <template #filters="{ search }">
            <ElSelect
              v-if="hierarchy"
              v-model="node"
              clearable
              filterable
              placeholder="按层级定位"
              aria-label="按层级定位"
              @change="search"
            >
              <ElOption
                v-for="entry in tree"
                :key="entry.scode"
                :value="String(entry.scode)"
                :label="nodeTitle(entry)"
              />
            </ElSelect>
          </template>
          <template #header>
            <ElButton
              v-if="result?.textTools.includes('create')"
              type="primary"
              :disabled="blocked"
              @click="textId = 0"
              >新建文章</ElButton
            >
            <ElButton
              v-if="result?.creative.includes('add')"
              type="primary"
              :disabled="blocked"
              @click="adId = 0"
              >新建图片广告</ElButton
            >
            <ElButton
              v-if="result?.actions.includes('create')"
              type="primary"
              :disabled="blocked"
              @click="open()"
              >{{ code === 'categories' ? '新建小说栏目' : '新增' + currentTitle }}</ElButton
            ></template
          >
          <p class="record-note">{{ result?.note }}</p>
          <p
            v-if="
              result &&
              !result.actions.length &&
              !result.textTools.length &&
              !result.creative.length
            "
            class="record-note"
            >只读视图 · 维护操作需旧后台联动授权和对应的写入开关。</p
          >
          <OperationResult v-if="!dialog" v-model="op" @success="desk?.refresh()" />
          <RulePanel
            v-if="result && ['keywords', 'replace', 'links-in-text'].includes(code)"
            :kind="code"
            :items="result.records"
            :areas="result.areas"
            :create="result.actions.includes('create')"
            @refresh="desk?.refresh()"
          />
          <article v-for="row in result?.records" :key="row.id" class="record">
            <div class="record-head">
              <h2 class="record-title">{{ headline(row) }}</h2
              ><span class="record-note">#{{ row.id }} {{ row.area }}</span>
            </div>
            <dl v-if="single" class="desk-field info-grid">
              <template v-for="f in result?.fields" :key="f.key"
                ><dt>{{ f.title }}</dt
                ><dd>{{ format(row, f) }}</dd></template
              >
            </dl>
            <template v-else>
              <div class="record-actions record-note">
                <span v-for="f in summary" :key="f.key">{{ f.title }}：{{ format(row, f) }}</span>
              </div>
              <details v-if="result && result.fields.length > 4"
                ><summary>全部字段</summary
                ><dl class="desk-field info-grid">
                  <template v-for="f in result.fields" :key="f.key"
                    ><dt>{{ f.title }}</dt
                    ><dd>{{ format(row, f) }}</dd></template
                  >
                </dl></details
              >
            </template>
            <div class="record-actions">
              <ElButton
                v-if="result?.textTools.includes('edit')"
                plain
                type="primary"
                :disabled="blocked"
                @click="textId = row.id"
                >校对与发布</ElButton
              >
              <ElButton v-if="result?.submissions" :disabled="blocked" @click="formId = row.id"
                >提交记录</ElButton
              >
              <ElButton
                v-if="result?.creative.includes('edit')"
                :disabled="blocked"
                @click="adId = row.id"
                >图片内容</ElButton
              >
              <img
                v-if="previewImage(row)"
                :src="previewImage(row)"
                :alt="headline(row)"
                loading="lazy"
                class="asset-preview"
              />
              <ElButton
                v-if="canEdit(row)"
                :disabled="blocked"
                plain
                type="primary"
                @click="open(row)"
                >编辑</ElButton
              >
              <ElButton
                v-if="
                  code === 'categories' &&
                  row.values.mcode === '18' &&
                  row.values.status === '1' &&
                  permits('books.read')
                "
                :disabled="blocked"
                @click="category = Number(row.values.scode)"
                >WAP 推荐位</ElButton
              >
              <ElButton
                v-if="
                  (code === 'topics' || (code === 'categories' && row.values.mcode === '18')) &&
                  permits('books.read')
                "
                :disabled="blocked"
                @click="browseBooks(row)"
                >查看作品</ElButton
              >
              <ElButton
                v-if="canRemove(row)"
                :disabled="blocked"
                type="danger"
                text
                @click="remove(row)"
                >删除</ElButton
              >
            </div>
          </article>
        </DeskPage>
      </div>
    </div>
    <TextDrawer
      v-if="textId !== undefined"
      :id="textId"
      :kind="code"
      @closed="textId = undefined"
      @refresh="desk?.refresh()"
    />
    <PlacementDrawer
      v-if="adId !== undefined"
      :id="adId"
      :remove="!!result?.creative.includes('del')"
      @closed="adId = undefined"
      @refresh="desk?.refresh()"
    />
    <SubmissionDrawer v-if="formId" :id="formId" @closed="formId = undefined" />
    <ElDrawer
      :model-value="category > 0"
      title="WAP 分类推荐"
      :size="compact ? '100%' : '620px'"
      destroy-on-close
      :close-on-click-modal="false"
      @close="category = 0"
    >
      <WapPanel v-if="category" :category="category" />
    </ElDrawer>
    <ElDrawer
      v-model="dialog"
      :title="(selected ? '编辑' : '新增') + currentTitle"
      :size="compact ? '100%' : '560px'"
      :close-on-click-modal="false"
      :before-close="closeForm"
      destroy-on-close
    >
      <p class="record-note mb-4">{{ result?.note }}</p>
      <ElForm label-position="top" :disabled="blocked" @submit.prevent="save">
        <ElFormItem v-if="!selected && result?.areas.length" label="所属区域"
          ><ElSelect v-model="area" @change="resetParent"
            ><ElOption v-for="a in result.areas" :key="a" :value="a" :label="a" /></ElSelect
        ></ElFormItem>
        <template v-if="hierarchy && !selected">
          <ElFormItem label="上级"
            ><ElSelect v-model="form.pcode" filterable>
              <ElOption value="0" label="无 · 根节点" />
              <ElOption
                v-for="entry in parents"
                :key="entry.scode"
                :value="String(entry.scode)"
                :label="nodeTitle(entry)"
              /> </ElSelect
          ></ElFormItem>
          <ElFormItem v-if="code === 'categories'" label="模板与访问条件参照" required
            ><ElSelect v-model="form.source" filterable>
              <ElOption
                v-for="entry in parents"
                :key="entry.scode"
                :value="String(entry.scode)"
                :label="nodeTitle(entry)"
              /> </ElSelect
          ></ElFormItem>
        </template>
        <ElFormItem
          v-for="field in displayFields"
          :key="field.key"
          :label="field.title"
          :required="field.required"
        >
          <ElSelect v-if="field.kind === 'labelType'" v-model="form.type">
            <ElOption label="单行文本" value="1" /><ElOption label="开关" value="6" /><ElOption
              label="多行文字"
              value="7"
            />
          </ElSelect>
          <ElSwitch
            v-else-if="
              field.kind === 'switch' || (code === 'labels' && selected?.values.type === '6')
            "
            v-model="form[field.key]"
            active-value="1"
            inactive-value="0"
            active-text="开启"
            inactive-text="关闭"
          />
          <ElInput
            v-else-if="field.kind === 'memo'"
            v-model="form[field.key]"
            type="textarea"
            :autosize="{ minRows: 3, maxRows: 10 }"
            show-word-limit
            :maxlength="field.max"
          />
          <ElInput
            v-else
            v-model="form[field.key]"
            :inputmode="['positive', 'number'].includes(field.kind) ? 'numeric' : 'text'"
            :placeholder="hint[field.kind]"
            :maxlength="field.max || 10"
          />
          <MediaPicker
            v-if="field.kind === 'image' && permits('media.read')"
            v-model="form[field.key]"
          />
        </ElFormItem>
        <p v-if="selected?.locked.length" class="record-note">受保护的历史值将原样保留。</p>
      </ElForm>
      <OperationResult v-if="dialog" v-model="op" @success="saved" />
      <template #footer
        ><div class="record-actions"
          ><ElButton :disabled="busy" @click="dialog = false">返回</ElButton
          ><ElButton
            type="primary"
            :loading="busy"
            :disabled="blocked || !delta.length"
            @click="save"
            >核对并保存</ElButton
          ></div
        ></template
      >
    </ElDrawer>
  </section>
</template>
<script setup lang="ts">
  import MediaPicker from '../media/MediaPicker.vue'
  import {
    type OpResult,
    confirmAction,
    permits,
    sendCommand,
    useConsoleQuery
  } from '@/api/console'
  import DeskPage from '../DeskPage.vue'
  import OperationResult from '../OperationResult.vue'
  import WapPanel from './WapPanel.vue'
  import ParameterPanel from './ParameterPanel.vue'
  import PlacementDrawer from './PlacementDrawer.vue'
  import SubmissionDrawer from './SubmissionDrawer.vue'
  import TextDrawer from './TextDrawer.vue'
  import RulePanel from './RulePanel.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  import { useRouter } from 'vue-router'
  type Resource = { code: string; title: string; group: string }
  type Node = {
    scode: number
    name: string
    depth: number
    acode?: string
    mcode?: string
    status: number
  }
  type Field = { key: string; title: string; kind: string; max: number; required: boolean }
  type Row = {
    id: number
    area?: string
    values: Record<string, string>
    version: string
    locked: string[]
  }
  type Page = {
    fields: Field[]
    records: Row[]
    total: number
    note: string
    actions: string[]
    creative: string[]
    textTools: string[]
    submissions: boolean
    areas: string[]
    tree: Node[]
  }
  const props = defineProps<{ title: string; groups: string[] }>()
  const nav = useConsoleQuery<Resource[]>()
  const { compact } = useConsoleLayout()
  const { result, failure, loading, load, clear } = useConsoleQuery<Page>()
  const desk = ref<InstanceType<typeof DeskPage>>()
  const textId = ref<number>(),
    adId = ref<number>(),
    formId = ref<number>()
  const items = computed(() =>
    (nav.result.value || []).filter((i) => props.groups.includes(i.group))
  )
  const code = ref(''),
    category = ref(0),
    dialog = ref(false),
    busy = ref(false),
    op = ref<OpResult>(),
    area = ref('')
  const selected = ref<Row>(),
    form = ref<Record<string, string>>({})
  const router = useRouter()
  const hierarchy = computed(() => ['categories', 'topics'].includes(code.value))
  const tree = shallowRef<Node[]>([]),
    node = ref('')
  const parents = computed(() =>
    tree.value.filter((t) =>
      code.value === 'categories'
        ? t.mcode === '18' && t.acode === area.value && t.status === 1
        : !t.depth
    )
  )
  const nodeTitle = (t: Node) =>
    `${'└ '.repeat(Math.min(4, t.depth))}${t.name} #${t.scode}${t.status === 0 ? ' · 停用' : ''}`
  function resetParent() {
    form.value.pcode = '0'
    form.value.source = ''
  }
  function browseBooks(row: Row) {
    const query =
      code.value === 'topics' ? { topic: String(row.id) } : { category: row.values.scode }
    void router.push({ path: '/admin/books', query })
  }
  function closeForm(done: () => void) {
    if (!busy.value) done()
  }
  const currentTitle = computed(
    () => items.value.find((i) => i.code === code.value)?.title || props.title
  )
  const single = computed(() => ['site', 'company'].includes(code.value))
  const summary = computed(() => result.value?.fields.slice(1, 4) || [])
  const blocked = computed(() => busy.value || op.value?.state === 'pending')
  const allowed = (row?: Row) =>
    result.value?.fields.filter((f) => f.kind !== 'readonly' && !row?.locked.includes(f.key)) || []
  const canEdit = (row: Row) => result.value?.actions.includes('edit') && allowed(row).length > 0
  function canRemove(row: Row) {
    if (!result.value?.actions.includes('delete')) return false
    if (code.value === 'types') return row.id >= 7
    if (code.value === 'app')
      return row.values.status === '0' && (row.values.force_update !== '1' || permits('app.force'))
    if (code.value === 'promotion') return row.values.status === '0' && row.values.visits === '0'
    return code.value !== 'topics' || row.values.status === '0'
  }
  const editable = computed<Field[]>(() => {
    const required = (key: string, title: string, max = 30, kind = 'text') => ({
      key,
      title,
      max,
      kind,
      required: true
    })
    if (!selected.value && code.value === 'labels')
      return [
        required('name', '标识（小写字母开头）', 20),
        required('description', '说明'),
        required('type', '类型', 1, 'labelType')
      ]
    if (!selected.value && code.value === 'types')
      return [
        required('name', '类型名称'),
        required('tcode', '类型编码', 20),
        required('item', '类型项'),
        required('value', '项值', 20),
        required('sorting', '排序', 10, 'number')
      ]
    if (!hierarchy.value || selected.value) return allowed(selected.value)
    return [
      { key: 'name', title: '名称', kind: 'text', max: 100, required: true },
      { key: 'filename', title: '唯一网址名', kind: 'slug', max: 30, required: true },
      { key: 'pcode', title: '上级', kind: 'parent', max: 8, required: true },
      ...(code.value === 'categories'
        ? [{ key: 'source', title: '参照栏目', kind: 'parent', max: 8, required: true }]
        : [])
    ]
  })
  const displayFields = computed(() => editable.value.filter((f) => f.kind !== 'parent'))
  const delta = computed(() =>
    editable.value.filter((f) => form.value[f.key] !== selected.value?.values[f.key])
  )
  const hint: Record<string, string> = {
    image: '站内图片，如 /static/upload/cover.jpg',
    slug: '2–30 位小写字母、数字、短横线，字母开头',
    link: 'https://… 或站内路径 /…',
    download: '核准主机的 HTTPS 地址',
    positive: '请输入正整数',
    number: '请输入非负整数'
  }
  const headline = (row: Row) => row.values[result.value?.fields[0].key || ''] || '未填标题'
  function previewImage(row: Row) {
    const value =
      code.value === 'slides' ? row.values.pic : code.value === 'links' ? row.values.logo : ''
    return /^\/(static|uploads?)\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+\.(?:jpe?g|webp|png|gif)$/i.test(
      value
    )
      ? value
      : undefined
  }
  function format(row: Row, f: Field) {
    const value = row.values[f.key]
    if (f.kind === 'switch' || f.key === 'status')
      return value === '1' ? '开启' : value === '0' ? '关闭' : value
    if (f.key === 'adtype') return value === '1' ? '电脑端' : '手机端'
    return value || '—'
  }
  async function init() {
    await nav.load('/catalog')
    code.value = items.value[0]?.code || ''
  }
  onMounted(init)
  watch(code, () => {
    clear()
    tree.value = []
    node.value = ''
    op.value = undefined
    selected.value = undefined
    textId.value = adId.value = formId.value = undefined
    dialog.value = false
    category.value = 0
  })
  async function query(params: object) {
    await load('/catalog/' + code.value, { ...params, node: node.value })
    if (result.value) tree.value = result.value.tree
  }
  function open(row?: Row) {
    selected.value = row
    op.value = undefined
    area.value = row?.area || result.value?.areas[0] || ''
    const defaults: Record<string, string> = {
      type: '1',
      pcode: '0',
      sorting: '255',
      gid: '1',
      status: '0',
      force_update: '0'
    }
    form.value = Object.fromEntries(
      editable.value.map((f) => [f.key, row?.values[f.key] ?? defaults[f.key] ?? ''])
    )
    dialog.value = true
  }
  function saved() {
    dialog.value = false
    desk.value?.refresh()
  }
  async function save() {
    if (blocked.value || !delta.value.length) return
    busy.value = true
    try {
      const row = selected.value
      const forceConfirmed =
        code.value === 'app' &&
        (row?.values.force_update === '1' || form.value.force_update === '1')
      if (
        forceConfirmed &&
        !(await confirmAction(
          '此版本关联强制更新。变更可能影响所有旧版本客户端，请先核对安装包和发布范围。',
          '确认强制更新影响'
        ))
      )
        return
      if (
        !(await confirmAction(
          `${row ? '更新 #' + row.id : '新增'} ${currentTitle.value}：${delta.value.map((f) => f.title).join('、')}？`
        ))
      )
        return
      const fields = Object.fromEntries(delta.value.map((f) => [f.key, form.value[f.key]]))
      op.value = await sendCommand(`/catalog/${code.value}/${row?.id || 0}`, {
        action: row ? 'edit' : 'create',
        version: row?.version,
        fields,
        area: area.value,
        forceConfirmed
      })
      if (op.value.state === 'success') saved()
    } finally {
      busy.value = false
    }
  }
  async function remove(row: Row) {
    if (blocked.value || !canRemove(row)) return
    busy.value = true
    try {
      const forceConfirmed = code.value === 'app' && row.values.force_update === '1'
      if (
        forceConfirmed &&
        !(await confirmAction(
          '这是已停用的强制更新版本。请确认不再需要将这条版本记录用于回退。',
          '核对强制更新版本'
        ))
      )
        return
      if (
        !(await confirmAction(
          `删除${currentTitle.value} #${row.id}「${headline(row)}」？仅删除这条记录，此操作不可撤销。`
        ))
      )
        return
      op.value = await sendCommand(`/catalog/${code.value}/${row.id}`, {
        action: 'delete',
        forceConfirmed,
        version: row.version
      })
      if (op.value.state === 'success') desk.value?.search()
    } finally {
      busy.value = false
    }
  }
</script>
<style scoped lang="scss">
  .asset-preview {
    max-width: min(210px, 100%);
    max-height: 85px;
    object-fit: contain;
  }
  .resource-content {
    display: flex;
    align-items: flex-start;
    gap: 18px;
  }
  .resource-body {
    flex: 1;
    min-width: 0;
  }
  .compact-picker {
    width: min(215px, 100%);
  }
  nav {
    width: 155px;
    flex-shrink: 0;
    display: grid;
    gap: 4px;
    button {
      text-align: left;
      cursor: pointer;
      border: none;
      border-radius: 6px;
      padding: 13px 12px;
      background: transparent;
      color: var(--el-text-color-regular);
      font-size: 14px;
      line-height: 1.45;
    }
    button[aria-current],
    button:hover {
      background: var(--el-color-primary-light-9);
      color: var(--el-color-primary);
    }
  }
  .info-grid {
    max-width: 850px;
    line-height: 1.7;
    white-space: pre-wrap;
    margin-top: 8px;
  }
  @media (width >= 1000px) {
    .compact-picker {
      display: none;
    }
  }
  @media (width < 1000px) {
    nav {
      display: none;
    }
  }
  @media (width < 480px) {
    .info-grid {
      grid-template-columns: 1fr;
      gap: 5px;
    }
    .info-grid dd {
      margin-bottom: 10px;
    }
  }
</style>
