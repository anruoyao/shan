<template>
  <DeskPage
    ref="desk"
    :title="withdrawal ? '提现核对' : '充值订单'"
    :placeholder="
      lookup === 'order' ? '完整数字订单号' : lookup === 'idx' ? '记录编号' : '会员 UID'
    "
    :initial-keyword="uid"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    @query="fetchRows"
    @reset="reset"
  >
    <template #header>
      <ElButton v-if="permits('withdrawals.read') && permits('orders.read')" @click="toggle">{{
        withdrawal ? '查看充值' : '查看提现'
      }}</ElButton>
    </template>
    <template #filters="{ search }">
      <ElSelect v-model="lookup" aria-label="搜索类型" @change="search"
        ><ElOption value="order" label="按订单号查询" /><ElOption
          value="idx"
          label="按编号查询" /><ElOption value="uid" label="按 UID 查询"
      /></ElSelect>
      <ElSelect v-model="status" aria-label="到账状态" @change="search"
        ><ElOption value="" label="全部状态" /><ElOption
          v-for="(label, val) in states"
          :key="val"
          :label="label"
          :value="val"
      /></ElSelect>
      <ElSelect v-if="!withdrawal" v-model="method" aria-label="支付方式" @change="search"
        ><ElOption value="" label="全部方式" /><ElOption value="1" label="微信" /><ElOption
          value="2"
          label="支付宝"
      /></ElSelect>
    </template>
    <div v-if="result" class="desk-stats"
      ><span
        >筛选合计 <strong>¥{{ result.amount }}</strong></span
      ><span
        >{{ withdrawal ? '标记已付' : '已到账' }} <strong>¥{{ result.paid }}</strong></span
      ></div
    >
    <p class="record-note"
      >{{
        withdrawal
          ? '只读核对，不显示收款账号和备注。已付金额不计已取消申请，不代表银行已到账。'
          : '仅核对站内充值记录。支付渠道查单可能触发到账处理，须使用旧后台原流程。'
      }}筛选合计含已取消记录。</p
    >
    <article v-for="r in result?.records" :key="r.idx" class="record desk-row">
      <div
        ><h2 class="record-title">订单 {{ r.number }} · UID {{ r.uid }}</h2
        ><div class="record-note">#{{ r.idx }} · {{ r.create_time }}</div></div
      >
      <div>{{ withdrawal ? `${r.jb} 金币` : r.lx === '1' ? '微信' : '支付宝' }} · ¥{{ r.je }}</div>
      <div
        ><ElTag
          :type="r.state === 'paid' ? 'success' : r.state === 'cancelled' ? 'info' : 'warning'"
          >{{ r.state === 'unknown' ? '状态异常' : states[r.state] }}</ElTag
        ></div
      >
    </article>
  </DeskPage>
</template>
<script setup lang="ts">
  import { useRoute } from 'vue-router'
  import { permits, useConsoleQuery } from '@/api/console'
  import DeskPage from '../DeskPage.vue'
  defineOptions({ name: 'AdminOrders' })
  const withdrawal = ref(!permits('orders.read'))
  const states = computed(() =>
    withdrawal.value
      ? { paid: '已标付款', cancelled: '已取消', review: '付款异常', pending: '待处理' }
      : { paid: '已到账', cancelled: '已取消', review: '待核对', pending: '待确认' }
  )
  type Row = {
    idx: number
    number: string
    uid: number
    create_time: string
    lx: string
    je: string
    jb?: number
    state: keyof typeof states.value | 'unknown'
  }
  const route = useRoute(),
    desk = ref<InstanceType<typeof DeskPage>>()
  const uid = computed(() =>
    route.path === '/admin/orders' &&
    typeof route.query.uid === 'string' &&
    /^\d{1,10}$/.test(route.query.uid)
      ? route.query.uid
      : ''
  )
  const { result, loading, failure, load } = useConsoleQuery<{
    total: number
    records: Row[]
    amount: string
    paid: string
  }>('POST')
  const lookup = ref(uid.value ? 'uid' : 'order'),
    method = ref(''),
    status = ref('')
  function toggle() {
    withdrawal.value = !withdrawal.value
    desk.value?.reset()
  }
  function reset() {
    lookup.value = 'order'
    status.value = method.value = ''
  }
  watch(uid, () => {
    if (route.path === '/admin/orders') {
      reset()
      if (uid.value) {
        lookup.value = 'uid'
        withdrawal.value = !permits('orders.read')
      }
    }
  })
  function fetchRows(params: object) {
    void load(withdrawal.value ? '/withdrawals/search' : '/orders/search', {
      ...params,
      method: method.value,
      status: status.value,
      lookup: lookup.value
    })
  }
</script>
