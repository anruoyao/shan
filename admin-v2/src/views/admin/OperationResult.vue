<template>
  <div v-if="result" role="status" class="operation-result">
    <ElAlert
      :type="
        result.state === 'success' ? 'success' : result.state === 'failed' ? 'error' : 'warning'
      "
      :closable="false"
      :title="label"
    />
    <span v-if="result.state !== 'failed'">编号 {{ result.operationId }}</span>
    <ElButton v-if="result.state === 'pending'" text :loading="busy" @click="check"
      >查询结果</ElButton
    >
  </div>
</template>
<script setup lang="ts">
  import { type OpResult, queryConsole, explain } from '@/api/console'
  const result = defineModel<OpResult>()
  const busy = ref(false)
  const emit = defineEmits<{ success: [] }>()
  const label = computed(() =>
    result.value?.state === 'pending'
      ? `${result.value.message || ''} 提交结果待核实，请保存编号，不要重复操作。`
      : result.value?.state === 'success'
        ? result.value.message || '已提交'
        : result.value?.message || '未提交，请重新打开核实。'
  )
  async function check() {
    const id = result.value?.operationId
    if (!id) return
    busy.value = true
    try {
      const current = await queryConsole<OpResult>(`/operations/${id}`)
      if (result.value?.operationId !== id) return
      result.value = current
      if (current.state === 'success') emit('success')
    } catch (e) {
      ElMessage.warning(explain(e))
    } finally {
      busy.value = false
    }
  }
</script>
<style scoped>
  .operation-result {
    font-size: 13px;
    overflow-wrap: anywhere;
    margin: 10px 0;
    color: var(--el-text-color-secondary);
  }
</style>
