<template>
  <form
    class="grid min-w-0 gap-2 rounded-lg border border-(--el-color-primary-light-8) bg-(--el-color-primary-light-9) p-3 sm:p-4"
    autocomplete="off"
    @submit.prevent="submit"
  >
    <div class="record-actions">
      <label :for="id" class="font-semibold">
        给作者的站内信 <span class="text-danger" aria-hidden="true">*</span>
      </label>
      <ElButton
        v-if="phrase"
        type="primary"
        text
        :disabled="busy || !!message"
        @click="draft = phrase"
        >填入常用语</ElButton
      >
    </div>
    <p class="record-note"
      >发件人显示为当前后台账号名<span v-if="user.info.userName">「{{ user.info.userName }}」</span
      >。</p
    >
    <ElInput
      :id="id"
      v-model="draft"
      type="textarea"
      :autosize="{ minRows: 4, maxRows: 9 }"
      placeholder="请输入给作者的说明，支持换行"
      required
      aria-required="true"
      :aria-describedby="`${id}-help`"
      :aria-invalid="!!error"
      :disabled="busy"
    />
    <div :id="`${id}-help`" class="record-note flex flex-wrap justify-between gap-1">
      <span v-if="error" role="alert" class="text-(--el-color-danger)">{{ error }}</span>
      <span v-else>必填 · 纯文本，1–2000 字</span>
      <span class="tabular-nums">{{ count }} / 2000</span>
    </div>
    <div class="record-actions mt-1">
      <ElButton
        native-type="submit"
        :type="danger ? 'danger' : 'primary'"
        :disabled="busy || !message || !!error"
        >{{ submitLabel }}</ElButton
      >
      <ElButton :disabled="busy" @click="emit('cancel')">清除并返回</ElButton>
    </div>
  </form>
</template>
<script setup lang="ts">
  import { useId } from 'vue'
  import { useUserStore } from '@/store/modules/user'

  const props = defineProps<{
    submitLabel: string
    busy: boolean
    danger?: boolean
    phrase?: string
  }>()
  const emit = defineEmits<{ submit: [message: string]; cancel: [] }>()
  const user = useUserStore()
  const id = useId()
  const draft = ref('')
  const message = computed(() =>
    draft.value.replace(/\r\n?/g, '\n').replace(/^[\s\p{Cf}]+|[\s\p{Cf}]+$/gu, '')
  )
  // 与服务端按 Unicode 码点计数，避免 textarea 的 maxlength 把一个表情算成两字。
  const count = computed(() => Array.from(message.value).length)
  const error = computed(() => {
    if (!draft.value) return ''
    if (/\p{Cc}/u.test(draft.value.replace(/[\r\n\t]/g, ''))) return '请移除特殊控制字符'
    if (!/[^\s\p{Cf}\p{Default_Ignorable_Code_Point}]/u.test(message.value)) return '请输入可见文字'
    if (count.value > 2000) return '站内信不能超过 2000 字'
    return ''
  })
  function submit() {
    if (!props.busy && message.value && !error.value) emit('submit', message.value)
  }
  defineExpose({ hasDraft: computed(() => !!draft.value) })
</script>
