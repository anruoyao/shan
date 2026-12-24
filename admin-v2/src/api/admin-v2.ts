import request from '@/utils/http'

export interface V2Page<T> {
  records: T[]
  current: number
  size: number
  total: number
  connected?: boolean
}

export interface V2Author {
  id: string | number
  ucode?: string
  username?: string
  nickname?: string
  status?: string | number
}

export interface V2Book {
  id: string | number
  title?: string
  author?: string
  status?: string | number
  uid?: string
  scode?: string
  update_time?: string
}

export interface V2Permission {
  code: string
  label: string
  resource: string
  action: string
}

export interface V2Role {
  id: number
  code: string
  name: string
  description: string
  data_scope: 'all' | 'self' | 'assigned'
  active: number
  permissions: string[]
  scopes?: { authors: string[]; books: string[] }
  created_at?: string
}

export interface V2AuditEvent {
  id: number
  event_id: string
  occurred_at: string
  actor_type: string
  actor_id: string
  actor_label: string
  actor_roles: string[]
  action: string
  object_type: string
  object_id: string
  object_label: string
  author_id: string
  author_label: string
  book_id: string
  book_label: string
  source: string
  result: string
  description: string
  before_json: Record<string, unknown>
  after_json: Record<string, unknown>
  detail_json: Record<string, unknown>
  ip_address: string
  user_agent: string
  request_id: string
}

export interface V2AuditQuery {
  current: number
  size: number
  from?: string
  to?: string
  actor?: string
  book?: string
  author?: string
  action?: string
  source?: string
  result?: string
  q?: string
}

const root = '/api/v2/admin'

export function fetchV2Dashboard() {
  return request.get<{ authors: number | null; books: number | null; auditsToday: number | null }>({
    url: `${root}/dashboard`
  })
}

export function fetchV2Authors(params: { current: number; size: number; keyword?: string }) {
  return request.get<V2Page<V2Author>>({ url: `${root}/authors`, params })
}

export function fetchV2Books(params: { current: number; size: number; keyword?: string }) {
  return request.get<V2Page<V2Book>>({ url: `${root}/books`, params })
}

export function fetchV2Roles() {
  return request.get<{ roles: V2Role[]; permissions: V2Permission[] }>({ url: `${root}/roles` })
}

export function createV2Role(data: {
  code: string
  name: string
  description: string
  dataScope: 'self' | 'assigned'
  permissions: string[]
  scopes?: { authors: string[]; books: string[] }
}) {
  return request.post<V2Role>({ url: `${root}/roles`, data })
}

export function updateV2Role(
  id: number,
  data: {
    name: string
    description: string
    dataScope: 'self' | 'assigned'
    permissions: string[]
    scopes?: { authors: string[]; books: string[] }
  }
) {
  return request.put<V2Role>({ url: `${root}/roles/${id}`, data })
}

export function fetchV2Audit(params: V2AuditQuery) {
  return request.get<V2Page<V2AuditEvent>>({ url: `${root}/audit`, params })
}
