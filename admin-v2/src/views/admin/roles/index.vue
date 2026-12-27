<template>
  <DeskPage
    title="角色与权限"
    placeholder="按原后台角色编码搜索"
    :loading="loading"
    :total="result?.total"
    :failure="failure"
    @query="(filter) => load('/roles', filter)"
  >
    <template #header>
      <a
        class="text-theme"
        href="/admin.php?p=/Role/index"
        target="_blank"
        rel="noopener noreferrer"
        >前往原后台管理角色 ↗</a
      >
    </template>
    <p class="record-note"
      >角色和区域从原后台实时读取。每个管理员在 V2
      的有效权限，还取决于当前账号、全部角色与负责的作品。</p
    >
    <article v-for="row in result?.records" :key="row.code" class="record">
      <div class="record-head"
        ><strong>角色 {{ row.code }}</strong
        ><ElTag>{{ row.levels.length }} 项原站授权</ElTag></div
      >
      <p>区域：{{ row.areas.join('、') || '未分配' }}</p>
      <details v-if="row.levels.length"
        ><summary class="cursor-pointer">查看原站授权路径</summary>
        <p v-for="level in row.levels" :key="level" class="record-note">{{ level }}</p>
      </details>
    </article>
  </DeskPage>
</template>
<script setup lang="ts">
  import DeskPage from '../DeskPage.vue'
  import { useConsoleQuery } from '@/api/console'
  import type { V2Page } from '@/api/admin-v2'
  defineOptions({ name: 'AdminRoles' })
  type Role = { code: string; areas: string[]; levels: string[] }
  const { result, loading, failure, load } = useConsoleQuery<V2Page<Role>>()
</script>
