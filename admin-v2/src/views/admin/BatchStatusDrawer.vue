<template>
  <ElDrawer
    v-model="visible"
    title="本页批量处理"
    :size="compact ? '100%' : '560px'"
    :before-close="close"
    :close-on-click-modal="false"
    @closed="emit('closed')"
  >
    <section class="shan-admin">
      <p class="record-note mb-3"
        >仅当前页有权操作且需要变更的项目，最多 20
        条。每条核对原状态、独立提交并留存操作号，遇未决即停止。</p
      >
      <ElRadioGroup v-model="target" :disabled="started || busy" @change="selection = []"
        ><ElRadioButton :value="1">{{ enable }}</ElRadioButton
        ><ElRadioButton :value="0">{{ disable }}</ElRadioButton></ElRadioGroup
      >
      <div v-if="!started" class="record-actions mt-3"
        ><ElCheckbox
          :disabled="busy || !eligible.length"
          :indeterminate="!!selection.length && selection.length !== eligible.length"
          :model-value="!!selection.length && selection.length === eligible.length"
          @change="(v) => (selection = v ? eligible.map((x) => x.path) : [])"
          >本页可处理 {{ eligible.length }} 条</ElCheckbox
        ></div
      >
      <p v-else class="record-note mt-4"
        >成功 {{ count('success') }} · 失败 {{ count('failed') }} · 待复核 {{ count('pending') }} ·
        未提交 {{ selection.length - Object.keys(results).length }}</p
      >
      <article v-for="item in shown" :key="item.path" class="record">
        <label class="choice"
          ><input
            v-if="!started"
            v-model="selection"
            :disabled="busy"
            type="checkbox"
            :value="item.path"
          /><span>{{ item.label }}</span></label
        >
        <span class="record-note"
          >{{ target ? disable : enable }} → {{ target ? enable : disable }}</span
        >
        <OperationResult
          v-if="results[item.path]"
          v-model="results[item.path]"
          @success="emit('refresh')"
        />
      </article>
      <ElEmpty v-if="!shown.length" description="当前页无需此变更" />
    </section>
    <template #footer
      ><ElButton v-if="busy && started" @click="stop = true">停止后续提交</ElButton
      ><ElButton v-else :disabled="busy" @click="close(() => (visible = false))">返回</ElButton
      ><ElButton v-if="!started" :disabled="!selection.length || busy" type="primary" @click="run"
        >{{ target ? enable : disable }} {{ selection.length }} 条</ElButton
      ></template
    >
  </ElDrawer>
</template>
<script setup lang="ts">
  import { sendCommand, confirmAction, type OpResult } from '@/api/console'
  import OperationResult from './OperationResult.vue'
  import { useConsoleLayout } from './useConsoleLayout'
  type Item = { label: string; version: string; path: string; status: string; book?: number }
  const props = defineProps<{ items: Item[]; enable: string; disable: string }>()
  const emit = defineEmits<{ closed: []; refresh: [] }>()
  const { compact } = useConsoleLayout()
  const rows = props.items.slice(0, 20)
  const visible = ref(true),
    target = ref(1),
    selection = ref<string[]>([]),
    started = ref(false),
    busy = ref(false),
    stop = ref(false)
  const results = ref<Record<string, OpResult>>({})
  const count = (state: OpResult['state']) =>
    Object.values(results.value).filter((r) => r.state === state).length
  const eligible = computed(() => rows.filter((row) => row.status === String(1 - target.value)))
  const shown = computed(() =>
    eligible.value.filter((row) => !started.value || selection.value.includes(row.path))
  )
  async function close(done: () => void) {
    if (
      busy.value ||
      (count('pending') &&
        !(await confirmAction('尚有结果未决，请保存操作编号后退出，不要重复提交。', '退出复核？')))
    )
      return
    done()
  }
  async function run() {
    if (started.value || busy.value || !selection.value.length) return
    const chosen = eligible.value.filter((x) => selection.value.includes(x.path)),
      state = target.value
    busy.value = true
    try {
      if (
        !chosen.length ||
        !(await confirmAction(
          `确认逐条${state ? props.enable : props.disable}已勾选的 ${chosen.length} 条？相互独立，未选及其他页不受影响。`
        ))
      )
        return
      started.value = true
      for (const item of chosen) {
        if (stop.value) break
        const data = item.book
          ? { status: state, book: item.book }
          : { action: 'status', value: state }
        const result = await sendCommand(item.path, { ...data, version: item.version })
        results.value[item.path] = result
        if (result.state === 'pending') break
      }
    } finally {
      busy.value = false
      if (started.value) emit('refresh')
    }
  }
  onBeforeUnmount(() => {
    stop.value = true
  })
  onDeactivated(() => {
    stop.value = true
  })
</script>
<style scoped>
  .choice {
    display: flex;
    gap: 12px;
    align-items: center;
    min-height: 44px;
    cursor: pointer;
  }
  .choice input {
    width: 19px;
    height: 19px;
    flex: none;
    accent-color: var(--el-color-primary);
  }
</style>
