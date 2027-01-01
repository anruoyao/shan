import { strict as assert } from 'node:assert'
import { test } from 'node:test'
import { chapterPreviewText } from '../src/views/admin/review/chapterPreview'

test('审阅时旧稿空段、换行标签和占位空白只显示一次换行', () => {
  const body = '　　第一段\n\n\n\n　　第二段\r\n \t\u00a0　\r\n\u200b\n第三段'
  assert.equal(chapterPreviewText(body), '　　第一段\n　　第二段\n第三段')
})

test('普通换行不增加空行，保留段首缩进、行内空格和纯文本符号', () => {
  const body = '　　甲  乙\n  <第二段>\n\t第三段'
  assert.equal(chapterPreviewText(body), body)
  assert.equal(chapterPreviewText('甲\r\n乙\r丙'), '甲\n乙\n丙')
})

test('首尾空行不占位，全空白章节仍可显示缺省提示', () => {
  assert.equal(chapterPreviewText('\n　\n　　正文\n\n'), '　　正文')
  assert.equal(chapterPreviewText('　\n\u00a0\n\u200b'), '')
  assert.equal(chapterPreviewText(''), '')
})
