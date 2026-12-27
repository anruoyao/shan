<template>
  <ElCard shadow="never" class="shan-admin wap-settings" v-loading="loading">
    <ElAlert v-if="failure" :closable="false" :title="failure" type="error"
      ><ElButton @click="refresh">重新加载</ElButton></ElAlert
    >
    <template v-if="result">
      <h2 class="record-title">{{ result.title }}</h2>
      <p class="record-note mb-4">{{
        result.writable
          ? '保存后用于移动站，已打开的页面需刷新。'
          : '仅供核对，未开启写入或无编辑权限。'
      }}</p>
      <ElForm label-position="top" :disabled="!result.writable || blocked" @submit.prevent="save">
        <template v-if="category">
          <ElFormItem label="阅读频道"
            ><ElRadioGroup v-model="channel"
              ><ElRadio value="auto">自动</ElRadio><ElRadio value="boy">男频</ElRadio
              ><ElRadio value="girl">女频</ElRadio></ElRadioGroup
            ></ElFormItem
          >
          <p class="record-note mb-4"
            >仅展示当前分类及子分类下有权限的上架作品，按选择顺序排列，每个推荐位最多 20 本。</p
          >
          <ElFormItem v-for="(label, key) in result.sections" :key="key" :label="label">
            <ElSelect
              v-model="lists[key]"
              multiple
              filterable
              :multiple-limit="20"
              clearable
              placeholder="输入书名或编号，按顺序选书"
            >
              <ElOption
                v-for="book in result.books"
                :key="book.id"
                :value="book.id"
                :disabled="key === 'serial' && !book.serial"
                :label="`#${book.id} ${book.title}`"
              />
            </ElSelect>
            <div v-for="(id, i) in lists[key]" :key="id" class="rank-item record-actions">
              <span>{{ i + 1 }}. {{ titles.get(id) || id }}</span>
              <ElButton text :disabled="i === 0" @click="move(key, i, -1)">上移</ElButton>
              <ElButton text :disabled="i === lists[key].length - 1" @click="move(key, i, 1)"
                >下移</ElButton
              >
            </div>
          </ElFormItem>
        </template>
        <template v-else>
          <ElFormItem label="搜索框提示"
            ><ElInput v-model="search.placeholder" maxlength="40" show-word-limit
          /></ElFormItem>
          <div class="record-actions">
            <ElFormItem v-for="(label, field) in switches" :key="field" :label="label"
              ><ElSwitch v-model="search[field]" active-value="1" inactive-value="0"
            /></ElFormItem>
          </div>
          <ElFormItem label="历史记录条数（1–30）"
            ><ElInput v-model="search.history_limit" maxlength="2" inputmode="numeric"
          /></ElFormItem>
          <ElFormItem label="热门搜索词 · 每行一个，最多 20 行"
            ><ElInput
              v-model="search.hotwords"
              type="textarea"
              :autosize="{ minRows: 5, maxRows: 16 }"
              placeholder="每个词最多 30 字，保存时按原顺序去重"
          /></ElFormItem>
          <ElAlert
            v-if="result.fallback"
            :closable="false"
            type="warning"
            title="当前沿用系统推荐。首次保存时若留空，将不再自动显示热门作品。"
          />
        </template>
        <ElButton
          v-if="result.writable"
          native-type="submit"
          type="primary"
          :loading="busy"
          class="mt-4"
          >保存设置</ElButton
        >
      </ElForm>
    </template>
    <OperationResult v-model="op" @success="refresh" />
  </ElCard>
</template>
<script setup lang="ts">
  import { type OpResult, confirmAction, sendCommand, useConsoleQuery } from '@/api/console'
  import OperationResult from '../OperationResult.vue'
  type Data = {
    version: string
    fields: Record<string, string | number[]>
    title: string
    writable: boolean
    fallback: boolean
    sections: Record<string, string>
    books: { id: number; title: string; serial: boolean }[]
  }
  const props = defineProps<{ category: number }>()
  const { result, loading, failure, load } = useConsoleQuery<Data>()
  const busy = ref(false),
    op = ref<OpResult>(),
    search = ref<Record<string, string>>({}),
    channel = ref('auto'),
    lists = ref<Record<string, number[]>>({})
  const switches = { hot_enabled: '热门搜索', rank_enabled: '畅销榜', history_enabled: '搜索历史' }
  const blocked = computed(() => busy.value || op.value?.state === 'pending')
  const titles = computed(() => new Map(result.value?.books.map((b) => [b.id, b.title])))
  function move(key: string, i: number, step: number) {
    const a = lists.value[key]
    a.splice(i + step, 0, ...a.splice(i, 1))
  }
  async function refresh() {
    await load(`/wap/${props.category}`)
    if (!result.value) return
    if (props.category) {
      channel.value = String(result.value.fields.channel)
      for (const key of Object.keys(result.value.sections))
        lists.value[key] = [...(result.value.fields[key] as number[])]
    } else search.value = { ...result.value.fields } as Record<string, string>
  }
  onMounted(refresh)
  async function save() {
    if (blocked.value || !result.value?.writable) return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `保存「${result.value.title}」${props.category ? '四组推荐位和频道' : '的搜索设置'}？`
        ))
      )
        return
      const fields = props.category ? { ...lists.value, channel: channel.value } : search.value
      op.value = await sendCommand(`/wap/${props.category}`, {
        fields,
        version: result.value.version
      })
      if (op.value.state === 'success') await refresh()
    } finally {
      busy.value = false
    }
  }
</script>
<style scoped>
  .wap-settings {
    max-width: 850px;
  }
  .rank-item {
    width: 100%;
    padding: 4px 0;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
  .rank-item span {
    flex: 1;
    min-width: 80px;
    overflow-wrap: anywhere;
  }
</style>
