<template>
  <main class="shan-admin">
    <header class="page-line"
      ><h1>{{ title }}</h1
      ><slot name="header"
    /></header>
    <ElCard shadow="never">
      <form v-if="!hideSearch" class="filter-bar" @submit.prevent="search">
        <ElInput
          v-model.trim="keyword"
          clearable
          maxlength="250"
          :placeholder="placeholder || '书名、署名前缀或作品编号'"
          @clear="search"
        />
        <slot name="filters" :search="search" />
        <ElButton type="primary" native-type="submit">查询</ElButton>
        <ElButton @click="reset">重置</ElButton>
      </form>
      <ElAlert v-if="failure" :closable="false" :title="failure" type="error" />
      <div v-loading="loading" class="record-list">
        <slot />
        <ElEmpty
          v-if="total === 0 && !loading && !failure"
          :description="empty || '没有符合条件的记录'"
        />
      </div>
      <ElPagination
        v-if="total"
        v-model:current-page="page"
        class="mt-4"
        :page-size="20"
        :total="total"
        :layout="compact ? 'total,prev,slot,next' : 'total,prev,pager,next'"
        @current-change="refresh"
        ><span>{{ page }} / {{ Math.ceil(total / 20) }}</span></ElPagination
      >
    </ElCard>
  </main>
</template>
<script setup lang="ts">
  import { useRoute } from 'vue-router'
  import { useConsoleLayout } from './useConsoleLayout'
  const { compact } = useConsoleLayout()
  const props = defineProps<{
    title: string
    loading: boolean
    failure: string
    total?: number
    placeholder?: string
    initialKeyword?: string
    hideSearch?: boolean
    empty?: string
    bookLink?: string
  }>()
  const emit = defineEmits<{
    query: [filter: { keyword: string; current: number }]
    reset: []
    linked: [book: string]
  }>()
  const keyword = ref(props.initialKeyword || ''),
    page = ref(1)
  const route = useRoute()
  function search() {
    page.value = 1
    refresh()
  }
  function refresh() {
    emit('query', { current: page.value, keyword: keyword.value })
  }
  function reset() {
    keyword.value = ''
    emit('reset')
    search()
  }
  function linked() {
    if (
      props.bookLink &&
      route.path === props.bookLink &&
      typeof route.query.book === 'string' &&
      /^\d{1,10}$/.test(route.query.book)
    ) {
      keyword.value = route.query.book
      emit('linked', keyword.value)
      return true
    }
    return false
  }
  onMounted(() => {
    linked()
    search()
  })
  watch(
    () => props.initialKeyword,
    (value) => {
      if (value !== undefined) {
        keyword.value = value
        search()
      }
    }
  )
  watch(
    () => route.fullPath,
    () => {
      if (linked()) search()
    }
  )
  defineExpose({ refresh, search, reset })
</script>
