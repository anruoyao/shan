<template>
  <section class="review-message" v-loading="loading" aria-label="稿件站内信">
    <ElAlert v-if="failure" type="warning" :title="failure" :closable="false" />
    <OperationResult v-model="operation" @success="finish" />
    <template v-if="target">
      <dl class="message-context">
        <div
          ><dt>收件作者</dt
          ><dd>{{ target.nickname || '未填写昵称' }} · #{{ target.authorId }}</dd></div
        >
        <div
          ><dt>关联作品</dt><dd>《{{ target.bookTitle }}》 · #{{ target.bookId }}</dd></div
        >
        <div v-if="target.chapterId"
          ><dt>关联章节</dt><dd>{{ target.chapterTitle }} · #{{ target.chapterId }}</dd></div
        >
      </dl>
      <p class="record-note"
        >作品和章节名称及编号将自动附在信中，不会附上章节正文，也不会改变稿件状态。</p
      >
      <AuthorMessageForm
        v-if="operation?.state !== 'success'"
        ref="form"
        submit-label="核对并发信"
        :busy="busy || operation?.state === 'pending'"
        @submit="submit"
        @cancel="emit('back')"
      />
      <ElButton v-else @click="emit('back')">返回审阅</ElButton>
    </template>
  </section>
</template>

<script setup lang="ts">
  import { confirmAction, sendCommand, useConsoleQuery, type OpResult } from '@/api/console'
  import AuthorMessageForm from '../AuthorMessageForm.vue'
  import OperationResult from '../OperationResult.vue'

  const props = defineProps<{ path: string }>()
  const emit = defineEmits<{ back: [] }>()
  const {
    result: target,
    loading,
    failure,
    load
  } = useConsoleQuery<{
    version: string
    authorId: string
    nickname: string
    bookId: number
    bookTitle: string
    chapterId: number | null
    chapterTitle: string | null
  }>()
  const form = ref<InstanceType<typeof AuthorMessageForm>>()
  const operation = ref<OpResult>()
  const busy = ref(false)
  const endpoint = computed(() => `${props.path}/message`)
  onMounted(() => void load(endpoint.value))

  function finish() {
    if (operation.value)
      operation.value = { ...operation.value, message: '站内信已送达作者通知中心' }
  }
  async function submit(message: string) {
    const snapshot = target.value
    const path = endpoint.value
    if (!snapshot || busy.value || operation.value?.state === 'pending') return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `向 ${snapshot.nickname || '该作者'}（#${snapshot.authorId}）发送站内信，附带${snapshot.chapterId ? `章节 #${snapshot.chapterId}` : `作品 #${snapshot.bookId}`}？`
        )) ||
        target.value !== snapshot ||
        path !== endpoint.value
      )
        return
      operation.value = await sendCommand(path, { message, version: snapshot.version })
      if (operation.value.state === 'success') finish()
    } finally {
      busy.value = false
    }
  }

  function beforeLeave() {
    if (busy.value) return false
    if (operation.value?.state === 'pending') {
      return confirmAction(
        `发信结果待核实，编号 ${operation.value.operationId}。请记录编号，不要重复发送。`,
        '离开发信页'
      )
    }
    return !form.value?.hasDraft || confirmAction('未发送的站内信将丢失，确定返回吗？', '放弃信件')
  }
  defineExpose({ beforeLeave })
</script>

<style scoped>
  .review-message {
    display: grid;
    gap: 12px;
    min-width: 0;
  }

  .message-context {
    display: grid;
    gap: 10px;
    padding: 14px;
    margin: 0;
    border: 1px solid var(--el-border-color-light);
    border-inline-start: 3px solid var(--el-color-primary);
    border-radius: 8px;
  }

  .message-context > div {
    display: grid;
    grid-template-columns: 4.5rem minmax(0, 1fr);
    gap: 8px;
  }

  .message-context dt {
    color: var(--el-text-color-secondary);
  }

  .message-context dd {
    margin: 0;
    font-weight: 600;
    overflow-wrap: anywhere;
  }
</style>
