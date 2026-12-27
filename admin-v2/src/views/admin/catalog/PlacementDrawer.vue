<template>
  <ElDrawer
    v-model="open"
    :title="id ? '图片广告' : '新建图片广告'"
    :size="compact ? '100%' : '520px'"
    :close-on-click-modal="false"
    :before-close="close"
    @closed="emit('closed')"
  >
    <div class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" type="warning" :closable="false" :title="failure" />
      <template v-else-if="!id || result">
        <p class="record-note">{{
          result?.active
            ? '本广告正在展示，需先停用再修改或删除。'
            : '图片仅来自本站素材，保存后保持停用。请在列表中单独启用。'
        }}</p>
        <ElForm label-position="top" :disabled="locked" @submit.prevent>
          <ElFormItem label="广告名称和图片说明"
            ><ElInput v-model="fields.title" maxlength="100"
          /></ElFormItem>
          <ElFormItem label="投放端"
            ><ElRadioGroup v-model="fields.surface"
              ><ElRadioButton value="1">电脑端</ElRadioButton
              ><ElRadioButton value="2">手机端</ElRadioButton></ElRadioGroup
            ></ElFormItem
          >
          <ElFormItem label="站内目标路径"
            ><ElInput v-model.trim="fields.path" maxlength="200" placeholder="例如 /club/"
          /></ElFormItem>
          <ElFormItem label="图片预览"
            ><MediaPicker v-model="fields.image" /><img
              v-if="fields.image"
              :src="fields.image"
              :alt="fields.title"
              style="max-width: 100%; height: auto"
          /></ElFormItem>
        </ElForm>
        <OperationResult v-model="op" @success="emit('refresh')" />
      </template>
    </div>
    <template #footer
      ><div class="record-actions">
        <ElButton :disabled="busy" @click="close(() => (open = false))">返回</ElButton>
        <ElButton
          v-if="id && remove && result"
          :disabled="locked"
          type="danger"
          plain
          @click="save(true)"
          >删除素材位</ElButton
        >
        <ElButton
          v-if="!id || result"
          type="primary"
          :disabled="locked || !fields.image"
          @click="save(false)"
          >核对并保存</ElButton
        >
      </div></template
    >
  </ElDrawer>
</template>
<script setup lang="ts">
  import { useConsoleLayout } from '../useConsoleLayout'
  import MediaPicker from '../media/MediaPicker.vue'
  import OperationResult from '../OperationResult.vue'
  import { confirmAction, useConsoleQuery, sendCommand, type OpResult } from '@/api/console'
  const props = defineProps<{ id: number; remove: boolean }>()
  const emit = defineEmits<{ closed: []; refresh: [] }>()
  const { compact } = useConsoleLayout()
  const open = ref(true),
    busy = ref(false),
    op = ref<OpResult>()
  const fields = reactive({ title: '', surface: '1', path: '/', image: '' })
  const { load, result, loading, failure } = useConsoleQuery<{
    fields: typeof fields
    version: string
    active: boolean
  }>()
  const locked = computed(
    () => busy.value || result.value?.active || (!!op.value && op.value.state !== 'failed')
  )
  const path = `/creative/${props.id}`
  onMounted(async () => {
    if (props.id) {
      await load(path)
      if (result.value) Object.assign(fields, result.value.fields)
    }
  })
  async function close(done: () => void) {
    if (
      !busy.value &&
      (op.value?.state !== 'pending' ||
        (await confirmAction('请先保留未决操作号，核实前不要再次提交。', '返回？')))
    )
      done()
  }
  async function save(remove: boolean) {
    if (locked.value) return
    busy.value = true
    try {
      if (
        !(await confirmAction(
          `${remove ? '永久移除' : '保存'}${fields.surface === '1' ? '电脑' : '手机'}端广告「${fields.title}」？`
        ))
      )
        return
      op.value = await sendCommand(path, {
        version: result.value?.version,
        ...(remove ? { action: 'del' } : { action: props.id ? 'edit' : 'add', fields })
      })
      if (op.value.state === 'success') emit('refresh')
    } finally {
      busy.value = false
    }
  }
</script>
