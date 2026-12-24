<template>
  <div class="page-wrap">
    <ElPageHeader content="作者管理" />
    <p class="mt-2 mb-4 text-gray-500">只读查看旧站作者资料；编辑仍使用原后台/作者端入口。</p>
    <ElCard shadow="never">
      <ElForm inline @submit.prevent="load">
        <ElFormItem label="关键词"><ElInput v-model="keyword" clearable placeholder="账号、昵称或作者编号" @keyup.enter="search" /></ElFormItem>
        <ElFormItem><ElButton type="primary" @click="search">查询</ElButton><ElButton @click="reset">重置</ElButton></ElFormItem>
      </ElForm>
      <ElAlert v-if="!connected && !loading" type="warning" :closable="false" title="尚未配置旧站只读连接；新后台自身已连接，但当前数据库没有可读取的作者表。" class="mb-3" />
      <ElTable :data="rows" v-loading="loading" row-key="id" stripe>
        <ElTableColumn prop="id" label="作者编号" width="120" />
        <ElTableColumn prop="username" label="登录账号" min-width="180" />
        <ElTableColumn prop="nickname" label="作者昵称" min-width="180" />
        <ElTableColumn prop="ucode" label="作者标识" min-width="180" />
        <ElTableColumn label="状态" width="120"><template #default="{ row }">{{ statusText(row.status) }}</template></ElTableColumn>
      </ElTable>
      <div class="mt-4 flex justify-end"><ElPagination v-model:current-page="current" v-model:page-size="size" :total="total" :page-sizes="[10, 20, 50, 100]" layout="total, sizes, prev, pager, next" @current-change="load" @size-change="search" /></div>
    </ElCard>
  </div>
</template>

<script setup lang="ts">
  import { fetchV2Authors, type V2Author } from '@/api/admin-v2'
  defineOptions({ name: 'AdminAuthors' })
  const loading = ref(false)
  const keyword = ref('')
  const rows = ref<V2Author[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const connected = ref(true)
  const load = async () => {
    loading.value = true
    try {
      const result = await fetchV2Authors({ current: current.value, size: size.value, keyword: keyword.value })
      rows.value = result.records
      total.value = result.total
      connected.value = result.connected !== false
    } finally { loading.value = false }
  }
  const search = () => { current.value = 1; void load() }
  const reset = () => { keyword.value = ''; search() }
  const statusText = (status: unknown) => status === undefined || status === null || status === '' ? '—' : String(status)
  onMounted(load)
</script>

<style scoped>.page-wrap { padding: 4px; }</style>
