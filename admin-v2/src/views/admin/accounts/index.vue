<template>
  <DeskPage
    title="管理员"
    placeholder="原后台账号或管理员编码"
    :loading="loading"
    :total="result?.total"
    :failure="failure"
    @query="(filter) => load('/accounts', filter)"
  >
    <template #header>
      <a
        class="text-theme"
        href="/admin.php?p=/User/index"
        target="_blank"
        rel="noopener noreferrer"
        >前往原后台管理账号 ↗</a
      >
    </template>
    <p class="record-note">两版后台共用这份名单。账号新增、停用、改密及角色分配都在原后台办理。</p>
    <article class="record" v-for="row in result?.records" :key="row.id">
      <div class="record-head"
        ><strong>{{ row.name }}</strong
        ><ElTag :type="Number(row.active) === 1 ? 'success' : 'info'">{{
          Number(row.active) === 1 ? '启用' : '停用'
        }}</ElTag></div
      >
      <div class="record-actions"
        ><span class="record-note"
          >编码 {{ row.code }} · 角色 {{ row.roles.join('、') || '未分配' }}</span
        >
        <ElButton v-if="Number(row.active) === 1" type="primary" link @click="inspect(row.id)"
          >查看有效权限</ElButton
        >
      </div>
    </article>
    <ElDrawer
      v-model="show"
      title="有效权限"
      append-to-body
      size="min(100%, 520px)"
      @closed="clear"
    >
      <section class="shan-admin" v-loading="busy">
        <ElAlert v-if="error" :closable="false" type="warning" :title="error" />
        <template v-if="grants">
          <article class="record">
            <strong
              >{{ grants.name }} ·
              {{ grants.founder ? '总管理员' : grants.roles.join('、') }}</strong
            >
            <p>区域：{{ grants.areas.join('、') }}</p>
            <p class="record-note"
              >{{ grants.actions.length }} 项授权。写入时还将核对业务开关、对象归属及当前状态。</p
            >
          </article>
          <article class="record" v-for="item of grants.actions" :key="item.code"
            ><span>{{ item.label }}</span
            ><span class="record-note">{{ item.code }}</span></article
          >
        </template>
      </section>
    </ElDrawer>
  </DeskPage>
</template>
<script setup lang="ts">
  import DeskPage from '../DeskPage.vue'
  import { useConsoleQuery } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  defineOptions({ name: 'AdminAccounts' })
  type Operator = {
    id: number
    code: string
    name: string
    active: number | string
    roles: string[]
  }
  type Grants = {
    name: string
    roles: string[]
    areas: string[]
    founder: boolean
    actions: { code: string; label: string }[]
  }
  const { result, loading, failure, load } = useConsoleQuery<V2Page<Operator>>()
  const {
    result: grants,
    loading: busy,
    failure: error,
    load: showGrants,
    clear
  } = useConsoleQuery<Grants>()
  const show = ref(false)
  function inspect(id: number) {
    show.value = true
    void showGrants(`/accounts/${id}/permissions`)
  }
</script>
