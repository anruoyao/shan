<template>
  <header class="detail-heading" :class="kind">
    <button
      v-if="src && !failed"
      type="button"
      class="artwork"
      :aria-label="`放大查看${label}`"
      :disabled="!ready"
      @click="viewing = true"
    >
      <img
        :key="src"
        :src="src"
        :alt="label"
        decoding="async"
        referrerpolicy="no-referrer"
        @load="ready = true"
        @error="failed = true"
      />
      <span v-if="ready" class="magnifier" aria-hidden="true"><ZoomIn /></span>
    </button>
    <div v-else class="artwork fallback" role="img" :aria-label="`暂无${label}`">
      <template v-if="isAuthor">
        <span v-if="initial">{{ initial }}</span>
        <UserFilled v-else />
      </template>
      <template v-else
        ><Reading /><span>{{ failed ? '封面不可用' : '暂无封面' }}</span></template
      >
    </div>
    <div class="identity">
      <h2>{{ name || (isAuthor ? '未署名' : '未命名作品') }}</h2>
      <slot />
      <div class="identity-meta">
        <slot name="status" />
        <span>{{ isAuthor ? '作者' : '作品' }}编号 {{ code }}</span>
      </div>
    </div>
    <ElImageViewer
      v-if="viewing && src"
      :url-list="[src]"
      teleported
      hide-on-click-modal
      @close="viewing = false"
    />
  </header>
</template>

<script setup lang="ts">
  import { Reading, UserFilled, ZoomIn } from '@element-plus/icons-vue'

  const props = defineProps<{
    kind: 'author' | 'book'
    src?: string
    name?: string
    code: string | number
  }>()
  const isAuthor = computed(() => props.kind === 'author')
  const label = computed(() => (isAuthor.value ? '作者头像' : '作品封面'))
  const initial = computed(() => props.name?.trim().match(/^[\p{L}\p{N}]/u)?.[0])
  const ready = ref(false)
  const viewing = ref(false)
  const failed = ref(false)
  watch(
    () => props.src,
    () => {
      ready.value = viewing.value = failed.value = false
    }
  )
</script>

<style scoped>
  .detail-heading {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: clamp(14px, 4vw, 22px);
    align-items: center;
    padding: 4px 0 20px;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
  .identity {
    display: grid;
    gap: 8px;
    font-size: 14px;
    line-height: 1.5;
    color: var(--el-text-color-regular);
    overflow-wrap: anywhere;
  }
  h2 {
    font-size: clamp(18px, 4vw, 21px);
    font-weight: 650;
    line-height: 1.42;
    color: var(--el-text-color-primary);
    text-wrap: pretty;
  }
  .identity-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 12px;
    align-items: center;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }
  .artwork {
    position: relative;
    display: grid;
    place-content: center;
    padding: 0;
    color: var(--shan-ink);
    background: var(--el-fill-color-light);
  }
  .author .artwork {
    width: clamp(66px, 19vw, 80px);
    aspect-ratio: 1;
    border-radius: 50%;
    box-shadow:
      0 0 0 3px var(--el-bg-color),
      0 0 0 4px var(--el-color-primary-light-8);
  }
  .book .artwork {
    width: clamp(84px, 25vw, 112px);
    aspect-ratio: 3 / 4;
    border-radius: 3px 7px 7px 3px;
    box-shadow:
      0 4px 12px rgb(15 42 85 / 12%),
      0 0 0 1px var(--el-border-color-lighter);
  }
  .artwork img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: contain;
    border-radius: inherit;
  }
  .author img {
    object-fit: cover;
  }
  button.artwork:enabled {
    cursor: zoom-in;
  }
  .magnifier {
    position: absolute;
    right: -3px;
    bottom: -3px;
    width: 24px;
    height: 24px;
    padding: 4px;
    color: var(--el-text-color-regular);
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 50%;
    box-shadow: 0 1px 4px rgb(15 42 85 / 15%);
  }
  .fallback {
    justify-items: center;
    gap: 6px;
    font-size: 12px;
    background: var(--el-color-primary-light-9);
  }
  .author .fallback {
    font-size: 28px;
    font-weight: 600;
  }
  .fallback svg {
    width: 26px;
  }
</style>
