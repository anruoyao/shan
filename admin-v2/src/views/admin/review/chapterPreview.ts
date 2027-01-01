// 旧稿的空段和换行标签可能叠加。仅审阅时合并空行，保留正文行的原始缩进。
export function chapterPreviewText(body: string): string {
  return body
    .split(/[\r\n]+/)
    .filter((line) => /[^\s\p{Cf}]/u.test(line))
    .join('\n')
}
