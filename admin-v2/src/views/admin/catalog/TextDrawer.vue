<template>
  <ElDrawer
    v-model="visible"
    :title="heading"
    :size="compact ? '100%' : '680px'"
    :before-close="close"
    :close-on-click-modal="false"
    @closed="emit('closed')"
  >
    <section class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" type="error" :closable="false" :title="failure" />
      <template v-if="result">
        <p v-if="id" class="record-note"
          >{{ result.category }} · #{{ id }} · {{ result.status ? '已发布' : '未发布' }}</p
        >
        <ElAlert
          v-if="id && result.status && !copy"
          :closable="false"
          type="warning"
          title="修改已发布页面会直接影响前台展示。"
        />
        <p v-else class="record-note"
          >只保存普通文本。新稿和副本均不发布，不复制扩展资料和访问条件。</p
        >
        <ElForm label-position="top" :disabled="locked" @submit.prevent>
          <ElFormItem v-if="!id" label="所属栏目" required>
            <ElSelect v-model="category" filterable placeholder="选择已启用、无扩展的普通栏目">
              <ElOption
                v-for="entry in result.categories"
                :key="entry.scode"
                :value="Number(entry.scode)"
                :label="`${entry.name} · ${entry.acode} #${entry.scode}`"
              />
            </ElSelect>
            <p v-if="!result.categories?.length" class="record-note"
              >没有符合条件的栏目。小说请前往作品管理。</p
            >
          </ElFormItem>
          <ElFormItem v-if="!id && result.actions.includes('batch')" label="多篇录入">
            <ElSwitch v-model="batch" active-text="按清单建稿" />
          </ElFormItem>
          <template v-if="batch">
            <ElFormItem label="每行一篇：网址名 | 标题 | 一段正文（最多 20 篇）" required>
              <ElInput
                v-model="lines"
                type="textarea"
                :rows="8"
                placeholder="spring-news | 春季活动 | 本期活动说明"
              />
            </ElFormItem>
            <p class="record-note">提交前逐行预览。分别登记操作号，遇未决即停止。</p>
          </template>
          <template v-else>
            <ElFormItem label="标题" required
              ><ElInput v-model="fields.title" maxlength="255"
            /></ElFormItem>
            <ElFormItem v-if="!id || copy" label="唯一网址名" required
              ><ElInput
                v-model.trim="slug"
                maxlength="80"
                placeholder="如 spring-news，保存后不能修改"
            /></ElFormItem>
            <ElFormItem label="正文" required
              ><ElInput
                v-model="fields.body"
                type="textarea"
                :autosize="{ minRows: 9, maxRows: 20 }"
                maxlength="14000"
                show-word-limit
            /></ElFormItem>
            <ElFormItem label="关键词"
              ><ElInput v-model="fields.keywords" maxlength="200"
            /></ElFormItem>
            <ElFormItem label="简介"
              ><ElInput v-model="fields.description" type="textarea" maxlength="500"
            /></ElFormItem>
          </template>
          <ElFormItem label="排序"
            ><ElInput v-model="fields.sorting" inputmode="numeric" maxlength="10"
          /></ElFormItem>
        </ElForm>
        <article v-for="(draft, i) in preview" :key="i" class="record">
          <strong>{{ i + 1 }}. {{ draft.fields.title }}</strong> · {{ draft.slug }}
          <p>{{ draft.fields.body }}</p>
          <OperationResult v-if="outcomes[i]" v-model="outcomes[i]" @success="emit('refresh')" />
        </article>
        <OperationResult v-model="outcome" @success="emit('refresh')" />
      </template>
    </section>
    <template #footer>
      <div class="record-actions">
        <ElButton :disabled="busy" @click="close(() => (visible = false))">返回</ElButton>
        <ElButton
          v-if="id && !copy && result?.actions.includes('publish')"
          :disabled="locked || changed"
          @click="submit('publish')"
          >{{ result.status ? '撤下' : '发布' }}</ElButton
        >
        <ElButton
          v-if="id && result?.actions.includes('copy')"
          :disabled="locked"
          @click="copy = !copy"
          >{{ copy ? '返回原稿' : '另存新稿' }}</ElButton
        >
        <ElButton
          v-if="result && (!id || copy || !result.status || result.actions.includes('publish'))"
          type="primary"
          :disabled="locked || (!id && !category) || (!!id && !copy && !changed)"
          :loading="busy"
          @click="submit('save')"
          >{{ batch ? '确认清单' : id && !copy ? '保存修改' : '保存为新稿' }}</ElButton
        >
        <ElButton v-if="busy && batch" @click="stop = true">停止后续提交</ElButton>
      </div>
    </template>
  </ElDrawer>
</template>
<script setup lang="ts">
  import { confirmAction, sendCommand, useConsoleQuery, type OpResult } from '@/api/console'
  import OperationResult from '../OperationResult.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  const props = defineProps<{ kind: string; id: number }>()
  const emit = defineEmits<{ closed: []; refresh: [] }>()
  const { compact } = useConsoleLayout()
  const blank = { title: '', body: '', keywords: '', description: '', sorting: '255' }
  type Detail = {
    actions: string[]
    version: string
    category?: string
    status?: number
    fields?: typeof blank
    categories?: Array<{ scode: number; acode: string; name: string }>
  }
  const { load, result, loading, failure } = useConsoleQuery<Detail>()
  const path = `/cms/${props.kind}/${props.id}`
  const visible = ref(true),
    copy = ref(false),
    busy = ref(false),
    batch = ref(false),
    lines = ref(''),
    slug = ref(''),
    category = ref<number>(),
    stop = ref(false)
  const fields = reactive({ ...blank }),
    outcome = ref<OpResult>(),
    outcomes = ref<OpResult[]>([])
  const locked = computed(
    () =>
      busy.value ||
      outcomes.value.length > 0 ||
      (!!outcome.value && outcome.value.state !== 'failed')
  )
  const heading = computed(() =>
    copy.value
      ? '新建副本'
      : props.kind === 'pages'
        ? '校对单页'
        : props.id
          ? '校对文章'
          : '新建文章'
  )
  const changed = computed(() =>
    Object.entries(fields).some(([k, v]) => v !== result.value?.fields?.[k as keyof typeof blank])
  )
  const preview = computed(() =>
    batch.value
      ? lines.value
          .trim()
          .split(/\r?\n/)
          .filter((x) => x.trim())
          .slice(0, 21)
          .map((line) => {
            const [name = '', title = '', ...body] = line.split('|').map((x) => x.trim())
            return {
              slug: name,
              fields: { ...blank, sorting: fields.sorting, title, body: body.join('|') }
            }
          })
      : []
  )
  onMounted(async () => {
    await load(path)
    if (result.value?.fields) Object.assign(fields, result.value.fields)
  })
  onBeforeUnmount(() => {
    stop.value = true
  })
  onDeactivated(() => {
    stop.value = true
  })
  async function close(done: () => void) {
    if (busy.value) return
    if (
      [outcome.value, ...outcomes.value].some((x) => x?.state === 'pending') &&
      !(await confirmAction('请保留操作号，核实结果前不要重试。', '退出复核？'))
    )
      return
    done()
  }
  async function submit(action: 'save' | 'publish') {
    const original = result.value
    if (locked.value || !original || (!props.id && !category.value)) return
    const version = original.version
    const drafts = preview.value
    if (
      batch.value &&
      (!drafts.length ||
        drafts.length > 20 ||
        new Set(drafts.map((d) => d.slug)).size !== drafts.length ||
        drafts.some(
          (d) => !d.fields.title || !d.fields.body || !/^[a-z][a-z0-9-]{1,79}$/.test(d.slug)
        ))
    )
      return ElMessage.warning('请检查清单行数、网址名、重复项及正文。')
    if (action === 'publish' && changed.value)
      return ElMessage.warning('请先保存正文，再单独发布。')
    busy.value = true
    try {
      const question =
        action === 'publish'
          ? `${original.status ? '撤下' : '发布'}「${fields.title}」`
          : batch.value
            ? `分别为 ${drafts.length} 行创建未发布的草稿`
            : `${heading.value}「${fields.title}」${copy.value || !props.id ? '（不发布）' : ''}`
      if (!(await confirmAction(`${question}？`))) return
      if (batch.value) {
        for (const draft of drafts) {
          if (stop.value) break
          const item = await sendCommand(path, {
            ...draft,
            action: 'batch',
            category: category.value,
            version
          })
          outcomes.value.push(item)
          if (item.state === 'pending') break
        }
        emit('refresh')
        return
      }
      const data =
        action === 'publish'
          ? { action, status: original.status ? 0 : 1 }
          : {
              fields,
              ...(copy.value
                ? { action: 'copy', slug: slug.value }
                : props.id
                  ? { action: 'edit' }
                  : { action: 'create', slug: slug.value, category: category.value })
            }
      outcome.value = await sendCommand(path, { ...data, version })
      if (outcome.value.state === 'success') emit('refresh')
    } finally {
      busy.value = false
    }
  }
</script>
