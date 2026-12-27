<template>
  <DeskPage
    ref="desk"
    title="普通会员"
    placeholder="UID、昵称前缀或完整用户名"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    @query="fetchRows"
    @reset="reset"
  >
    <template #header>
      <ElButton
        v-if="result?.actions.includes('create')"
        type="primary"
        :disabled="blocked"
        @click="enrol = 'single'"
        >新增会员</ElButton
      >
      <ElButton
        v-if="result?.actions.includes('generate')"
        :disabled="blocked"
        @click="enrol = 'batch'"
        >批量开户</ElButton
      >
      <ElButton
        v-if="result?.actions.includes('status') && candidates.length"
        :disabled="blocked"
        @click="batch = true"
        >本页批量启停</ElButton
      ></template
    >
    <template #filters="{ search }">
      <ElSelect v-model="group" aria-label="会员组" @change="search"
        ><ElOption value="" label="全部会员组" /><ElOption
          v-for="g in groups"
          :key="g.id"
          :label="g.gname"
          :value="g.gcode"
      /></ElSelect>
      <ElSelect v-model="status" aria-label="会员状态" @change="search"
        ><ElOption value="" label="全部状态" /><ElOption value="1" label="已启用" /><ElOption
          value="0"
          label="已停用" /><ElOption
          v-if="result?.archive || status === 'archived'"
          value="archived"
          label="已归档"
      /></ElSelect>
    </template>
    <p class="record-note"
      >本页仅管理普通会员，不含作者及其签约信息。会员组变更可能影响阅读权益。</p
    >
    <OperationResult v-model="op" @success="desk?.refresh()" />
    <article v-for="row in result?.records" :key="row.id" class="record desk-row">
      <div
        ><h2 class="record-title">{{ row.nickname || '未设置昵称' }}</h2
        ><p class="record-note">UID {{ row.ucode }} · {{ row.register_time }} 注册</p></div
      >
      <div class="record-actions"
        ><ElTag :type="row.status === '1' ? 'success' : 'info'">{{
          row.retired_at ? '已归档' : row.status === '1' ? '已启用' : '已停用'
        }}</ElTag
        ><span>{{ name(row.gid) }}</span></div
      >
      <div class="record-actions">
        <ElButton
          v-if="!row.retired_at && result?.actions.includes('profile')"
          :disabled="blocked"
          @click="rename(row)"
          >改昵称</ElButton
        >
        <ElButton
          v-if="!row.retired_at && result?.actions.includes('group')"
          :disabled="blocked"
          @click="open(row)"
          >调整分组</ElButton
        >
        <ElButton
          v-if="!row.retired_at && result?.actions.includes('status')"
          :disabled="blocked"
          plain
          :type="row.status === '1' ? 'danger' : 'primary'"
          @click="change(row, 'status', row.status === '1' ? 0 : 1)"
          >{{ row.status === '1' ? '停用' : '启用' }}</ElButton
        >
        <ElButton
          v-if="result?.actions.includes('retire') && (row.status === '0' || row.retired_at)"
          :disabled="blocked"
          @click="change(row, 'retire', row.retired_at ? 0 : 1)"
          >{{ row.retired_at ? '恢复档案' : '归档' }}</ElButton
        >
        <ElButton
          v-if="permits('members.benefits.read')"
          link
          type="primary"
          @click="showBenefits(row)"
          >查看权益</ElButton
        >
        <ElButton
          v-if="permits('orders.read')"
          link
          type="primary"
          @click="router.push({ path: '/admin/orders', query: { uid: row.ucode } })"
          >充值记录</ElButton
        >
      </div>
    </article>
    <ElDialog
      v-model="benefitsOpen"
      title="会员权益核对"
      width="min(440px,95vw)"
      destroy-on-close
      @closed="benefits.clear()"
    >
      <ElAlert
        v-if="benefits.failure.value"
        type="error"
        :title="benefits.failure.value"
        :closable="false"
      />
      <ElSkeleton v-else-if="benefits.loading.value" :rows="3" animated />
      <div v-else-if="card" class="record">
        <h2 class="record-title">UID {{ card.ucode }}</h2>
        <p>积分 {{ card.score }} · 金币 {{ card.jinbi }}</p>
        <p v-if="!Number(card.mka)">未开通会员卡</p>
        <template v-else
          ><p>卡类编号 {{ card.mka }}</p>
          <p>{{ card.period?.join(' 至 ') || '卡期记录异常，请核对原始记录' }}</p></template
        >
        <p class="record-note">只读查询已记录。卡期按北京时间展示，实际权益以原系统校验为准。</p>
      </div>
    </ElDialog>
    <EnrolDrawer
      v-if="enrol"
      :batch="enrol === 'batch'"
      @closed="enrol = ''"
      @refresh="desk?.refresh()"
    />
    <BatchStatusDrawer
      v-if="batch"
      :items="candidates"
      enable="启用"
      disable="停用"
      @refresh="desk?.refresh()"
      @closed="batch = false"
    />
    <ElDialog
      v-model="dialog"
      title="调整会员组"
      width="min(440px,95vw)"
      :close-on-click-modal="false"
      destroy-on-close
    >
      <template v-if="member">
        <p class="mb-4">UID {{ member.ucode }} · 当前为 {{ name(member.gid) }}</p>
        <ElSelect v-model="target" placeholder="选择已启用的分组" aria-label="目标会员组"
          ><ElOption
            v-for="g in groups.filter((g) => g.status === '1')"
            :key="g.id"
            :label="g.gname"
            :value="Number(g.gcode)"
            :disabled="g.gcode === member.gid"
        /></ElSelect>
      </template>
      <template #footer
        ><ElButton :disabled="busy" @click="dialog = false">取消</ElButton
        ><ElButton
          type="primary"
          :disabled="!member || !target || blocked"
          @click="member && target && change(member, 'group', target)"
          >核对变更</ElButton
        ></template
      >
    </ElDialog>
  </DeskPage>
</template>
<script setup lang="ts">
  import { useRouter } from 'vue-router'
  import {
    useConsoleQuery,
    confirmAction,
    sendCommand,
    permits,
    type OpResult
  } from '@/api/console'
  import DeskPage from '../DeskPage.vue'
  import EnrolDrawer from './EnrolDrawer.vue'
  import BatchStatusDrawer from '../BatchStatusDrawer.vue'
  import { ElMessageBox } from 'element-plus'
  import OperationResult from '../OperationResult.vue'
  defineOptions({ name: 'AdminMembers' })
  type Group = { id: number; gcode: string; gname: string; status: string }
  type Member = {
    id: number
    ucode: number
    nickname: string
    register_time: string
    retired_at?: string
    status: string
    gid: string
    version: string
  }
  const router = useRouter()
  const desk = ref<InstanceType<typeof DeskPage>>()
  const { result, loading, failure, load } = useConsoleQuery<{
    total: number
    records: Member[]
    groups: Group[]
    actions: string[]
    archive: boolean
  }>('POST')
  const benefits = useConsoleQuery<{
    ucode: number
    score: number
    jinbi: number
    mka: number
    period: string[] | null
  }>()
  const card = benefits.result,
    benefitsOpen = ref(false)
  function showBenefits(row: Member) {
    benefitsOpen.value = true
    void benefits.load(`/members/${row.id}/benefits`)
  }
  onDeactivated(() => {
    benefitsOpen.value = false
    benefits.clear()
  })
  const groups = ref<Group[]>([]),
    group = ref(''),
    status = ref(''),
    member = ref<Member>(),
    target = ref<number>(),
    dialog = ref(false),
    busy = ref(false),
    op = ref<OpResult>()
  const blocked = computed(() => busy.value || op.value?.state === 'pending')
  const batch = ref(false)
  const enrol = ref('')
  const candidates = computed(() =>
    (result.value?.records || [])
      .filter((row) => !row.retired_at && ['1', '0'].includes(row.status))
      .map((row) => ({
        label: `UID ${row.ucode} · ${row.nickname || '未设置昵称'}`,
        path: `/members/${row.id}`,
        status: row.status,
        version: row.version
      }))
  )
  const name = (id: string) =>
    groups.value.find((g) => g.gcode === id)?.gname || `分组 ${id || '未设置'}`
  async function fetchRows(params: object) {
    await load('/members/search', { ...params, group: group.value, status: status.value })
    if (result.value) groups.value = result.value.groups
  }
  function reset() {
    group.value = status.value = ''
  }
  function open(row: Member) {
    member.value = row
    target.value = undefined
    dialog.value = true
  }
  async function rename(row: Member) {
    if (blocked.value) return
    const response = await ElMessageBox.prompt(
      `UID ${row.ucode} · 仅修改公开昵称，不更改登录名。`,
      '修改昵称',
      {
        inputValue: row.nickname,
        inputPattern: /^[\p{Script=Han}A-Za-z0-9_· -]{2,20}$/u,
        inputErrorMessage: '请输入 2–20 字昵称，使用汉字、字母、数字、空格和 _·-',
        confirmButtonText: '下一步',
        cancelButtonText: '取消'
      }
    ).catch(() => null)
    if (response && response.value.trim() !== row.nickname)
      await change(row, 'profile', response.value.trim())
  }
  async function change(
    row: Member,
    action: 'group' | 'status' | 'profile' | 'retire',
    value: number | string
  ) {
    if (blocked.value) return
    busy.value = true
    try {
      const desc =
        action === 'retire'
          ? value
            ? '归档已停用账号（不删除资料或交易）'
            : '移出归档（不自动启用账号）'
          : action === 'status'
            ? value
              ? '启用会员账号'
              : '停用会员账号'
            : action === 'profile'
              ? `将公开昵称改为「${value}」`
              : `将分组从 ${name(row.gid)} 变更为 ${name(String(value))}`
      if (!(await confirmAction(`UID ${row.ucode} · ${row.nickname}：${desc}？`))) return
      op.value = await sendCommand(`/members/${row.id}`, { action, value, version: row.version })
      dialog.value = false
      if (op.value.state === 'success') desk.value?.refresh()
    } finally {
      busy.value = false
    }
  }
</script>
