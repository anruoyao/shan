<template>
  <details>
    <summary>试算本页规则{{ create ? ' · 批量新增' : '' }}</summary>
    <p class="record-note"
      >只在浏览器检查本页匹配项，不执行替换或请求网址。多个词组按规则编号倒序列出，实际随机结果由旧站决定。</p
    >
    <ElInput
      v-model="sample"
      type="textarea"
      :rows="3"
      maxlength="2000"
      placeholder="输入待核对的句子"
    />
    <template v-if="sample">
      <p v-if="!hits.length" class="record-note">未匹配本页规则</p>
      <p v-for="entry in hits" :key="entry.id" class="record-note"
        >#{{ entry.id }} {{ entry.terms.join('、') }} → {{ entry.target }}</p
      >
    </template>
    <ElButton v-if="create" class="mt-3" plain type="primary" @click="shown = true"
      >批量新增</ElButton
    >
  </details>
  <ElDrawer
    v-model="shown"
    title="批量新增规则"
    :size="compact ? '100%' : '580px'"
    :before-close="close"
    :close-on-click-modal="false"
  >
    <section class="shan-admin">
      <p class="record-note"
        >每行一条，最多 20 条。{{
          format
        }}
        保存即生效，不重写历史内容。请检查现有规则，避免重复添加。</p
      >
      <ElSelect v-if="areas.length" v-model="area" placeholder="所属区域" :disabled="locked"
        ><ElOption v-for="a in areas" :key="a" :label="a" :value="a"
      /></ElSelect>
      <ElInput
        v-model="lines"
        :disabled="locked"
        type="textarea"
        :rows="7"
        maxlength="6200"
        :placeholder="format"
      />
      <article v-for="(row, i) in rows" :key="i" class="record">
        <p>{{ i + 1 }}. {{ row.join(' → ') }}</p>
        <span v-if="!busy && results.length && !results[i]" class="record-note">未提交</span>
        <OperationResult v-if="results[i]" v-model="results[i]" @success="emit('refresh')" />
      </article>
    </section>
    <template #footer
      ><div class="record-actions">
        <ElButton v-if="busy" @click="stop = true">停止后续提交</ElButton>
        <ElButton v-else @click="close(() => (shown = false))">返回</ElButton>
        <ElButton type="primary" :disabled="locked || !valid" @click="submit"
          >确认新增 {{ rows.length }} 条</ElButton
        >
      </div></template
    >
  </ElDrawer>
</template>
<script setup lang="ts">
  import { useConsoleLayout } from '../useConsoleLayout'
  import OperationResult from '../OperationResult.vue'
  import { confirmAction, sendCommand, type OpResult } from '@/api/console'
  const props = defineProps<{
    kind: string
    items: Array<{ id: number; values: Record<string, string> }>
    areas: string[]
    create: boolean
  }>()
  const emit = defineEmits<{ refresh: [] }>()
  const { compact } = useConsoleLayout()
  const sample = ref(''),
    lines = ref(''),
    shown = ref(false),
    area = ref(props.areas[0] || ''),
    busy = ref(false),
    stop = ref(false),
    results = ref<OpResult[]>([])
  const format = computed(() =>
    props.kind === 'keywords'
      ? '同义词1，同义词2'
      : props.kind === 'replace'
        ? '匹配词 | 替换词'
        : '关键词 | HTTPS 或站内地址'
  )
  const hits = computed(() =>
    props.items
      .map(({ id, values: v }) => ({
        id,
        terms: (v.key || v.key1 || v.name || '')
          .split(',')
          .filter((x) => x && sample.value.includes(x)),
        target: v.key || v.key2 || v.link
      }))
      .filter((x) => x.terms.length)
      .sort((a, b) => b.id - a.id)
  )
  const rows = computed(() =>
    lines.value
      .split(/\r?\n/)
      .filter((x) => x.trim())
      .slice(0, 21)
      .map((x) => x.split('|').map((s) => s.trim()))
  )
  const valid = computed(
    () =>
      rows.value.length > 0 &&
      rows.value.length <= 20 &&
      rows.value.every(
        (x) => x.length === (props.kind === 'keywords' ? 1 : 2) && x.every(Boolean)
      ) &&
      new Set(rows.value.map((x) => x[0])).size === rows.value.length
  )
  const locked = computed(() => busy.value || results.value.length > 0)
  onBeforeUnmount(() => {
    stop.value = true
  })
  onDeactivated(() => {
    stop.value = true
  })
  async function close(done: () => void) {
    if (busy.value) return
    if (
      results.value.some((r) => r.state === 'pending') &&
      !(await confirmAction('请先保留操作号，核实前不要再次添加。', '结束本次操作？'))
    )
      return
    done()
    if (results.value.length) emit('refresh')
  }
  async function submit() {
    if (locked.value || !valid.value) return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `将按顺序提交 ${rows.value.length} 条规则，逐条生效，结果未决时停止。`
        ))
      )
        return
      for (const [key, val] of rows.value) {
        if (stop.value) break
        const fields =
          props.kind === 'keywords'
            ? { key }
            : props.kind === 'replace'
              ? { key1: key, key2: val }
              : { name: key, link: val }
        const op = await sendCommand(`/catalog/${props.kind}/0`, {
          action: 'create',
          area: area.value,
          fields
        })
        results.value.push(op)
        if (op.state === 'pending') break
      }
    } finally {
      busy.value = false
    }
  }
</script>
