import request from '@/utils/http'

type LoginForm = { formcheck: string; confirm: string }
const options = { credentials: 'same-origin', redirect: 'error', cache: 'no-store' } as const

// Do not send credentials through the generic JSON client, its retries or interceptors.
async function adminForm<T>(fields?: Record<string, string>): Promise<T> {
  const response = await fetch('/admin.php?p=/Index/v2Login', {
    ...options,
    signal: AbortSignal.timeout(12000),
    method: fields ? 'POST' : 'GET',
    headers: { 'X-Shan-Console': 'v2', Accept: 'application/json' },
    body: fields ? new URLSearchParams(fields) : undefined
  })
  const result = await response.json().catch(() => null)
  if (!response.ok || result?.code !== 1) {
    throw new Error(
      typeof result?.data === 'string' ? result.data : '登录表单已变更，请刷新后重试。'
    )
  }
  return result.data
}

export async function getLoginForm() {
  const form = await adminForm<LoginForm>()
  if (!form?.formcheck) throw new Error('无法加载登录表单，请刷新页面。')
  return form
}

export async function exchangeLogin(): Promise<Api.Auth.LoginResponse> {
  const response = await fetch('/api/v2/admin/auth/legacy', {
    ...options,
    method: 'POST',
    signal: AbortSignal.timeout(12000)
  })
  const result = await response.json().catch(() => null)
  if (!response.ok || !result?.data?.token) {
    throw new Error(result?.msg || '本次登录未完成，请重新登录。')
  }
  return result.data
}

export async function fetchLogin(params?: Api.Auth.LoginParams, previous?: LoginForm) {
  const form = previous || (await getLoginForm())
  const result = await adminForm<{ ready: boolean }>(
    params
      ? {
          action: 'login',
          formcheck: form.formcheck,
          username: params.userName,
          password: params.password
        }
      : { action: 'resume', ...form }
  )
  if (!result?.ready) throw new Error('无法确认登录，请重试。')
  return exchangeLogin()
}

export async function closeAdminSession() {
  const form = await getLoginForm()
  if (form.confirm) await adminForm({ action: 'logout', ...form })
}

/**
 * 获取用户信息
 * @returns 用户信息
 */
export function fetchGetUserInfo() {
  return request.get<Api.Auth.UserInfo>({
    url: '/api/v2/admin/me'
    // 自定义请求头
    // headers: {
    //   'X-Custom-Header': 'your-custom-value'
    // }
  })
}
