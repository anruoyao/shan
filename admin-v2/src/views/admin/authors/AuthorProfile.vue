<template>
  <ElDrawer
    v-model="visible"
    title="作者档案"
    :size="compact ? '100%' : '590px'"
    :before-close="close"
    @closed="emit('closed')"
  >
    <section class="shan-admin desk-info" v-loading="loading">
      <ElAlert v-if="failure" :title="failure" type="error" :closable="false"
        ><ElButton @click="reload">重试</ElButton></ElAlert
      >
      <OperationResult v-model="operation" @success="finished" />
      <template v-if="profile">
        <DetailHeading
          kind="author"
          :src="profile.avatar"
          :name="profile.nickname"
          :code="profile.ucode"
        >
          <template #status
            ><ElTag>{{ stages[profile.sign] || '其他' }}</ElTag></template
          >
        </DetailHeading>
        <dl class="desk-field">
          <dt>会员账号</dt><dd>{{ Number(profile.status) === 1 ? '已启用' : '已停用' }}</dd>
          <dt>注册时间</dt><dd>{{ profile.register_time || '—' }}</dd> <dt>作者称号</dt
          ><dd>{{ profile.author_title || '—' }}</dd
          ><dt>作品荣誉</dt><dd>{{ profile.author_honor || '—' }}</dd
          ><dt>公开介绍</dt><dd class="whitespace-pre-wrap">{{ profile.author_bio || '暂无' }}</dd>
        </dl>
        <AuthorMessageForm
          v-if="canMessage && composing"
          submit-label="核对并发送"
          :busy="busy || operation?.state === 'pending'"
          @submit="submit('message', $event)"
          @cancel="composing = false"
        />
        <ElAlert
          v-if="composeOnOpen && !canMessage"
          title="当前不能向此作者发送站内信，请核对账号状态和责编范围。"
          type="warning"
          :closable="false"
        />
        <div v-else-if="profile.canApprove || canMessage" class="record-actions">
          <ElButton
            v-if="canMessage"
            type="primary"
            plain
            :disabled="busy || operation?.state === 'pending'"
            @click="composing = true"
            >发送站内信</ElButton
          >
          <template v-if="profile.canApprove">
            <ElButton
              type="primary"
              :loading="busy"
              :disabled="operation?.state === 'pending'"
              @click="submit('approve')"
              >通过初审</ElButton
            >
            <span class="record-note">变为普通作者，不签署合同。</span>
          </template>
        </div>
        <template v-if="profile.writing">
          <header class="page-line"
            ><h3 class="record-title">创作日历</h3
            ><ElDatePicker
              v-model="month"
              type="month"
              value-format="YYYY-MM"
              format="YYYY 年 M 月"
              :clearable="false"
              :disabled="busy || composing"
              style="width: 156px"
              @change="reload"
          /></header>
          <p class="record-note">授权作品中有提交时间的非草稿章节，按北京时间统计，不代表首发。</p>
          <div v-if="profile.writing.length">
            <div class="desk-stats"
              ><span
                >有提交<strong>{{ profile.writing.length }} 天</strong></span
              ><span
                >章节<strong>{{ total.chapters }}</strong></span
              ><span
                >字数<strong>{{ total.words.toLocaleString() }}</strong></span
              ></div
            >
            <div v-for="day in profile.writing" :key="day.day" class="daily"
              ><time>{{ day.day.slice(5) }}</time
              ><span
                class="meter"
                :style="{ width: `${(100 * Number(day.words)) / total.peak}%` }"
              ></span
              ><span>{{ day.chapters }} 章 · {{ day.words }} 字</span></div
            > </div
          ><p v-else class="record-note">本月没有可统计的提交记录</p>
        </template>
        <template v-if="profile.books">
          <h3 class="record-title mt-4">最近更新的作品</h3>
          <article v-for="book in profile.books" :key="book.id" class="record"
            ><button
              type="button"
              class="text-theme text-left cursor-pointer"
              @click="open(book.id)"
              >{{ book.title }} · #{{ book.id }}</button
            ><p class="record-note"
              >署名 {{ book.author || '未填写' }} · {{ book.update_time }}</p
            ></article
          >
          <ElButton @click="open()">查看授权范围内的全部作品</ElButton>
        </template>
      </template>
    </section>
  </ElDrawer>
</template>
<script setup lang="ts">
  import { useRouter } from 'vue-router'
  import { useConsoleQuery, confirmAction, sendCommand, type OpResult } from '@/api/console'
  import AuthorMessageForm from '../AuthorMessageForm.vue'
  import DetailHeading from '../DetailHeading.vue'
  import OperationResult from '../OperationResult.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  const { compact } = useConsoleLayout()
  const props = defineProps<{
    code: string
    stages: Record<number, string>
    composeOnOpen?: boolean
  }>()
  const emit = defineEmits<{ closed: []; updated: [] }>()
  const visible = ref(true),
    busy = ref(false),
    composing = ref(!!props.composeOnOpen),
    operation = ref<OpResult>(),
    month = ref('')
  const router = useRouter()
  const {
    result: profile,
    failure,
    loading,
    load
  } = useConsoleQuery<{
    nickname: string
    avatar?: string
    sign: number
    ucode: number
    status: string | number
    register_time: string
    author_title: string
    author_honor: string
    author_bio: string
    month: string
    version: string
    canApprove: boolean
    canMessage?: boolean
    writing?: { day: string; words: string; chapters: number }[]
    books?: { id: number; title: string; author: string; update_time: string }[]
  }>()
  const canMessage = computed(
    () => profile.value?.canMessage === true && String(profile.value.ucode) === props.code
  )
  const total = computed(() =>
    (profile.value?.writing || []).reduce(
      (sum, d) => ({
        chapters: sum.chapters + d.chapters,
        words: sum.words + Number(d.words),
        peak: Math.max(sum.peak, Number(d.words))
      }),
      { chapters: 0, words: 0, peak: 1 }
    )
  )
  function close(done: () => void) {
    if (!busy.value) done()
  }
  function open(id?: number) {
    if (busy.value) return
    visible.value = false
    void router.push({
      path: '/admin/books',
      query: id ? { book: String(id) } : { owner: props.code }
    })
  }
  async function reload() {
    await load(`/authors/${props.code}`, month.value ? { month: month.value } : {})
    if (profile.value) month.value = profile.value.month
  }
  function finished() {
    if (composing.value) {
      composing.value = false
      return
    }
    emit('updated')
    void reload()
  }
  async function submit(action: 'message' | 'approve', message?: string) {
    const item = profile.value
    if (!item || busy.value || operation.value?.state === 'pending') return
    if (action === 'message' ? !canMessage.value || !composing.value || !message : !item.canApprove)
      return
    busy.value = true
    try {
      const recipient = `${item.nickname || '该作者'}（${props.code}）`
      const notice =
        action === 'message'
          ? `确认向${recipient}发送这封站内信？`
          : `确认将${recipient}从待审转为普通作者？这不会签约或发布任何作品。`
      if (!(await confirmAction(notice)) || !visible.value || profile.value !== item) return
      operation.value = await sendCommand(`/authors/${props.code}`, {
        action,
        ...(action === 'message' ? { message } : {}),
        version: item.version
      })
      if (operation.value.state === 'success' && profile.value === item) finished()
    } finally {
      busy.value = false
    }
  }
  onMounted(reload)
</script>
<style scoped>
  .daily {
    display: grid;
    grid-template-columns: 50px minmax(0, 1fr) auto;
    align-items: center;
    gap: 10px;
    min-height: 34px;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }
  .meter {
    height: 8px;
    background: var(--el-color-primary);
    border-radius: 3px;
  }
</style>
