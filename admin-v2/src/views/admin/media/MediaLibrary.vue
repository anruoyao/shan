<template>
  <DeskPage
    title="图片素材"
    ref="desk"
    :loading="loading"
    :failure="failure"
    :total="result?.total"
    placeholder="素材标题或编号"
    @query="query"
  >
    <p class="record-note mb-3"
      >仅用于可公开发布的封面、轮播图与标志。原图文件名与图片元数据不保留。禁止上传身份证件、合同或私密照片。</p
    >
    <form v-if="result?.upload" class="upload-form" @submit.prevent="submit">
      <ElInput
        v-model.trim="caption"
        :disabled="busy"
        maxlength="80"
        show-word-limit
        placeholder="为图片起一个标题"
      />
      <input
        ref="input"
        aria-label="公开图片"
        type="file"
        :disabled="busy"
        accept="image/jpeg,image/png,image/webp"
        @change="choose"
      />
      <ElButton :loading="busy" :disabled="!file || !caption" type="primary" native-type="submit"
        >上传并公开</ElButton
      >
      <span class="record-note"
        >JPEG、PNG、静态 WebP · 4 MiB 内 · 最长边 4096 像素且总计不超过 600 万像素</span
      >
      <img v-if="preview" alt="上传前预览" :src="preview" />
    </form>
    <p v-else-if="result" class="record-note">当前仅可浏览，上传需授权及开启图片发布。</p>
    <section class="media-cards">
      <article class="record" v-for="row in result?.records" :key="row.id">
        <img :src="row.path" :alt="row.caption" loading="lazy" />
        <strong>#{{ row.id }} · {{ row.caption }}</strong>
        <p class="record-note"
          >{{ row.width }} × {{ row.height }} · {{ Math.ceil(row.bytes / 1024) }} KiB ·
          {{ row.created.slice(0, 10) }}</p
        >
        <ElButton v-if="pick" type="primary" plain @click="emit('selected', row.path)"
          >使用此图</ElButton
        >
        <template v-else>
          <div class="record-actions"
            ><ElButton plain @click="copy(row.path)">复制路径</ElButton
            ><a :href="row.path" target="_blank" rel="noreferrer">查看图片</a></div
          >
          <small class="record-note">{{ row.path }}</small>
        </template>
      </article>
    </section>
  </DeskPage>
</template>
<script setup lang="ts">
  import { confirmAction, useConsoleQuery } from '@/api/console'
  import request from '@/utils/http'
  import DeskPage from '../DeskPage.vue'
  defineProps<{ pick?: boolean }>()
  const emit = defineEmits<{ selected: [path: string] }>()
  type Media = {
    id: number
    path: string
    caption: string
    height: number
    width: number
    bytes: number
    created: string
  }
  const { loading, result, failure, load } = useConsoleQuery<{
    total: number
    upload: boolean
    records: Media[]
  }>()
  const desk = ref<InstanceType<typeof DeskPage>>(),
    input = ref<HTMLInputElement>(),
    file = shallowRef<File>(),
    preview = ref(''),
    caption = ref(''),
    busy = ref(false)
  const query = (filter: object) => load('/media', filter)
  function release() {
    if (preview.value) URL.revokeObjectURL(preview.value)
    preview.value = ''
    file.value = undefined
  }
  function choose() {
    release()
    const selected = input.value?.files?.[0]
    if (!selected) return
    if (
      !['image/jpeg', 'image/png', 'image/webp'].includes(selected.type) ||
      selected.size > 4194304
    ) {
      if (input.value) input.value.value = ''
      return ElMessage.warning('请选择支持的图片格式，文件不超过 4 MiB。')
    }
    file.value = selected
    preview.value = URL.createObjectURL(selected)
  }
  async function copy(path: string) {
    try {
      await navigator.clipboard.writeText(path)
      ElMessage.success('已复制')
    } catch {
      ElMessage.warning('请手动复制图片下方的路径')
    }
  }
  async function submit() {
    if (busy.value || !file.value || !caption.value) return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `将「${caption.value}」发布为公开图片？保存后将获得可公开访问的地址。`
        ))
      )
        return
      const data = new FormData()
      data.set('image', file.value, 'image')
      data.set('caption', caption.value)
      data.set('confirm', '1')
      const item = await request.post<{ path: string }>({ url: '/api/v2/admin/media', data })
      ElMessage.success('图片已发布')
      release()
      caption.value = ''
      if (input.value) input.value.value = ''
      emit('selected', item.path)
      desk.value?.reset()
    } finally {
      busy.value = false
    }
  }
  onBeforeUnmount(release)
</script>
<style scoped>
  .upload-form {
    padding: 14px;
    margin: 12px 0;
    background: var(--el-fill-color-light);
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
    border-radius: 8px;
  }
  .upload-form img {
    width: 120px;
    max-height: 150px;
    object-fit: contain;
  }
  .upload-form input {
    max-width: 100%;
    min-width: 0;
  }
  .upload-form .el-input {
    flex: 1 0 min(210px, 100%);
    min-width: 0;
  }
  .upload-form span {
    flex-basis: 100%;
  }
  .media-cards {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(210px, 100%), 1fr));
    gap: 14px;
  }
  .media-cards img {
    width: 100%;
    height: 170px;
    object-fit: contain;
    background: var(--el-fill-color-light);
    border-radius: 6px;
  }
  .media-cards a {
    color: var(--el-color-primary);
  }
</style>
