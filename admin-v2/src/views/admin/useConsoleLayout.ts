import { useMediaQuery } from '@vueuse/core'
import { computed } from 'vue'

export function useConsoleLayout() {
  const compact = useMediaQuery('(max-width: 767px)')
  const wide = useMediaQuery('(min-width: 1200px)')
  const pager = computed(() =>
    compact.value ? 'total, prev, slot, next' : 'total, sizes, prev, pager, next'
  )
  return { compact, wide, pager }
}
