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
  sign?: number
  statusManageable?: boolean
  messageManageable?: boolean
}

export interface V2AuthorStatusRequest {
  memberId: string
  status: 0 | 1
  expectedStatus: 0 | 1
  operationId: string
}

export interface V2AuthorStatusOperation extends V2AuthorStatusRequest {
  authorUcode: string
  state: 'pending' | 'applied' | 'conflict' | 'uncertain' | 'reconciled'
  observedStatus: 0 | 1 | null
  message: string
  updatedAt: string
}

export interface V2Book {
  id: string | number
  title?: string
  author?: string
  cover?: string
  status?: string | number
  uid?: string
  scode?: string
  ucode?: string | number
  sorting?: number
  update_time?: string
  displayManageable?: boolean
}

export type V2BinaryFlag = 0 | 1
export type V2BookDisplayFlag = 'pinned' | 'recommended' | 'headline'

export interface V2BookDisplay {
  bookId: string
  ownerId: string
  flags: Record<V2BookDisplayFlag, V2BinaryFlag | null>
}

export interface V2BookDisplayChange {
  operationId: string
  ownerId: string
  flag: V2BookDisplayFlag
  expected: V2BinaryFlag
  value: V2BinaryFlag
}

export interface V2BookDisplayOperation extends V2BookDisplayChange {
  bookId: string
  state: 'pending' | 'applied' | 'conflict' | 'uncertain' | 'reconciled'
  observedValue: V2BinaryFlag | null
  message: string
  updatedAt: string
}

export interface V2Chapter {
  id: string
  title: string
  status: string | number | null
}

export interface V2ChapterReviewPreview {
  bookId: string
  chapterId: string
  status: 0 | 1 | 2 | 3 | 4 | null
  expectedStatus: 1 | 3 | null
  hasAppointment: boolean
  latestAppointmentAt: string | null
  evaluatedAt: string
}

export interface V2AuditEvent {
  id: number
  event_id: string
  occurred_at: string
  actor_type: string
  actor_id: string
  actor_label: string
  actor_name?: string
  actor_name_kind?: 'account' | 'nickname'
  actor_roles: string[]
  action: string
  object_type: string
  object_id: string
  object_label: string
  author_id: string
  author_label?: string
  book_id: string
  book_label: string
  source: string
  result: string
  description?: string
  before_json?: Record<string, unknown>
  after_json?: Record<string, unknown>
  detail_json?: Record<string, unknown>
  ip_address?: string
  request_id: string
}

export interface V2AuditQuery {
  current: number
  size: number
  from?: string
  to?: string
  actor?: string
  role?: string
  request?: string
  operation?: string
  book?: string
  chapter?: string
  author?: string
  action?: string
  source?: string
  result?: string
  q?: string
}

const root = '/api/v2/admin'

type Audience = {
  online: number
  daily: number
  weekly: number
  monthly: number
  readers: number
  average: number | null
  longest: number | null
}

export interface InsightPoint {
  label: string
  visits: number | null
  active: number | null
  published: number | null
  bookOpens: number | null
  chapterOpens: number | null
  reads: number | null
}

export type Ranking = 'readers' | 'opens' | 'chapters' | 'duration' | 'favorites' | 'orders'
export interface Insights {
  at: string
  summaryAt?: string
  begin: string
  warnings: string[]
  coverage: { first: string | null; latest: string | null; stale: boolean } | null
  activity: { members: Audience; guests: Audience } | null
  trend: InsightPoint[]
  pendingChapters: number | null
  pendingReports?: number
  pendingBooks: number | null
  publications: number | null
  rankings: Partial<Record<Ranking, { id: string; title: string; value: number }[]>> | null
  readerBoard: Record<'members' | 'guests', { hint: string; seconds: number }[]> | null
}

export function fetchInsights(params: { days: string; surface: string }, signal?: AbortSignal) {
  return request.get<Insights>({ url: `${root}/insights`, params, signal, showErrorMessage: false })
}

export function fetchV2Dashboard(signal?: AbortSignal) {
  return request.get<{
    authors: number | null
    books: number | null
    auditsToday: number | null
    attention?: { pending: number; previous: number; overdueArchive: boolean }
  }>({
    url: `${root}/dashboard`,
    signal,
    showErrorMessage: false
  })
}

export function fetchV2Authors(
  params: { current: number; size: number; keyword?: string; sign?: string; status?: string },
  signal?: AbortSignal
) {
  return request.get<V2Page<V2Author> & { statusWriteConfigured?: boolean }>({
    url: `${root}/authors`,
    params,
    signal,
    showErrorMessage: false
  })
}

export function updateV2AuthorStatus(ucode: string, data: V2AuthorStatusRequest) {
  return request.put<V2AuthorStatusOperation>({
    url: `${root}/authors/${encodeURIComponent(ucode)}/status`,
    data,
    showErrorMessage: false
  })
}

export function fetchV2AuthorStatusOperation(ucode: string, operationId: string) {
  return request.get<V2AuthorStatusOperation>({
    url: `${root}/authors/${encodeURIComponent(ucode)}/status-operations/${encodeURIComponent(operationId)}`,
    showErrorMessage: false
  })
}

export function reconcileV2AuthorStatusOperation(ucode: string, operationId: string) {
  return request.post<V2AuthorStatusOperation>({
    url: `${root}/authors/${encodeURIComponent(ucode)}/status-operations/${encodeURIComponent(operationId)}/reconcile`,
    showErrorMessage: false
  })
}

export function fetchV2Books(
  params: {
    current: number
    size: number
    keyword?: string
    status?: string
    zone?: string
    owner?: string
    editor?: string
    category?: string
    ownership?: string
    order?: string
    app?: string
  },
  signal?: AbortSignal
) {
  return request.get<V2Page<V2Book> & { displayWriteConfigured?: boolean }>({
    url: `${root}/books`,
    params,
    signal,
    showErrorMessage: false
  })
}

export function fetchV2BookDisplay(bookId: string, signal?: AbortSignal) {
  return request.get<V2BookDisplay>({
    url: `${root}/books/${encodeURIComponent(bookId)}/display`,
    signal,
    showErrorMessage: false
  })
}

export function updateV2BookDisplay(bookId: string, data: V2BookDisplayChange) {
  return request.put<V2BookDisplayOperation>({
    url: `${root}/books/${encodeURIComponent(bookId)}/display`,
    data,
    showErrorMessage: false
  })
}

export function fetchV2BookDisplayOperation(
  bookId: string,
  operationId: string,
  signal?: AbortSignal
) {
  return request.get<V2BookDisplayOperation>({
    url: `${root}/books/${encodeURIComponent(bookId)}/display-operations/${encodeURIComponent(operationId)}`,
    signal,
    showErrorMessage: false
  })
}

export function reconcileV2BookDisplayOperation(bookId: string, operationId: string) {
  return request.post<V2BookDisplayOperation>({
    url: `${root}/books/${encodeURIComponent(bookId)}/display-operations/${encodeURIComponent(operationId)}/reconcile`,
    showErrorMessage: false
  })
}

export function fetchV2Chapters(
  bookId: string | number,
  params: { current: number; size: number; keyword?: string; status?: string },
  signal?: AbortSignal
) {
  return request.get<V2Page<V2Chapter> & { book?: { id: string } }>({
    url: `${root}/books/${encodeURIComponent(String(bookId))}/chapters`,
    params,
    signal,
    showErrorMessage: false
  })
}

export function fetchV2ChapterReviewPreview(
  bookId: string,
  chapterId: string,
  signal?: AbortSignal
) {
  return request.get<V2ChapterReviewPreview>({
    url: `${root}/books/${encodeURIComponent(bookId)}/chapters/${encodeURIComponent(chapterId)}/review-preview`,
    signal,
    showErrorMessage: false
  })
}

export function fetchV2Audit(params: V2AuditQuery, signal?: AbortSignal) {
  return request.get<V2Page<V2AuditEvent> & { site: boolean; fields: boolean }>({
    url: `${root}/audit`,
    params,
    signal,
    showErrorMessage: false
  })
}

export interface V2AuditArchive {
  id: number
  period_start: string
  period_end: string
  event_count: number
  file_name: string
  sha256: string
  created_at: string
}

export function fetchV2Archives(signal?: AbortSignal) {
  return request.get<V2AuditArchive[]>({ url: `${root}/archives`, signal, showErrorMessage: false })
}

export type V2ChannelAuditReason =
  | 'book_unavailable'
  | 'chapter_unavailable'
  | 'authentication_failed'
  | 'invalid_request'
  | 'empty_catalog'
  | 'empty_chapters'
  | 'not_configured'
  | 'internal_error'
  | 'method_not_allowed'

export interface V2ChannelAuditEvent {
  id: number
  event_id: string
  occurred_at: string
  channel_id: string
  channel_verified: boolean
  endpoint: string
  book_id: string
  item_count: number | null
  item_ids: string[]
  result: 'success' | 'failed'
  http_status: number
  content_type: string
  app_code: string
  response_kind: string
  response_shape: string
  reason?: V2ChannelAuditReason | ''
  bytes: number
  digest: string
  digest_algorithm: string
  duration_ms: number
  ip_address: string
  request_id: string
}

export interface V2ChannelAuditQuery {
  current: number
  size: number
  from?: string
  to?: string
  endpoint?: string
  channel?: string
  ip?: string
  book?: string
  result?: string
  kind?: string
  q?: string
}

export interface V2ChannelAuditSummary {
  total: number
  success: number
  failed: number
  daily: { day: string; count: number }[]
}

export function fetchV2ChannelAudit(params: V2ChannelAuditQuery, signal?: AbortSignal) {
  return request.get<V2Page<V2ChannelAuditEvent> & { summary: V2ChannelAuditSummary }>({
    url: `${root}/channel-audit`,
    params,
    signal,
    showErrorMessage: false
  })
}
