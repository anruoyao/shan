<template>
  <span class="console-brand" :class="{ stacked }">
    <span>{{ short ? '山海书盟' : AppConfig.systemInfo.name }}</span>
    <span class="release" :aria-label="`版本 ${AppConfig.systemInfo.version}`"
      >v{{ AppConfig.systemInfo.version }}</span
    >
  </span>
</template>

<script setup lang="ts">
  import AppConfig from '@/config'
  defineProps<{ stacked?: boolean; short?: boolean }>()
</script>

<style scoped>
  .console-brand {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    vertical-align: middle;
    white-space: nowrap;
    line-height: 1.22;
    font-weight: 600;
  }
  .release {
    border-radius: 5px;
    background: var(--el-color-primary-light-9);
    padding: 2px 6px;
    color: color-mix(in srgb, var(--el-color-primary) 65%, var(--el-text-color-primary));
    font:
      600 11px/1.2 ui-monospace,
      monospace;
    letter-spacing: 0;
  }
  .stacked {
    flex-direction: column;
    align-items: flex-start;
    gap: 3px;
    font-size: 15px;
  }
  @media (max-width: 370px) {
    .console-brand {
      gap: 5px;
      font-size: 14px;
    }
    .stacked {
      gap: 2px;
    }
  }
</style>
