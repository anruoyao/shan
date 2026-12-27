import { strict as assert } from 'node:assert'
import { test } from 'node:test'
import type { V2AuditEvent } from '../src/api/admin-v2'
import {
  actionLabel,
  actionOptions,
  actorLabel,
  changes,
  targetLabel
} from '../src/views/admin/audit/labels'

test('列表和筛选器使用相同的中文操作，查询值仍是原始码', () => {
  for (const [value, label] of [
    ['auth.legacy.succeeded', '原后台账号登录成功'],
    ['auth.identity.initialized', '首次登录，登记统一身份'],
    ['book.status_changed', '变更作品状态'],
    ['author.chapter.create', '作者新增章节'],
    ['author.message.sent', '向作者发送站内信']
  ]) {
    assert.equal(actionLabel(value), label)
    assert.equal(actionOptions.find((item) => item.value === value)?.label, label)
  }
  assert.equal(actionLabel('chapter.approve.intent'), '登记操作：审核通过章节')
  assert.equal(actionLabel('future.action', '新业务动作'), '新业务动作')
  assert.match(actionLabel('future.action'), /展开查看事件码/)
})

test('站内信和十二种通知均可按中文筛选，保留收件人和送达编号', () => {
  const row = {
    object_type: 'author_notice',
    object_id: '98',
    author_id: '1018',
    action: 'author.message.sent'
  } as V2AuditEvent
  assert.equal(targetLabel(row), '收件作者 #1018 · 站内信 #98')
  assert.equal(actionLabel(`${row.action}.intent`), '登记操作：向作者发送站内信')
  for (const kind of [
    'contract_start',
    'contract_approve',
    'contract_reject',
    'contract_cancel',
    'placement',
    'royalty',
    'monthly',
    'recommend',
    'urge',
    'tip',
    'review',
    'paragraph'
  ]) {
    const action = `author.notice.${kind}`
    assert.match(actionLabel(action), /^发送[\u3400-\u9fff]+$/)
    assert.equal(actionOptions.find((item) => item.value === action)?.label, actionLabel(action))
    assert.equal(
      targetLabel({ ...row, action, book_id: '9' }),
      '收件作者 #1018 · 作品 #9 · 通知 #98'
    )
  }
})

test('旧站和 V2 的同一编号不会混为一个身份，作品和章节分别显示', () => {
  const row = {
    source: 'legacy_admin',
    actor_type: 'admin',
    actor_id: '4',
    object_type: 'chapter',
    object_id: '310',
    book_id: '42',
    action: 'chapter.updated'
  } as V2AuditEvent
  assert.equal(actorLabel(row), '原后台管理员 #4')
  assert.equal(actorLabel({ ...row, source: 'admin_v2' }), '管理员 #4')
  assert.equal(targetLabel(row), '作品 #42 · 章节 #310')
  assert.equal(
    targetLabel({ ...row, object_type: 'admin_account', book_id: '' }),
    '管理员账号 #310'
  )
})

test('按业务对象翻译变更值，字段摘要不复制原文', () => {
  assert.deepEqual(changes({ status: '1' }, 'member'), ['状态：已启用'])
  assert.deepEqual(changes({ status: 1 }, 'book'), ['状态：已公开'])
  assert.deepEqual(changes({ status: 3 }, 'chapter'), ['状态：已审待发布'])
  assert.deepEqual(changes({ status: 'pending_author' }, 'book_contract'), ['状态：待作者确认'])
  assert.deepEqual(changes({ status: 403 }, 'admin_account'), ['状态：403'])
  assert.deepEqual(
    changes(
      { fields: ['content', 'status', 'new_attr'], content: '私有内容', nickname: '隐藏' },
      'chapter'
    ),
    ['涉及字段：正文、状态、其他字段']
  )
})
