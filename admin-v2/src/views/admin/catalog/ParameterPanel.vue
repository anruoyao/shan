<template>
  <ElCard shadow="never" v-loading="loading">
    <header class="page-line"
      ><h2>全局参数核对</h2><ElButton @click="refresh">刷新</ElButton></header
    >
    <ElAlert v-if="failure" type="error" :title="failure" :closable="false" />
    <p class="record-note"
      >只核对数据库里的设置，不代表缓存已生效或服务可用。未登记的参数可能使用默认值。敏感内容不显示，变更请走旧后台「全局配置
      → 系统参数」。</p
    >
    <div class="groups">
      <section v-for="group of result" :key="group.title" class="record">
        <h3 class="record-title">{{ group.title }}</h3>
        <dl
          ><div class="record-head" v-for="item of group.items" :key="item.label">
            <dt>{{ item.label }}</dt
            ><dd :class="{ check: item.status === '请核对' }">{{ item.status }}</dd>
          </div></dl
        >
      </section>
    </div>
  </ElCard>
</template>
<script setup lang="ts">
  import { useConsoleQuery } from '@/api/console'
  type Group = { title: string; items: { label: string; status: string }[] }
  const { result, loading, failure, load } = useConsoleQuery<Group[]>()
  const refresh = () => load('/catalog/parameters')
  onMounted(refresh)
</script>
<style lang="scss" scoped>
  .groups {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr));
    gap: 0 40px;
  }
  dl {
    margin-top: 8px;
    line-height: 2;
    color: var(--el-text-color-regular);
  }
  dd {
    margin: 0;
    color: var(--el-text-color-primary);
  }
  .check {
    color: var(--el-color-warning);
  }
</style>
