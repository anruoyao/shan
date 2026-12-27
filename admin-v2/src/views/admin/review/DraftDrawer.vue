<template>
  <ElDrawer
    v-model="visible"
    :title="book ? '新增待审章节' : '新建待审作品'"
    append-to-body
    destroy-on-close
    :before-close="close"
    :close-on-click-modal="false"
    size="min(660px,100%)"
  >
    <section class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" :title="failure" type="error" :closable="false" />
      <template v-if="info">
        <article class="record">
          <strong>{{
            book ? `《${info.title}》 · #${book}` : `站内作品 · 责编 ${info.editor}`
          }}</strong>
          <p class="record-note">{{
            book
              ? '只加入待审队列，不会直接公开。通过审核后按预约时间发布。'
              : '仅设置作品署名，不绑定作者账号或创建签约关系。上线前需另行审核，不能以此代作者申领稿费。'
          }}</p>
          <ElAlert v-if="!info.writable" type="info" :closable="false" title="未开启新稿写入" />
        </article>
        <ElForm
          v-if="op?.state !== 'success'"
          label-position="top"
          :disabled="!info.writable || locked"
        >
          <ElFormItem :label="book ? '章节标题' : '作品名称'" required
            ><ElInput v-model.trim="form.title" maxlength="255"
          /></ElFormItem>
          <template v-if="!book">
            <ElFormItem label="主栏目" required
              ><ElSelect v-model="form.category"
                ><ElOption
                  v-for="c in info.categories"
                  :key="c.scode"
                  :value="c.scode"
                  :label="`${c.name} · ${c.acode}`" /></ElSelect
            ></ElFormItem>
            <ElFormItem label="作品署名" required
              ><ElInput v-model.trim="form.author" maxlength="30"
            /></ElFormItem>
            <ElFormItem label="唯一地址名（小写字母开头，2–80 位）" required
              ><ElInput v-model.trim="form.filename" maxlength="80" placeholder="如 shan-hai"
            /></ElFormItem>
            <ElFormItem v-if="permits('media.read')" label="封面（可选）">
              <img v-if="form.cover" :src="form.cover" alt="封面预览" width="90" /><MediaPicker
                v-model="form.cover"
              />
              <ElButton v-if="form.cover" text @click="form.cover = ''">取消选择</ElButton>
            </ElFormItem>
          </template>
          <ElFormItem v-else label="预约发布时间 · 北京时间（不填则审核通过后发布）">
            <ElDatePicker
              v-model="form.appointment"
              type="datetime"
              value-format="YYYY-MM-DD HH:mm:ss"
              placeholder="选择未来时间"
            />
          </ElFormItem>
          <ElFormItem :label="book ? '正文 · 纯文本，每行一段' : '作品简介'" required>
            <ElInput
              v-model="form.body"
              type="textarea"
              :rows="book ? 14 : 7"
              :maxlength="book ? 48000 : 4000"
              :show-word-limit="true"
            />
          </ElFormItem>
        </ElForm>
      </template>
    </section>
    <template #footer
      ><section class="shan-admin">
        <OperationResult v-model="op" @success="complete" />
        <div class="record-actions">
          <ElButton :disabled="busy" @click="close(() => (visible = false))">关闭</ElButton>
          <ElButton
            v-if="info?.writable && op?.state !== 'success'"
            :loading="busy"
            :disabled="locked || !valid"
            type="primary"
            @click="save"
            >加入待审队列</ElButton
          >
        </div>
      </section></template
    >
  </ElDrawer>
</template>
<script setup lang="ts">
  import {
    useConsoleQuery,
    sendCommand,
    confirmAction,
    permits,
    type OpResult
  } from '@/api/console'
  import MediaPicker from '../media/MediaPicker.vue'
  import OperationResult from '../OperationResult.vue'
  type Context = {
    version: string
    writable: boolean
    title: string
    editor: string
    categories: { name: string; scode: number; acode: string }[]
  }
  const emit = defineEmits<{ created: [] }>()
  const { result: info, load, clear, loading, failure } = useConsoleQuery<Context>()
  const blank = () => ({
    title: '',
    body: '',
    filename: '',
    author: '',
    category: undefined as number | undefined,
    appointment: '',
    cover: ''
  })
  const form = reactive(blank())
  const visible = ref(false),
    book = ref(''),
    busy = ref(false),
    op = ref<OpResult>()
  const path = computed(() => `/review/create${book.value ? '/' + book.value : ''}`)
  const locked = computed(
    () => busy.value || op.value?.state === 'pending' || op.value?.state === 'success'
  )
  const valid = computed(
    () =>
      form.title &&
      form.body.trim() &&
      (book.value || (form.category && form.author && form.filename))
  )
  function open(id?: number | string) {
    if (busy.value) return
    book.value = id ? String(id) : ''
    Object.assign(form, blank())
    op.value = undefined
    visible.value = true
    void load(path.value)
  }
  function complete() {
    if (op.value?.objectId)
      op.value.message = `已加入待审队列，${book.value ? '章节' : '作品'} #${op.value.objectId}`
    emit('created')
  }
  async function close(done: () => void) {
    if (busy.value) return
    if (
      op.value?.state !== 'success' &&
      (form.title || form.body) &&
      !(await confirmAction(
        op.value?.state === 'pending'
          ? '请保留操作编号以便复核。确定关闭？'
          : '尚未提交的内容将丢失，确定关闭？',
        '关闭编辑器'
      ))
    )
      return
    clear()
    Object.assign(form, blank())
    done()
  }
  async function save() {
    if (locked.value || !info.value?.writable || !valid.value) return
    busy.value = true
    try {
      const { title, body, appointment, category, author, filename, cover } = form
      if (
        !(await confirmAction(
          `确认新建「${title}」并提交审核？${book.value && appointment ? '预约：' + appointment + '（北京时间）' : ''}`
        ))
      )
        return
      op.value = await sendCommand(path.value, {
        version: info.value.version,
        title,
        body,
        ...(book.value ? { appointment: appointment || '' } : { category, author, filename, cover })
      })
      if (op.value.state === 'success') complete()
    } finally {
      busy.value = false
    }
  }
  defineExpose({ open })
</script>
