import request from '@/utils/http'
import { HttpError } from '@/utils/http/error'
import { useUserStore } from '@/store/modules/user'
import { ElMessageBox } from 'element-plus'

const api = '/api/v2/admin'
export const permits = (permission: string) => {
  const { info } = useUserStore()
  return !!(info.roles?.includes('super_admin') || info.buttons?.includes(permission))
}

export const queryConsole = <T>(path: string, params?: object, signal?: AbortSignal) =>
  request.get<T>({ url: api + path, params, signal, showErrorMessage: false })

export const explain = (error: unknown) =>
  error instanceof Error ? error.message : '请求未完成，请稍后重试。'

export function useConsoleQuery<T>(method: 'GET' | 'POST' = 'GET') {
  const result = shallowRef<T>()
  const loading = ref(false)
  const failure = ref('')
  let task: AbortController | undefined
  function clear() {
    task?.abort()
    failure.value = ''
    loading.value = false
    result.value = undefined
  }
  async function load(path: string, params?: object) {
    clear()
    const next = (task = new AbortController())
    loading.value = true
    try {
      const data =
        method === 'POST'
          ? await request.post<T>({
              url: api + path,
              data: params,
              signal: next.signal,
              showErrorMessage: false
            })
          : await queryConsole<T>(path, params, next.signal)
      if (!next.signal.aborted) result.value = data
    } catch (error) {
      if (!next.signal.aborted) failure.value = explain(error)
    } finally {
      if (!next.signal.aborted) loading.value = false
    }
  }
  onBeforeUnmount(clear)
  return { result, loading, failure, load, clear }
}

export type OpResult = {
  operationId: string
  objectId?: string
  state: 'success' | 'pending' | 'failed'
  message?: string
}
export const confirmAction = (message: string, title = '确认操作') =>
  ElMessageBox.confirm(message, title, {
    type: 'warning',
    confirmButtonText: '确认提交',
    cancelButtonText: '返回核对',
    closeOnClickModal: false
  }).then(
    () => true,
    () => false
  )

export async function sendCommand(
  path: string,
  data: object,
  method: 'POST' | 'PUT' = 'POST'
): Promise<OpResult> {
  const operationId = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) =>
    b.toString(16).padStart(2, '0')
  ).join('')
  try {
    const send = method === 'PUT' ? request.put : request.post
    return await send<OpResult>({
      url: api + path,
      data: { ...data, operationId, confirm: true },
      showErrorMessage: false
    })
  } catch (error) {
    const definite =
      error instanceof HttpError && [400, 401, 403, 404, 409, 413, 422, 429].includes(error.code)
    return { operationId, state: definite ? 'failed' : 'pending', message: explain(error) }
  }
}
