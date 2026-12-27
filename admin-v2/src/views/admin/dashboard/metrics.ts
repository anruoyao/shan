export const periods = [
  { label: '今日', value: '1' },
  { label: '近 7 日', value: '7' },
  { label: '近 30 日', value: '30' }
]
export const surfaces = [
  { label: '全部', value: 'all' },
  { label: '电脑', value: 'pc' },
  { label: '移动', value: 'wap' },
  { label: 'App', value: 'app' }
]
export const number = (n?: number | null) => (n == null ? '—' : n.toLocaleString('zh-CN'))
export const duration = (n: number | null) =>
  n == null
    ? '—'
    : n >= 3600
      ? `${Math.floor(n / 3600)}时${Math.floor((n % 3600) / 60)}分`
      : n >= 60
        ? `${Math.floor(n / 60)}分${n % 60}秒`
        : `${n}秒`
