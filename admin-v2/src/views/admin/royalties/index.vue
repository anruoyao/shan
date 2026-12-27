<template>
  <DeskPage
    ref="desk"
    title="稿费结算"
    book-link="/admin/royalties"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    @linked="view = 'books'"
    @query="fetchRows"
    @reset="reset"
    empty="该月暂未生成记录，可切换到「全部作品」核对。"
  >
    <template #filters="{ search }">
      <ElDatePicker
        v-model="period"
        type="month"
        value-format="YYYY-MM"
        :clearable="false"
        placeholder="默认上月"
        @change="search"
      />
      <ElSelect v-model="view" aria-label="统计范围" @change="search"
        ><ElOption value="monthly" label="月度汇总" /><ElOption
          value="pending"
          label="渠道待填" /><ElOption value="manual" label="人工调整" /><ElOption
          value="books"
          label="全部作品"
      /></ElSelect>
    </template>
    <template v-if="result">
      <div class="desk-stats"
        ><span>{{ result.period }} · {{ result.summary.calculatedCount }} 条已统计</span
        ><span
          >本站 <strong>¥{{ result.summary.dy }}</strong></span
        ><span
          >已授权渠道 <strong>¥{{ result.summary.qd }}</strong></span
        ><span
          >待填 <strong>{{ result.summary.pending }}</strong></span
        ></div
      >
      <p class="record-note"
        >按可见作品和当前作者汇总。月度估算、正式稿费单分开管理；这里不执行打款。</p
      >
      <article v-for="row in result.records" :key="row.id" class="record desk-row">
        <div
          ><strong class="record-title">{{ row.title }}</strong
          ><p class="record-note"
            >{{ row.author || '未署名' }} · #{{ row.id }} · 作者 UID {{ row.uid }}</p
          ></div
        >
        <div v-if="row.idx"
          ><div>本站 ¥{{ row.dy }} {{ row.dy_manual ? ' · 人工' : '' }}</div
          ><p class="record-note">渠道 {{ channelText(row) }}</p></div
        ><span v-else class="record-note">尚未统计</span>
        <div class="record-actions"
          ><ElButton type="primary" plain @click="open(row)">核对明细</ElButton></div
        >
      </article>
    </template>
    <ElDrawer
      v-model="drawer"
      title="稿费明细"
      :size="compact ? '100%' : 'min(680px,94vw)'"
      :before-close="close"
      :close-on-click-modal="false"
      destroy-on-close
    >
      <div v-loading="opening" class="shan-admin">
        <ElAlert v-if="openError" type="error" :closable="false" :title="openError" />
        <section v-if="detail" class="desk-info">
          <h2 class="record-title">{{ detail.book.title }} · {{ detail.period }}</h2>
          <div class="record-note"
            >作品 #{{ detail.book.id }} · 归属作者 {{ detail.book.uid }} ·
            {{ detail.channel ? '有渠道授权' : '未启用月度结算渠道' }}</div
          >
          <ElRadioGroup v-model="tab" :disabled="busy"
            ><ElRadioButton value="estimate">月度估算</ElRadioButton
            ><ElRadioButton value="ledger">正式稿费单</ElRadioButton></ElRadioGroup
          >
          <OperationResult v-model="op" @success="saved" />
          <template v-if="tab === 'estimate'">
            <dl v-if="detail.stat" class="desk-field">
              <dt>订阅流水</dt><dd>¥{{ detail.stat.gross_rmb }}</dd> <dt>本站计算值</dt
              ><dd>¥{{ detail.stat.calculated }}</dd> <dt>本站采用值</dt
              ><dd>¥{{ detail.stat.dy }} · {{ detail.stat.dy_manual ? '人工' : '自动' }}</dd>
              <dt>渠道账单</dt
              ><dd>{{ channelText(detail.stat) }} {{ detail.stat.qd_manual ? ' · 人工' : '' }}</dd>
              <dt>计算版本</dt><dd>{{ detail.stat.formula_version }}</dd> <dt>最近更新</dt
              ><dd>{{ detail.stat.update_time }}</dd>
            </dl>
            <p v-else>当前作者该月没有统计记录。</p>
            <template v-if="detail.monthlyWrite && op?.state !== 'pending'">
              <ElForm v-if="detail.stat" label-position="top" :disabled="busy">
                <ElFormItem label="本站稿费（元）"
                  ><ElInput v-model.trim="dy" inputmode="decimal" maxlength="16"
                /></ElFormItem>
                <ElFormItem v-if="detail.channel" label="渠道账单（元）"
                  ><ElInput
                    v-model.trim="qd"
                    inputmode="decimal"
                    maxlength="16"
                    placeholder="留空为待填写，0 为已确认零元"
                /></ElFormItem>
                <p v-else class="record-note">未开通月度渠道，历史手填值将保留。</p>
              </ElForm>
              <div class="record-actions">
                <ElButton
                  v-if="detail.stat && detail.channel"
                  :disabled="busy"
                  type="primary"
                  @click="act('save_qd')"
                  >只保存渠道</ElButton
                >
                <ElButton v-if="detail.stat" :disabled="busy" @click="act('save')"
                  >人工调整</ElButton
                >
                <ElButton v-if="detail.stat?.dy_manual" :disabled="busy" @click="act('reset_dy')"
                  >恢复自动值</ElButton
                >
                <ElButton v-if="detail.canCalculate" :disabled="busy" @click="act('calculate')"
                  >重新统计</ElButton
                >
              </div>
            </template>
            <p v-else-if="!detail.monthlyWrite" class="record-note"
              >当前仅可查看，修改需要原后台相应权限并开启月度写入。</p
            >
          </template>
          <template v-else>
            <ElAlert
              title="正式单会影响作者稿费积分，不会自动转账。估算值不会写进正式单。"
              :closable="false"
              type="warning"
            />
            <template v-if="form">
              <ElForm label-position="top" :disabled="busy" @submit.prevent>
                <ElFormItem v-for="(name, key) in labels" :key="key" :label="name"
                  ><ElInput v-model.trim="form[key]" maxlength="255"
                /></ElFormItem>
                <ElFormItem label="结算时间（北京）"
                  ><ElDatePicker
                    v-model="form.update_time"
                    type="datetime"
                    value-format="YYYY-MM-DD HH:mm:ss"
                    :clearable="false"
                /></ElFormItem>
              </ElForm>
              <div class="record-actions"
                ><ElButton @click="form = undefined" :disabled="busy">取消</ElButton
                ><ElButton
                  type="primary"
                  :disabled="busy || op?.state === 'pending'"
                  @click="act(recordId ? 'edit' : 'add')"
                  >保存正式单</ElButton
                ></div
              >
            </template>
            <template v-else>
              <ElButton
                v-if="detail.ledgerWrite"
                plain
                type="primary"
                :disabled="busy"
                @click="edit()"
                >新增正式稿费单</ElButton
              >
              <p v-if="detail.truncated" class="record-note">仅展示最近 200 份正式单。</p>
              <ElEmpty v-if="!detail.records.length" description="该作者在本书还没有正式稿费单" />
              <article v-for="r in detail.records" :key="r.idx" class="record">
                <div class="record-head"
                  ><strong>{{ r.yf }} · {{ r.mc || '稿费' }}</strong
                  ><b>¥{{ r.je }}</b></div
                >
                <p>订阅 {{ r.dy || '—' }} · 渠道 {{ r.qd || '—' }} · 激励 {{ r.pt || '—' }}</p>
                <div class="record-note">#{{ r.idx }} · {{ r.update_time }}</div>
                <div v-if="detail.ledgerWrite && op?.state !== 'pending'" class="record-actions"
                  ><ElButton :disabled="busy" @click="edit(r)">编辑</ElButton
                  ><ElButton type="danger" text :disabled="busy" @click="act('delete', r)"
                    >删除</ElButton
                  ></div
                >
              </article>
            </template>
          </template>
        </section>
      </div>
    </ElDrawer>
  </DeskPage>
</template>
<script setup lang="ts">
  import { confirmAction, sendCommand, useConsoleQuery, type OpResult } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  import DeskPage from '../DeskPage.vue'
  import OperationResult from '../OperationResult.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  defineOptions({ name: 'AdminRoyalties' })
  const labels = {
    yf: '月份',
    mc: '名称',
    je: '发放总金额（元）',
    dy: '订阅收入（元）',
    qd: '渠道收入（元）',
    pt: '平台激励（元）'
  }
  type Entry = Record<keyof typeof labels | 'update_time', string>
  type RecordEntry = Entry & { idx: number }
  type Book = { id: number; uid: number; title: string; author: string }
  type Stat = {
    idx: number
    dy: string
    qd: string | null
    calculated: string
    gross_rmb: string
    channel_enabled: number
    dy_manual: number
    qd_manual: number
    update_time: string
    formula_version: string
  }
  type Detail = {
    book: Book
    version: string
    period: string
    stat: Stat | null
    records: RecordEntry[]
    truncated: boolean
    channel: boolean
    monthlyWrite: boolean
    ledgerWrite: boolean
    canCalculate: boolean
  }
  type Page = V2Page<Book & Stat> & {
    period: string
    summary: { dy: string; qd: string; pending: number; calculatedCount: number }
  }
  const { compact } = useConsoleLayout()
  const desk = ref<InstanceType<typeof DeskPage>>()
  const { result, loading, failure, load } = useConsoleQuery<Page>()
  const {
    result: detail,
    loading: opening,
    failure: openError,
    load: inspect,
    clear
  } = useConsoleQuery<Detail>()
  const period = ref(''),
    view = ref('monthly'),
    tab = ref('estimate'),
    drawer = ref(false),
    busy = ref(false)
  const path = ref(''),
    month = ref(''),
    dy = ref(''),
    qd = ref(''),
    form = ref<Entry>(),
    recordId = ref<number>(),
    op = ref<OpResult>()
  const channelText = (s: Stat) =>
    s.qd != null && (s.channel_enabled || s.qd_manual)
      ? '¥' + s.qd
      : s.channel_enabled
        ? '待填写'
        : '无授权'
  function reset() {
    period.value = ''
    view.value = 'monthly'
  }
  async function fetchRows(params: object) {
    await load('/royalties', { ...params, view: view.value, period: period.value })
    if (result.value) period.value = result.value.period
  }
  function open(row: Book) {
    if (!result.value) return
    path.value = `/royalties/${row.id}`
    month.value = result.value.period
    op.value = undefined
    tab.value = 'estimate'
    drawer.value = true
    void reload()
  }
  async function reload() {
    form.value = undefined
    await inspect(path.value, { period: month.value })
    dy.value = detail.value?.stat?.dy ?? ''
    qd.value = detail.value?.channel ? (detail.value?.stat?.qd ?? '') : ''
  }
  function close(done: () => void) {
    if (!busy.value) {
      clear()
      form.value = undefined
      dy.value = qd.value = ''
      done()
    }
  }
  function saved() {
    desk.value?.refresh()
    void reload()
  }
  function edit(item?: RecordEntry) {
    recordId.value = item?.idx
    form.value = item
      ? {
          yf: item.yf,
          mc: item.mc,
          je: item.je,
          dy: item.dy,
          qd: item.qd,
          pt: item.pt,
          update_time: item.update_time
        }
      : {
          yf: month.value,
          mc: '',
          je: '',
          dy: '',
          qd: '',
          pt: '',
          update_time: new Date(Date.now() + 28800000).toISOString().slice(0, 19).replace('T', ' ')
        }
  }
  async function act(action: string, row?: RecordEntry) {
    const d = detail.value
    if (!d || busy.value || op.value?.state === 'pending') return
    const bill = qd.value ? `¥${qd.value}` : '待填写（空值）'
    const texts: Record<string, string> = {
      save_qd: `仅调整渠道至 ${bill}，不改本站值`,
      save: `将本站值人工调整至 ¥${dy.value}${d.channel ? '，渠道 ' + bill : ''}`,
      reset_dy: `恢复本站计算值 ¥${d.stat?.calculated}`,
      calculate: '按原有订阅、打赏、月票口径重算本书，保留手工调整',
      add: `新增 ${form.value?.yf} 正式稿费单 ¥${form.value?.je}`,
      edit: `更改正式单 #${recordId.value} 总金额为 ¥${form.value?.je}`,
      delete: `永久删除 ${row?.yf} 正式单 #${row?.idx}（¥${row?.je}），将影响积分`
    }
    const data =
      action === 'save'
        ? { dy: dy.value, qd: qd.value }
        : action === 'save_qd'
          ? { qd: qd.value }
          : action === 'add'
            ? { record: form.value }
            : action === 'edit'
              ? { record: form.value, idx: recordId.value }
              : action === 'delete'
                ? { idx: row?.idx }
                : {}
    busy.value = true
    try {
      const notice =
        action === 'add' && d.book.uid > 4 ? '新增成功后，系统会通过站内信通知作者。' : ''
      if (
        !(await confirmAction(
          `《${d.book.title}》 · 作者 ${d.book.uid} · ${d.period}：${texts[action]}？${notice}`,
          '复核稿费'
        ))
      )
        return
      op.value = await sendCommand(path.value, {
        action,
        period: d.period,
        version: d.version,
        ...data
      })
      if (op.value.state === 'success') saved()
    } finally {
      busy.value = false
    }
  }
</script>
