<template>
  <details @toggle="toggled" class="legacy-counts">
    <summary>旧版统计 · 会员与页面访问</summary>
    <p v-if="failure" role="alert">{{ failure }}</p>
    <section v-if="result">
      <p v-for="text in result.warnings" :key="text">{{ text }}</p>
      <p v-if="result.members"
        >会员总计 {{ number(result.members.total) }}，今日新增
        {{ number(result.members.today) }}，昨日新增
        {{ number(result.members.yesterday) }}。最近登录日期为今日的账号
        {{ number(result.members.logged) }}，其中
        {{ number(result.members.newcomers) }} 个今天注册。</p
      >
      <template v-if="result.traffic">
        <p
          >旧站最后更新：{{ result.traffic.last_time || '未记录' }}。旧 IP
          按浏览器与网络信息粗略累积，不能等同于去重读者，不混入新在线人数及日活。</p
        >
        <table
          ><thead
            ><tr><th>旧版口径</th><th>累计</th><th>更新日</th><th>前一日</th></tr></thead
          >
          <tbody
            ><tr
              ><th>页面浏览</th><td>{{ number(result.traffic.all_pv) }}</td
              ><td>{{ number(result.traffic.today_pv) }}</td
              ><td>{{ number(result.traffic.yesterday_pv) }}</td></tr
            >
            <tr
              ><th>IP 计数</th><td>{{ number(result.traffic.all_ip) }}</td
              ><td>{{ number(result.traffic.today_ip) }}</td
              ><td>{{ number(result.traffic.yesterday_ip) }}</td></tr
            ></tbody
          >
        </table>
      </template>
      <p v-else>旧站暂无 PV 记录。</p>
    </section>
    <ElButton :loading="loading" @click="refresh">更新旧版计数</ElButton>
  </details>
</template>
<script setup lang="ts">
  import { useConsoleQuery } from '@/api/console'
  import { number } from './metrics'
  const { result, loading, failure, load, clear } = useConsoleQuery<{
    warnings: string[]
    members: Record<'total' | 'today' | 'yesterday' | 'logged' | 'newcomers', number> | null
    traffic:
      | ({ last_time: string } & Record<
          'all_ip' | 'today_ip' | 'yesterday_ip' | 'all_pv' | 'today_pv' | 'yesterday_pv',
          number
        >)
      | null
  }>()
  const refresh = () => load('/insights/legacy')
  function toggled(e: Event) {
    if ((e.target as HTMLDetailsElement).open) void refresh()
    else clear()
  }
</script>
<style scoped>
  summary {
    cursor: pointer;
    min-height: 36px;
    line-height: 2;
  }
  .legacy-counts {
    line-height: 1.8;
    overflow-wrap: anywhere;
  }
  section {
    overflow-x: auto;
  }
  table {
    font-variant-numeric: tabular-nums;
    width: 100%;
    margin: 12px 0;
  }
  th,
  td {
    text-align: right;
    padding: 5px;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
  tr > :first-child {
    text-align: left;
  }
</style>
