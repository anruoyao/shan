<!-- 图标组件 -->
<template>
  <component
    v-if="icon && localIcons[icon]"
    :is="localIcons[icon]"
    v-bind="bindAttrs"
    aria-hidden="true"
    class="art-svg-icon inline"
    width="1em"
    height="1em"
  />
  <Icon v-else-if="icon" :icon="icon" v-bind="bindAttrs" class="art-svg-icon inline" />
</template>

<script setup lang="ts">
  import { Icon } from '@iconify/vue'
  import { localIcons } from './console-icons'

  defineOptions({ name: 'ArtSvgIcon', inheritAttrs: false })

  interface Props {
    /** Iconify icon name */
    icon?: string
  }

  defineProps<Props>()

  const attrs = useAttrs()

  const bindAttrs = computed<{ class: string; style: string }>(() => ({
    class: (attrs.class as string) || '',
    style: (attrs.style as string) || ''
  }))
</script>
