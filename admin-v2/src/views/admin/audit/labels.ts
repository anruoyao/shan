import type { V2AuditEvent } from '@/api/admin-v2'

// Display vocabulary only. Codes, signed snapshots and exact filter values stay unchanged.
const actions = new Map<string, string>()
function group(prefix: string, names: Record<string, string>) {
  for (const [key, label] of Object.entries(names)) actions.set(`${prefix}.${key}`, label)
}

group('auth', {
  'legacy.succeeded': '原后台账号登录成功',
  'identity.initialized': '首次登录，登记统一身份',
  'legacy.denied': '原后台身份验证未通过',
  'login.succeeded': '登录成功',
  'login.failed': '登录失败',
  'login.denied': '登录被拒绝',
  logout: '退出登录',
  'logout.succeeded': '退出登录成功',
  'admin.bootstrapped': '初始化管理员',
  'password.changed': '修改密码',
  'password.denied': '修改密码被拒绝'
})
group('book', {
  status_changed: '变更作品状态',
  created: '新增作品',
  updated: '编辑作品',
  deleted: '删除作品',
  create: '新建作品待审稿',
  edit: '编辑作品资料',
  approve: '审核通过作品',
  withdraw: '撤回作品',
  assign: '转派责编',
  topics: '调整作品专题',
  tags: '修改作品标签',
  promote: '调整推荐专区',
  app: '调整应用内频道',
  restore: '恢复作品待审稿',
  retire: '将作品移入回收站',
  top_changed: '调整作品置顶',
  recommendation_changed: '调整作品推荐',
  headline_changed: '调整作品头条',
  topic_membership_changed: '调整专题归属',
  byline_restored: '恢复作品署名'
})
group('chapter', {
  scheduled_published: '定时发布章节',
  created: '新增章节',
  updated: '编辑章节',
  deleted: '删除章节',
  approved: '通过章节审核',
  withdrawn: '撤回已发布章节',
  create: '新建章节待审稿',
  edit: '编辑章节内容',
  approve: '审核通过章节',
  withdraw: '撤回章节',
  resubmit: '将章节退回待审',
  schedule: '调整章节预约',
  retire: '将章节移入回收站',
  restore: '恢复章节待审稿'
})
group('author', {
  'chapter.create': '作者新增章节',
  'chapter.update': '作者修改章节',
  'chapter.delete': '作者删除章节',
  'work.create': '作者新建作品',
  'work.update': '作者修改作品',
  'work.delete': '作者删除作品',
  'draft.create': '新建章节草稿',
  'draft.update': '保存章节草稿',
  'draft.delete': '删除章节草稿',
  'draft.save': '保存草稿',
  'draft.reminder': '设置草稿提醒',
  'draft.created': '在应用中新建草稿',
  'draft.updated': '在应用中保存草稿',
  'draft.deleted': '在应用中删除草稿',
  'draft.consume': '提交后移除草稿',
  'draft.reminder_changed': '调整草稿提醒',
  'character_cards.save': '保存角色卡',
  'character_card.delete': '删除角色卡',
  'character_cards.create': '创建角色卡',
  'character_cards.update': '修改角色卡',
  'contract.agreed': '作者同意签约',
  'contract.requested': '作者申请签约',
  'contract.rejected': '作者拒绝签约',
  sign_changed: '变更作者认证或签约状态',
  status_changed: '变更作者账号状态',
  approved: '通过作者初审',
  'message.sent': '向作者发送站内信',
  write: '作者提交变更'
})
group('author.notice', {
  contract_start: '发送签约邀请',
  contract_approve: '发送签约通过通知',
  contract_reject: '发送签约拒绝通知',
  contract_cancel: '发送取消签约通知',
  placement: '发送推荐位变更通知',
  royalty: '发送稿费结算通知',
  monthly: '发送月票通知',
  recommend: '发送推荐票通知',
  urge: '发送催更票通知',
  tip: '发送打赏通知',
  review: '发送书评通知',
  paragraph: '发送段评通知'
})
for (const [prefix, type] of [
  ['book.display_change', '作品展示'],
  ['author.status_change', '作者状态']
]) {
  group(prefix, {
    requested: `申请变更${type}`,
    conflicted: `${type}变更冲突`,
    uncertain: `${type}变更结果待核实`,
    reconciled: `复核${type}变更`
  })
}
group('admin_account', {
  created: '新增管理员',
  updated: '修改管理员资料',
  deleted: '删除管理员',
  self_updated: '修改本人资料',
  status_changed: '变更管理员状态',
  tokens_revoked: '撤销管理员登录',
  linked: '关联管理员账号',
  unlinked: '解除管理员关联'
})
group('role', {
  created: '新增角色',
  updated: '修改角色',
  deleted: '删除角色',
  'permissions.updated': '调整角色权限'
})
group('member', {
  registered: '注册会员',
  'profile.update': '修改会员资料',
  'security.update': '修改安全设置',
  'content.purchase.succeeded': '订阅作品或章节成功',
  created: '新增会员',
  deleted: '删除会员',
  enabled: '启用会员',
  disabled: '停用会员',
  updated: '编辑会员资料',
  status_changed: '变更会员状态',
  field_updated: '修改会员字段',
  card_membership_changed: '调整会员卡或有效期',
  generated: '批量生成会员',
  benefits_viewed: '查询会员权益',
  status: '调整会员启停状态',
  group: '调整会员分组',
  profile: '修改会员昵称',
  create: '开通会员账号',
  generate: '批量开通会员账号',
  retire: '调整会员归档状态'
})
group('content', {
  created: '新增内容',
  updated: '更新内容',
  deleted: '删除内容',
  copied: '复制内容',
  state_changed: '调整内容状态或展示',
  batch_insert_receipt: '批量新增内容回执'
})
group('contract', {
  preview: '预览合同',
  download: '下载合同原件',
  start: '发起签约',
  approve: '确认签约',
  reject: '拒绝签约',
  cancel: '取消签约',
  manual: '补录历史合同资料',
  requested_by_editor: '责编发起签约',
  approved_by_editor: '责编确认签约',
  rejected_by_editor: '责编拒绝签约',
  cancelled_by_admin: '管理员取消签约',
  legacy_profile_updated: '补录并重新生成合同'
})
group('royalty.monthly', {
  calculate: '重算月度稿费',
  recalculated: '重新核算月度稿费',
  save: '保存月度稿费调整',
  manual_saved: '保存手工稿费',
  save_qd: '保存渠道稿费',
  channel_bill_saved: '保存渠道账单',
  reset_dy: '恢复自动计算稿费',
  manual_reset: '重置手工稿费',
  job_completed: '月度稿费任务完成',
  job_failed: '月度稿费任务失败'
})
group('royalty.legacy', {
  add: '新增正式稿费单',
  edit: '修改正式稿费单',
  delete: '删除正式稿费单',
  added: '新增历史稿费单',
  updated: '修改历史稿费单',
  deleted: '删除历史稿费单'
})
group('distribution', {
  replace: '替换作品渠道授权',
  grant: '批量授予渠道权限',
  revoke: '批量撤销渠道权限'
})
group('club.content', {
  created: '发布书友圈内容',
  updated: '编辑书友圈内容',
  deleted: '删除书友圈内容',
  like_changed: '变更书友圈点赞',
  reported: '举报书友圈内容',
  moderated: '处置书友圈内容',
  notifications_read: '书友圈消息标为已读'
})
group('club', {
  hide: '隐藏书友圈内容',
  restore: '恢复书友圈内容',
  pin: '置顶主题',
  unpin: '取消主题置顶',
  feature: '加精主题',
  unfeature: '取消主题加精',
  resolve: '举报结案',
  dismiss: '驳回举报'
})
group('comment', {
  status_changed: '变更书评状态',
  reply_status_changed: '变更回复状态',
  'review.status': '审核书评',
  'reply.status': '审核书评回复',
  'review.delete': '删除书评',
  'reply.delete': '删除书评回复',
  'report.hide': '隐藏被举报段评',
  'report.resolve': '段评举报结案',
  'report.dismiss': '驳回段评举报'
})
group('cms.text', {
  edit: '编辑正文',
  create: '新建文章',
  batch: '批量创建草稿',
  publish: '变更内容发布状态',
  copy: '复制文章'
})
group('cms.creative', { add: '新增图片广告', edit: '修改图片广告', del: '移除图片广告' })
for (const [key, label] of Object.entries({
  'order.searched': '查询充值订单',
  'withdrawal.searched': '查询提现申请',
  'payment.order.paid': '确认订单到账',
  'operation.checked': '登记人工复核结论',
  'system.cache.refresh': '清理页面和模板缓存',
  'audit.archive.downloaded': '下载审计归档',
  'channel.api.request': '渠道接口请求',
  'access.denied': '访问被拒绝',
  'media.upload': '上传图片素材',
  'wap.categories.edit': '调整手机站栏目推荐',
  'wap.search.edit': '修改手机站搜索设置',
  'cms.form.checked': '查询表单记录',
  'legacy.settings.submitted': '提交系统设置',
  'legacy.settings.search_saved': '保存搜索设置',
  'legacy.category.recommendations_saved': '保存栏目推荐',
  'legacy.distribution.replaced': '替换渠道授权',
  'legacy.distribution.granted': '授予渠道权限',
  'legacy.distribution.revoked': '撤销渠道权限'
}))
  actions.set(key, label)

const resources: Record<string, string> = {
  site: '网站信息',
  company: '企业信息',
  categories: '栏目',
  topics: '专题',
  pages: '单页',
  articles: '文章',
  labels: '自定义标签',
  types: '类型字典',
  links: '友情链接',
  slides: '轮播图',
  ads: '广告位',
  promotion: '推广链接',
  rewards: '推广奖励',
  'links-in-text': '文章内链',
  keywords: '关键词',
  replace: '替换规则',
  app: '应用版本',
  groups: '会员分组',
  'member-fields': '会员字段',
  models: '内容模型',
  fields: '扩展字段',
  forms: '表单',
  'form-fields': '表单字段',
  messages: '留言',
  jobs: '采集任务'
}
const objects: Record<string, string> = {
  book: '作品',
  chapter: '章节',
  author: '作者',
  author_notice: '作者通知',
  member: '会员',
  admin_account: '管理员账号',
  legacy_admin_account: '原后台账号',
  legacy_role: '原后台角色',
  role: '角色',
  book_contract: '作品合同',
  work: '作品',
  character_card: '角色卡',
  character_cards: '角色卡',
  draft: '草稿',
  chapter_draft: '章节草稿',
  order: '充值订单',
  withdrawal: '提现申请',
  payment_order: '支付订单',
  royalty_monthly: '月度稿费',
  royalty_month: '稿费月份',
  royalty_legacy: '正式稿费单',
  media: '图片素材',
  operation: '操作',
  channel_api: '渠道接口',
  api: '接口',
  api_route: '接口路径',
  route: '页面',
  audit_archive: '审计归档',
  page_cache: '页面缓存',
  wap: '手机站',
  site: '站点',
  settings: '系统设置',
  category: '栏目',
  topic: '专题',
  placement: '广告位',
  promotion: '推广链接',
  link: '友情链接',
  slide: '轮播图',
  app_release: '应用版本',
  distribution: '渠道授权',
  content: '内容',
  comment: '书评',
  comment_review: '书评',
  comment_reply: '书评回复',
  comment_report: '段评举报',
  club_topic: '书友圈主题',
  club_reply: '书友圈回复',
  club_repost: '转发',
  club_repost_reply: '转发评论',
  club_inbox: '书友圈消息',
  club_report: '举报',
  reply: '回复',
  repost: '转发',
  repost_reply: '转发评论',
  report: '举报'
}
for (const [key, label] of Object.entries(resources)) {
  objects[`cms_${key}`] = label
  group(`cms.${key}`, { create: `新增${label}`, edit: `修改${label}`, delete: `删除${label}` })
}
for (const key of [
  'site',
  'category',
  'topic',
  'placement',
  'promotion',
  'link',
  'slide',
  'app_release'
]) {
  for (const [verb, label] of Object.entries({
    created: '新增',
    updated: '修改',
    deleted: '删除',
    sorted: '调整排序：',
    enabled: '启用',
    disabled: '停用',
    cleared: '清空'
  }))
    actions.set(`legacy.${key}.${verb}`, label + objects[key])
}

export const actionOptions = Array.from(actions, ([value, label]) => ({ value, label }))
export function actionLabel(code: string, description?: string) {
  const intent = code.endsWith('.intent')
  const label = actions.get(intent ? code.slice(0, -7) : code)
  if (label) return intent ? `登记操作：${label}` : label
  return description && /[\u3400-\u9fff]/u.test(description)
    ? description
    : '其他操作（展开查看事件码）'
}
export const objectLabel = (code: string) =>
  Object.hasOwn(objects, code) ? objects[code] : '相关对象'
export const roles = [
  { value: 'author', label: '作者' },
  { value: 'member', label: '会员' },
  { value: 'super_admin', label: '总管理员' },
  { value: 'legacy_admin', label: '原后台管理员' },
  { value: 'admin', label: '管理员' },
  { value: 'editor', label: '编辑' },
  { value: 'reviewer', label: '审核员' },
  { value: 'system', label: '系统任务' },
  { value: 'channel', label: '渠道' }
]
export const roleLabel = (code: string) =>
  roles.find((r) => r.value === code)?.label || `角色 ${code.replace(/^legacy:/, '')}`
export function actorLabel(row: V2AuditEvent) {
  if (row.actor_type === 'anonymous') return '未登录用户'
  if (row.actor_type === 'admin' && row.source === 'legacy_admin')
    return /^\d+$/.test(row.actor_id) ? `原后台管理员 #${row.actor_id}` : '原后台管理员'
  if (row.actor_type === 'system' && row.actor_id === 'scheduled_chapter_publisher')
    return '章节定时发布任务'
  if (row.actor_type === 'system' && row.actor_id === 'scheduled_monthly_royalty')
    return '月度稿费统计任务'
  if (row.actor_type === 'system')
    return row.source === 'legacy_payment_provider'
      ? '支付结算服务'
      : row.source === 'production_maintenance'
        ? '系统维护'
        : '系统任务'
  const type =
    row.actor_type === 'channel_claim'
      ? '未验证渠道'
      : roles.find((r) => r.value === row.actor_type)?.label || '操作人'
  return /^\d+$/.test(row.actor_id) ? `${type} #${row.actor_id}` : type
}
export function targetLabel(row: V2AuditEvent) {
  const code = row.object_type
  if (code === 'royalty_month' && /^\d{4}-\d{2}$/.test(row.object_id))
    return `稿费月份 ${row.object_id}`
  const type = code === 'topic' && row.action.startsWith('club.') ? '书友圈主题' : objectLabel(code)
  const id = /^[0-9]+$/.test(row.object_id) && row.object_id !== '0' ? ` #${row.object_id}` : ''
  const book = row.book_label || (row.book_id ? `作品 #${row.book_id}` : '')
  if (code === 'author_notice') {
    const label = row.action === 'author.message.sent' ? '站内信' : '通知'
    return [`收件作者 #${row.author_id}`, book, `${label}${id}`].filter(Boolean).join(' · ')
  }
  if (
    book &&
    (code === 'book' || code === 'work' || row.action === 'member.content.purchase.succeeded')
  )
    return book
  if (book) return `${book} · ${type}${id}`
  if (!code) return '—'
  return `${type}${id}`
}

const fields: Record<string, string> = {
  sent: '已发送',
  status: '状态',
  reason: '原因',
  payment_status: '支付状态',
  purchase_status: '订阅状态',
  currency: '支付方式',
  amount_changed: '金额有变化',
  approval_pending: '等待审核',
  sign: '作者资格',
  first_published_at: '首次发布时间',
  scode: '栏目编号',
  app_channel: '应用内频道',
  bjlj: '编辑力荐',
  rdjx: '热读精选',
  hrlz: '火热连载',
  qljz: '潜力佳作',
  active: '是否启用',
  version: '版本',
  is_pinned: '置顶',
  is_featured: '加精',
  sorting: '排序',
  observedStatus: '核对状态',
  expectedStatus: '预期状态',
  operation_id: '操作编号',
  operationId: '操作编号',
  report_status: '举报状态',
  archived: '已归档',
  gid: '会员分组',
  ucode: '账号编码',
  changed: '变更项',
  changed_fields: '变更字段',
  fields: '涉及字段',
  author_id: '作者编号',
  book_id: '作品编号',
  chapter_id: '章节编号',
  legacy_id: '原后台编号',
  id: '编号',
  period: '月份',
  report_id: '举报编号',
  moderation_action: '处置方式',
  topic_id: '主题编号',
  repost_id: '转发编号',
  workOrder: '工单编号',
  conclusion: '复核结论',
  contractId: '合同编号',
  title: '标题',
  xtitle: '章节标题',
  content: '正文',
  description: '简介',
  ico: '封面',
  topic_index: '专题索引',
  nickname: '昵称',
  display_flag: '展示标记',
  istop: '置顶',
  isrecommend: '推荐',
  isheadline: '头条',
  regenerated: '重新生成原件',
  inBin: '已回收'
}
const values = new Map(
  Object.entries({
    paid: '已到账',
    unpaid: '未到账',
    purchased: '已订阅',
    not_purchased: '未订阅',
    coins: '金币',
    score: '积分',
    username_invalid: '账号格式有误',
    username_missing: '未填写账号',
    password_missing: '未填写密码',
    locked: '账号已锁定',
    credentials_rejected: '账号或密码验证未通过',
    login_disabled: '登录功能已停用',
    captcha_missing: '未填写验证码',
    captcha_invalid: '验证码无效',
    account_missing: '未找到账号',
    bad_password: '密码验证未通过',
    inactive: '账号未启用',
    write_failed: '保存失败',
    token_invalid: '登录已失效',
    visible: '可见',
    hidden: '已隐藏',
    deleted: '已删除',
    resolved: '已结案',
    dismissed: '已驳回',
    open: '待处理',
    unsigned: '未签约',
    pending_author: '待作者确认',
    pending_editor: '待编辑确认',
    signed: '已签约',
    rejected: '已拒绝',
    cancelled: '已取消',
    applied: '已生效',
    absent: '未生效',
    repaired: '已另行修正',
    true: '是',
    false: '否'
  })
)
// The same status integer can mean publication, account activation or comment visibility.
function statusLabel(type: string, raw: string) {
  if (!/^[0-4]$/.test(raw)) return values.get(raw)
  const state = Number(raw)
  if (type === 'book' || type === 'chapter' || type === 'work')
    return ['未公开', '已公开', '待审核', '已审待发布', '预约未完成'][state]
  if (['author', 'member', 'admin_account', 'legacy_admin_account'].includes(type))
    return ['已停用', '已启用'][state]
  if (['comment', 'comment_review', 'comment_reply'].includes(type))
    return ['未公开', '已公开'][state]
}
const switches = new Set([
  'active',
  'archived',
  'is_pinned',
  'is_featured',
  'istop',
  'isrecommend',
  'isheadline',
  'bjlj',
  'rdjx',
  'hrlz',
  'qljz'
])
const fieldNamesOnly = new Set(['content', 'description', 'ico', 'nickname', 'title', 'xtitle'])

export function changes(value: Record<string, unknown> | undefined, type: string) {
  return Object.entries(value ?? {}).flatMap(([key, item]) => {
    if ((key === 'fields' || key === 'changed_fields') && Array.isArray(item)) {
      const names = item.flatMap((k) =>
        typeof k === 'string' && Object.hasOwn(fields, k) ? [fields[k]] : []
      )
      if (names.length < item.length) names.push('其他字段')
      return names.length ? [`${fields[key]}：${names.join('、')}`] : []
    }
    if (
      !Object.hasOwn(fields, key) ||
      fieldNamesOnly.has(key) ||
      item == null ||
      typeof item === 'object'
    )
      return []
    const raw = String(item)
    let text: string | undefined
    if (key === 'moderation_action') text = actions.get(`club.${raw}`)
    else if (typeof item === 'boolean') text = values.get(raw)
    else if (['status', 'expectedStatus', 'observedStatus'].includes(key))
      text = statusLabel(type, raw)
    else if (switches.has(key) && /^[01]$/.test(raw)) text = raw === '1' ? '是' : '否'
    else if (key === 'sign' && /^[0-4]$/.test(raw))
      text = ['普通会员', '待审作者', '普通作者', '签约作者', '签约中'][Number(raw)]
    else if (
      [
        'report_status',
        'conclusion',
        'reason',
        'purchase_status',
        'payment_status',
        'currency'
      ].includes(key)
    )
      text = values.get(raw)
    return [`${fields[key]}：${text ?? raw}`]
  })
}
