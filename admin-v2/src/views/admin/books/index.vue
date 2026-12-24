<template>
  <div class="page-wrap">
    <ElPageHeader content="作品管理" />
    <p class="mt-2 mb-4 text-gray-500">只读查看旧站作品；编辑、删除和章节操作会继续留在原有业务入口。</p>
    <ElCard shadow="never">
      <ElForm inline @submit.prevent="load">
        <ElFormItem label="关键词"><ElInput v-model="keyword" clearable placeholder="书名或作者" @keyup.enter="search" /></ElFormItem>
        <ElFormItem><ElButton type="primary" @click="search">查询</ElButton><ElButton @click="reset">重置</ElButton></ElFormItem>
      </ElForm>
      <ElAlert v-if="!connected && !loading" type="warning" :closable="false" title="尚未配置旧站只读连接；新后台自身已连接，但当前数据库没有可读取的作品表。" class="mb-3" />
      <ElTable :data="rows" v-loading="loading" row-key="id" stripe>
        <ElTableColumn prop="id" label="作品编号" width="120" />
        <ElTableColumn prop="title" label="作品名称" min-width="260" show-overflow-tooltip />
        <ElTableColumn prop="author" label="作者" min-width="180" />
        <ElTableColumn prop="uid" label="作者账号编号" min-width="160" />
        <ElTableColumn label="状态" width="120"><template #default="{ row }">{{ statusText(row.status) }}</template></ElTableColumn>
        <ElTableColumn prop="update_time" label="最近更新" min-width="180" />
      </ElTable>
      <div class="mt-4 flex justify-end"><ElPagination v-model:current-page="current" v-model:page-size="size" :total="total" :page-sizes="[10, 20, 50, 100]" layout="total, sizes, prev, pager, next" @current-change="load" @size-change="search" /></div>
    </ElCard>
  </div>
</template>

<script setup lang="ts">
  import { fetchV2Books, type V2Book } from '@/api/admin-v2'
  defineOptions({ name: 'AdminBooks' })
  const loading = ref(false)
  const keyword = ref('')
  const rows = ref<V2Book[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const connected = ref(true)
  const load = async () => {
    loading.value = true
    try {
      const result = await fetchV2Books({ current: current.value, size: size.value, keyword: keyword.value })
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
