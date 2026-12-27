<template>
  <ElButton text type="primary" @click="opened = true">从图片素材选择</ElButton>
  <ElDrawer
    v-model="opened"
    title="选择公开图片"
    append-to-body
    destroy-on-close
    :size="compact ? '100%' : 'min(900px,94vw)'"
  >
    <MediaLibrary pick @selected="select" />
  </ElDrawer>
</template>
<script setup lang="ts">
  import MediaLibrary from './MediaLibrary.vue'
  import { useConsoleLayout } from '../useConsoleLayout'
  const { compact } = useConsoleLayout()
  const opened = ref(false)
  const src = defineModel<string>()
  function select(value: string) {
    src.value = value
    opened.value = false
  }
</script>
