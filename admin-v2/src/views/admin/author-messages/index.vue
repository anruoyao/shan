<template>
  <div class="author-mail-page">
    <DeskPage
      title="作者站内信"
      placeholder="按作者昵称或精确作者编号查找"
      empty="没有匹配的启用作者"
      :loading="loading"
      :failure="failure"
      :total="page?.total"
      @query="(filter) => load('/author-messages', filter)"
    >
      <p class="record-note"
        >可联系全站已启用的作者，包括未分配责编或还没有作品的作者。每次只发给一人。</p
      >
      <ElAlert
        v-if="page?.writeEnabled === false"
        title="站内信写入服务未开启，暂不能发送。"
        type="warning"
        :closable="false"
      />
      <OperationResult v-if="!drawer" v-model="operation" @success="finish" />
      <article v-for="row in page?.records" :key="row.ucode" class="record recipient-row">
        <div class="min-w-0">
          <strong class="block break-all">{{ row.nickname || '未填写昵称' }}</strong>
          <small class="record-note">作者编号 #{{ row.ucode }}</small>
        </div>
        <ElButton
          :disabled="!page?.writeEnabled || busy || unresolved"
          plain
          type="primary"
          @click="open(row.ucode)"
          >写站内信</ElButton
        >
      </article>
    </DeskPage>
    <ElDrawer
      v-model="drawer"
      title="写站内信"
      append-to-body
      size="min(100%, 560px)"
      :close-on-press-escape="!busy"
      :close-on-click-modal="false"
      :show-close="!busy"
    >
      <section class="shan-admin" v-loading="opening">
        <ElAlert v-if="openError" :title="openError" type="error" :closable="false" />
        <OperationResult v-model="operation" @success="finish" />
        <template v-if="recipient">
          <div class="record recipient-heading">
            <div class="record-note">收件人 · 作者编号 #{{ recipient.ucode }}</div>
            <strong class="break-all">{{ recipient.nickname || '未填写昵称' }}</strong>
          </div>
          <AuthorMessageForm
            v-if="recipient.writeEnabled && operation?.state !== 'success'"
            :key="recipient.ucode"
            submit-label="核对并发送"
            :busy="busy || unresolved"
            @submit="submit"
            @cancel="drawer = false"
          />
          <ElAlert
            v-else-if="!recipient.writeEnabled"
            title="站内信写入服务未开启，暂不能发送。"
            type="warning"
            :closable="false"
          />
        </template>
      </section>
    </ElDrawer>
  </div>
</template>

<script setup lang="ts">
  import { useRoute } from 'vue-router'
  import { confirmAction, sendCommand, useConsoleQuery, type OpResult } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  import AuthorMessageForm from '../AuthorMessageForm.vue'
  import DeskPage from '../DeskPage.vue'
  import OperationResult from '../OperationResult.vue'

  defineOptions({ name: 'AdminAuthorMessages' })
  type Recipient = { ucode: string; nickname: string; version: string }
  const {
    result: page,
    loading,
    failure,
    load
  } = useConsoleQuery<V2Page<Recipient> & { writeEnabled: boolean }>()
  const {
    result: recipient,
    failure: openError,
    loading: opening,
    load: inspect,
    clear: clearRecipient
  } = useConsoleQuery<Recipient & { writeEnabled: boolean }>()
  const route = useRoute()
  const drawer = ref(false)
  const busy = ref(false)
  const operation = ref<OpResult>()
  const unresolved = computed(() => operation.value?.state === 'pending')

  function open(code: string) {
    if (!/^[1-9][0-9]{0,9}$/.test(code) || busy.value || unresolved.value) return
    operation.value = undefined
    drawer.value = true
    void inspect(`/author-messages/${code}`)
  }
  watch(
    () => (route.path === '/admin/author-messages' ? route.query.author : undefined),
    (code) => {
      if (typeof code === 'string') open(code)
    },
    { immediate: true }
  )
  onDeactivated(() => {
    drawer.value = false
    clearRecipient()
  })

  function finish() {
    drawer.value = false
  }
  async function submit(message: string) {
    const target = recipient.value
    if (!target?.writeEnabled || !drawer.value || busy.value || unresolved.value) return
    busy.value = true
    try {
      if (
        !(await confirmAction(`确认向 ${target.nickname || '该作者'}（#${target.ucode}）发送？`)) ||
        recipient.value !== target ||
        route.path !== '/admin/author-messages' ||
        !drawer.value
      )
        return
      operation.value = await sendCommand(`/author-messages/${target.ucode}`, {
        action: 'message',
        message,
        version: target.version
      })
      if (operation.value.state === 'success') finish()
    } finally {
      busy.value = false
    }
  }
</script>

<style scoped>
  .recipient-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 20px;
  }
  .recipient-heading {
    margin-bottom: 12px;
    border-inline-start: 3px solid var(--el-color-primary);
  }
</style>
