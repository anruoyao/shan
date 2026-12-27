<template>
  <DeskPage
    ref="desk"
    title="渠道授权"
    book-link="/admin/channels"
    placeholder="书名、署名或最多 20 个作品编号"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    @query="fetchRows"
    @reset="channel = ''"
  >
    <template #header
      ><ElButton
        v-if="result?.writable"
        type="primary"
        plain
        :disabled="!selection.length"
        @click="open()"
        >批量变更 · {{ selection.length }}</ElButton
      ></template
    >
    <template #filters="{ search }"
      ><ElSelect v-model="channel" aria-label="授权渠道" @change="search"
        ><ElOption value="" label="全部渠道" /><ElOption
          v-for="c in options"
          :key="c.id"
          :value="String(c.id)"
          :label="c.name" /></ElSelect
    ></template>
    <ElAlert
      v-if="result && !options.length"
      type="warning"
      :closable="false"
      title="尚未核准本站渠道对照表。授权状态不可用，不代表未授权。"
    />
    <ElAlert
      v-else-if="result && !result.writable"
      type="info"
      :closable="false"
      title="当前只读。请核对原后台权限、作品归属和渠道写入开关。"
    />
    <div v-else-if="result" class="page-line"
      ><ElCheckbox :model-value="all" :disabled="!available.length" @change="selectPage"
        >仅选本页可操作作品</ElCheckbox
      ><span class="record-note">切换页面会清空选择</span></div
    >
    <article v-for="row in result?.records" :key="row.id" class="record desk-row">
      <div
        ><div class="record-actions"
          ><ElCheckbox
            v-if="row.manageable"
            :model-value="selection.includes(row.id)"
            @change="(v) => toggle(row.id, !!v)"
            :aria-label="`选择 ${row.title}`"
          /><strong class="record-title">{{ row.title }}</strong></div
        ><div class="record-note">#{{ row.id }} · {{ row.author || '未署名' }}</div></div
      >
      <div>{{ options.length ? names(row.grants) : '尚未核准' }}</div>
      <div class="record-actions"
        ><ElButton v-if="row.manageable" type="primary" plain @click="open(row)">编辑授权</ElButton
        ><span v-else class="record-note">只读</span></div
      >
    </article>
    <ElDrawer
      v-model="drawer"
      :title="single ? '单本 · 完整替换' : '批量 · 仅改所选渠道'"
      :size="compact ? '100%' : 'min(620px,94vw)'"
      :before-close="close"
      :close-on-click-modal="false"
    >
      <div class="shan-admin">
        <div v-if="!single" class="mb-4"
          ><ElRadioGroup v-model="action" :disabled="locked"
            ><ElRadioButton value="grant">增加授权</ElRadioButton
            ><ElRadioButton value="revoke">撤销授权</ElRadioButton></ElRadioGroup
          ></div
        >
        <p class="record-note">{{
          single
            ? '未勾选的已配置渠道将被取消。清空即全部撤销。'
            : '未选择的渠道不变，按作品逐项提交，部分失败不会自动重试。'
        }}</p>
        <ElCheckboxGroup v-model="selected" :disabled="locked"
          ><ElCheckbox v-for="c in options" :key="c.id" :value="c.id"
            >{{ c.name }} · {{ c.id }}</ElCheckbox
          ></ElCheckboxGroup
        >
        <article v-for="item in preview" :key="item.row.id" class="record">
          <h3 class="record-title">{{ item.row.title }} · #{{ item.row.id }}</h3>
          <p class="record-note">原值：{{ names(item.row.grants) }}</p>
          <p>{{ item.modified ? '改为：' + names(item.after) : '无变化 · 跳过' }}</p>
          <OperationResult v-if="outcomes[item.row.id]" v-model="outcomes[item.row.id]" />
        </article>
      </div>
      <template #footer
        ><ElButton :disabled="busy" @click="finish">{{ locked ? '完成并刷新' : '返回' }}</ElButton
        ><ElButton
          v-if="!locked || busy"
          type="primary"
          :disabled="!count"
          :loading="busy"
          @click="submit"
          >确认变更 {{ count }} 本</ElButton
        ></template
      >
    </ElDrawer>
  </DeskPage>
</template>
<script setup lang="ts">
  import type { V2Page } from '@/api/admin-v2'
  import { confirmAction, sendCommand, useConsoleQuery, type OpResult } from '@/api/console'
  import DeskPage from '../DeskPage.vue'
  import OperationResult from '../OperationResult.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  defineOptions({ name: 'AdminChannels' })
  interface Book {
    id: number
    title: string
    author: string
    grants: number[]
    version: string
    manageable: boolean
  }
  const { compact } = useConsoleLayout()
  const desk = ref<InstanceType<typeof DeskPage>>()
  const { result, loading, failure, load } = useConsoleQuery<
    V2Page<Book> & { channels: Record<string, string>; writable: boolean }
  >()
  const channel = ref(''),
    selection = ref<number[]>([]),
    selected = ref<number[]>([]),
    targets = ref<Book[]>([]),
    action = ref('replace')
  const drawer = ref(false),
    busy = ref(false),
    outcomes = ref<Record<number, OpResult>>({})
  const locked = computed(() => busy.value || !!Object.keys(outcomes.value).length)
  const options = computed(() =>
    Object.entries(result.value?.channels ?? {}).map(([id, name]) => ({ id: Number(id), name }))
  )
  const available = computed(() => result.value?.records.filter((b) => b.manageable) ?? [])
  const all = computed(
    () => !!available.value.length && selection.value.length === available.value.length
  )
  const single = computed(() => action.value === 'replace')
  const names = (ids: number[]) =>
    ids.map((id) => result.value?.channels[String(id)] ?? '#' + id).join('、') || '无授权'
  function fetchRows(params: object) {
    selection.value = []
    void load('/channels', { ...params, channel: channel.value })
  }
  function selectPage() {
    selection.value = all.value ? [] : available.value.map((r) => r.id)
  }
  function toggle(id: number, on: boolean) {
    selection.value = on ? [...selection.value, id] : selection.value.filter((v) => v !== id)
  }
  function open(row?: Book) {
    targets.value = row ? [row] : available.value.filter((r) => selection.value.includes(r.id))
    selected.value = row ? [...row.grants] : []
    action.value = row ? 'replace' : 'grant'
    outcomes.value = {}
    drawer.value = true
  }
  const preview = computed(() =>
    targets.value.map((row) => {
      const after = options.value
        .map((o) => o.id)
        .filter((id) =>
          single.value
            ? selected.value.includes(id)
            : selected.value.includes(id)
              ? action.value === 'grant'
              : row.grants.includes(id)
        )
      return {
        row,
        after,
        modified: row.grants.length !== after.length || row.grants.some((id) => !after.includes(id))
      }
    })
  )
  const count = computed(() => preview.value.filter((p) => p.modified).length)
  function close(done: () => void) {
    if (!busy.value) {
      if (locked.value) desk.value?.refresh()
      done()
    }
  }
  function finish() {
    close(() => (drawer.value = false))
  }
  async function submit() {
    if (locked.value || !count.value) return
    busy.value = true
    try {
      const items = preview.value.filter((p) => p.modified)
      if (
        !(await confirmAction(
          `请核对原值和目标值。${single.value ? '完整替换' : action.value === 'grant' ? '新增' : '撤销'} ${items.length} 本作品的渠道授权？${single.value && !selected.value.length ? '将取消全部已配置渠道。' : ''}`
        ))
      )
        return
      for (const { row } of items) {
        const out = await sendCommand(`/channels/${row.id}`, {
          action: action.value,
          channels: [...selected.value],
          version: row.version
        })
        outcomes.value[row.id] = out
        if (out.state === 'pending') {
          ElMessage.warning('一项结果待确认，后续未提交。')
          break
        }
      }
    } finally {
      busy.value = false
    }
  }
</script>
