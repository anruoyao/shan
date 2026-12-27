<template>
  <ElDrawer
    v-model="visible"
    :title="batch ? '批量开户' : '新增普通会员'"
    size="min(560px,100%)"
    append-to-body
    destroy-on-close
    :close-on-click-modal="false"
    :before-close="close"
  >
    <section class="shan-admin">
      <ElAlert
        title="新账号默认停用，只有基础组身份，没有积分、金币或会员卡。核对后须单独启用。"
        type="info"
        :closable="false"
      />
      <div v-if="batch && !started" class="record-actions my-4">
        <span>生成数量</span
        ><ElInputNumber v-model="count" :min="1" :max="20" :precision="0" :disabled="busy" />
        <ElButton :disabled="busy" @click="prepare">生成清单</ElButton>
      </div>
      <p class="record-note my-3"
        >每个账号独立生成初始口令。请私下交给本人，提醒首次登录后修改。关闭本页即清除口令，无法从后台再次读取。</p
      >
      <article v-for="(r, index) in rows" :key="index" class="record">
        <h3 v-if="batch" class="record-title"
          >{{ index + 1 }} · {{ r.login }}（{{ r.nickname }}）</h3
        >
        <ElForm v-else label-position="top" :disabled="busy || started">
          <ElFormItem label="登录名 · 小写字母开头，6–20 位小写字母、数字或下划线"
            ><ElInput v-model.trim="r.login" autocomplete="off" maxlength="20"
          /></ElFormItem>
          <ElFormItem label="公开昵称 · 2–20 字，不填写联系方式"
            ><ElInput v-model.trim="r.nickname" autocomplete="off" maxlength="20"
          /></ElFormItem>
        </ElForm>
        <ElInput
          aria-label="仅本页展示的初始口令"
          type="password"
          autocomplete="new-password"
          readonly
          show-password
          :model-value="r.password"
        />
        <OperationResult v-if="r.result" v-model="r.result" />
        <p v-else-if="started" class="record-note">未提交</p>
      </article>
    </section>
    <template #footer>
      <ElButton :disabled="busy" @click="close(() => (visible = false))">关闭</ElButton>
      <ElButton v-if="!started" type="primary" :disabled="busy || !ready" @click="submit"
        >核对并开通 {{ rows.length }} 个</ElButton
      >
    </template>
  </ElDrawer>
</template>
<script setup lang="ts">
  import { confirmAction, sendCommand, type OpResult } from '@/api/console'
  import OperationResult from '../OperationResult.vue'
  const props = defineProps<{ batch: boolean }>()
  const emit = defineEmits<{ closed: []; refresh: [] }>()
  const visible = ref(true),
    busy = ref(false),
    started = ref(false),
    count = ref(3)
  const rows = ref<{ login: string; nickname: string; password: string; result?: OpResult }[]>([])
  const ready = computed(
    () =>
      rows.value.length > 0 &&
      (!props.batch || count.value === rows.value.length) &&
      rows.value.every((r) => /^[a-z][a-z0-9_]{5,19}$/.test(r.login) && r.nickname.length >= 2)
  )
  function prepare() {
    if (busy.value || started.value) return
    const amount = props.batch ? count.value : 1
    if (!Number.isInteger(amount) || amount < 1 || amount > 20) return
    rows.value = Array.from({ length: amount }, () => {
      const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'
      let password = ''
      do {
        password = Array.from(
          crypto.getRandomValues(new Uint8Array(20)),
          (n) => chars[n % chars.length]
        ).join('')
      } while (!/[a-z]/.test(password) || !/[A-Z]/.test(password) || !/[0-9]/.test(password))
      const login = props.batch
        ? 'mb' +
          Array.from(crypto.getRandomValues(new Uint8Array(8)), (n) =>
            n.toString(16).padStart(2, '0')
          ).join('')
        : ''
      return { login, nickname: props.batch ? '读者' + login.slice(-6) : '', password }
    })
  }
  if (!props.batch) prepare()
  let disposed = false
  async function submit() {
    if (busy.value || started.value || !ready.value) return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `确认按清单创建 ${rows.value.length} 个停用账号？逐项提交，遇未决结果即停。`
        )) ||
        disposed
      )
        return
      started.value = true
      for (const r of rows.value) {
        if (disposed) break
        r.result = await sendCommand('/members/enrol', {
          action: props.batch ? 'generate' : 'create',
          login: r.login,
          nickname: r.nickname,
          password: r.password
        })
        if (r.result.state === 'pending') break
      }
      emit('refresh')
    } finally {
      busy.value = false
    }
  }
  function erase() {
    disposed = true
    for (const r of rows.value) r.password = ''
    rows.value = []
  }
  async function close(done: () => void) {
    if (
      busy.value ||
      (started.value &&
        !(await confirmAction('关闭后初始口令将无法再查看，确认已完成安全交接？', '关闭开户清单')))
    )
      return
    erase()
    done()
    emit('closed')
  }
  onBeforeUnmount(erase)
  onDeactivated(() => {
    erase()
    emit('closed')
  })
</script>
