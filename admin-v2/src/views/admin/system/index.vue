<template>
  <div class="shan-admin desk-info" v-loading="loading">
    <header class="page-line"><h1>运行与复核</h1><ElButton @click="refresh">刷新</ElButton></header>
    <ElAlert v-if="failure" :title="failure" type="error" :closable="false" />
    <template v-if="result">
      <ElCard shadow="never">
        <h2 class="record-title">审计链与归档</h2>
        <p class="record-note"
          >北京时间。链头仅比较最近一条与记录指针；全量归档校验以独立校验作业为准。</p
        >
        <div class="desk-stats">
          <span
            >链头 <strong>{{ heads[result.head] }}</strong></span
          >
          <span
            >最近入账 <strong>{{ result.lastEvent?.slice(0, 19) || '暂无' }}</strong></span
          >
          <span
            >超出保留期一天 <strong>{{ result.overdueArchive ? '有积压' : '未发现' }}</strong></span
          >
        </div>
        <article v-for="(label, key) in jobs" :key="key" class="record desk-row">
          <strong>{{ label }}</strong>
          <span>{{ result.jobs[key]?.finished.slice(0, 19) || '未收到运行记录' }}</span>
          <span v-if="result.jobs[key]"
            >{{ result.jobs[key]?.succeeded ? '成功' : '失败' }} ·
            {{ result.jobs[key]?.files }} 个文件</span
          >
        </article>
        <p class="record-note"
          >未收到记录不等于作业成功。请核对定时计划、归档独立账号、备份与只读卷，不从这里启动数据库或升级任务。</p
        >
      </ElCard>
      <ElCard shadow="never">
        <h2 class="record-title">待复核操作</h2>
        <p class="record-note"
          >超过 5
          分钟无明确结果。先按操作号检查审计和原业务状态，切勿重复提交。仅另一位独立超级管理员可登记工单结论。</p
        >
        <div class="desk-stats"
          ><span
            >跨库操作 <strong>{{ result.pending }}</strong></span
          ><span
            >作者或展示设置 <strong>{{ result.previous }}</strong></span
          ></div
        >
        <article
          class="record desk-row"
          v-for="row in [...result.queue, ...result.oldQueue]"
          :key="row.operationId"
        >
          <div
            ><strong>{{ row.action }}</strong> · {{ row.objectType || '对象' }} #{{ row.objectId
            }}<p>发起人 #{{ row.actor }} · {{ row.created.slice(0, 19) }}</p></div
          >
          <RouterLink :to="{ path: '/admin/audit', query: { operation: row.operationId } }">{{
            row.operationId
          }}</RouterLink>
          <ElButton v-if="row.objectType" @click="open(row)">登记复核</ElButton
          ><span v-else>请在原页面按编号核对</span>
        </article>
        <details v-if="result.checks.length"
          ><summary>最近 20 次复核</summary>
          <article v-for="item in result.checks" :key="item.operationId" class="record"
            >{{ item.checked.slice(0, 19) }} · #{{ item.reviewer }} ·
            {{ choices[item.conclusion] }} · {{ item.workOrder
            }}<span>{{ item.operationId }}</span></article
          >
        </details>
      </ElCard>
      <ElCard v-if="result.cache || receipt" shadow="never">
        <h2 class="record-title">刷新站点页面</h2>
        <p class="record-note"
          >仅移除已识别的生成文件。下次访问将重新渲染，不清理登录会话、图片、配置或升级文件。</p
        >
        <p v-if="result.cache?.error">{{ result.cache.error }}</p>
        <div v-else-if="result.cache" class="record-actions">
          <span>静态页 {{ result.cache.pages }} 份 · 编译模板 {{ result.cache.templates }} 份</span>
          <ElButton
            :disabled="
              receipt?.state === 'pending' || !(result.cache.templates || result.cache.pages)
            "
            :loading="busy"
            @click="invalidate"
            >刷新页面和模板</ElButton
          >
        </div>
        <OperationResult v-model="receipt" @success="refresh" />
      </ElCard>
      <ElCard shadow="never">
        <h2 class="record-title">连接与开关</h2>
        <ElAlert
          v-if="result.pendingMedia"
          :title="`有 ${result.pendingMedia} 个图片登记超过 5 分钟未完成，请核对文件与登记状态。`"
          type="warning"
          :closable="false"
        />
        <div class="desk-stats"
          ><span
            >旧站读取 <strong>{{ result.reader ? '已连接' : '未接入' }}</strong></span
          ><span
            >Web 统计最近入账 <strong>{{ result.lastActivity || '尚无数据' }}</strong></span
          ></div
        >
        <p class="record-note"
          >以下仅为配置状态，未尝试写入。具体操作仍取决于登录方式、账号授权、业务校验和子开关。</p
        >
        <div class="switch-grid"
          ><div v-for="(on, label) in result.switches" :key="label" class="page-line"
            ><span>{{ label }}</span
            ><ElTag :type="on ? 'success' : 'info'">{{ on ? '已配置' : '未开启' }}</ElTag></div
          ></div
        >
      </ElCard>
    </template>
    <ElDialog
      v-model="dialog"
      title="登记复核结论"
      width="min(94%,480px)"
      :close-on-click-modal="false"
      destroy-on-close
    >
      <div class="desk-info"
        ><p>操作号 {{ selected?.operationId }}</p
        ><p>不更改原审计或业务数据。请核对证据后登记，结论不能覆盖。</p>
        <ElSelect v-model="conclusion" placeholder="选择结论"
          ><ElOption v-for="(label, key) in choices" :key="key" :label="label" :value="key"
        /></ElSelect>
        <ElInput
          v-model="workOrder"
          maxlength="40"
          placeholder="内部工单号，如 OPS-123；不要填写个人信息"
        />
        <ElButton :loading="busy" type="primary" @click="save">已核对原业务，登记结论</ElButton>
      </div>
    </ElDialog>
  </div>
</template>
<script setup lang="ts">
  import { useConsoleQuery, confirmAction, sendCommand, type OpResult } from '@/api/console'
  import OperationResult from '../OperationResult.vue'
  import request from '@/utils/http'
  defineOptions({ name: 'AdminSystem' })
  const choices = { applied: '确认生效', absent: '确认未生效', repaired: '已另行修正' }
  const jobs = { archive: '最近归档作业', verify: '最近全量归档校验' }
  const heads = {
    matched: '指针一致',
    mismatch: '不一致，请核查',
    empty: '尚无记录',
    missing: '状态缺失'
  }
  type Item = {
    operationId: string
    action: string
    objectId: string
    actor: number
    created: string
    objectType?: string
  }
  type Check = {
    operationId: string
    reviewer: number
    conclusion: keyof typeof choices
    workOrder: string
    checked: string
  }
  type Health = {
    cache: null | { error?: string; pages: number; templates: number; version: string }
    pendingMedia: number
    pending: number
    previous: number
    overdueArchive: boolean
    lastEvent: string | null
    head: keyof typeof heads
    jobs: Record<keyof typeof jobs, { finished: string; succeeded: number; files: number } | null>
    reader: boolean
    lastActivity: string | null
    switches: Record<string, boolean>
    queue: Item[]
    oldQueue: Item[]
    checks: Check[]
  }
  const { failure, loading, load, result } = useConsoleQuery<Health>()
  const dialog = ref(false),
    busy = ref(false),
    selected = ref<Item>(),
    workOrder = ref(''),
    conclusion = ref<keyof typeof choices>()
  const refresh = () => load('/system/health')
  const receipt = ref<OpResult>()
  async function invalidate() {
    const cache = result.value?.cache
    if (!cache?.version || busy.value || receipt.value?.state === 'pending') return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `刷新 ${cache.pages} 份静态页和 ${cache.templates} 份模板？首次访问可能变慢。`
        ))
      )
        return
      receipt.value = await sendCommand('/system/cache', { version: cache.version })
      if (receipt.value.state === 'success') await refresh()
    } finally {
      busy.value = false
    }
  }
  onMounted(refresh)
  onActivated(() => {
    if (!loading.value) void refresh()
  })
  function open(row: Item) {
    selected.value = row
    workOrder.value = ''
    conclusion.value = undefined
    dialog.value = true
  }
  async function save() {
    if (busy.value || !selected.value || !conclusion.value) return
    if (!/^[A-Z][A-Z0-9_-]{3,39}$/.test(workOrder.value))
      return ElMessage.warning('请输入 4–40 位大写字母开头的工单号')
    busy.value = true
    try {
      if (!(await confirmAction(`按 ${workOrder.value} 登记为「${choices[conclusion.value]}」？`)))
        return
      await request.post({
        url: `/api/v2/admin/system/check/${selected.value.operationId}`,
        data: { workOrder: workOrder.value, conclusion: conclusion.value, confirm: true }
      })
      dialog.value = false
      await refresh()
    } finally {
      busy.value = false
    }
  }
</script>
<style scoped>
  .switch-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
    gap: 0 40px;
  }
  .record a {
    color: var(--el-color-primary);
  }
  summary {
    cursor: pointer;
  }
</style>
