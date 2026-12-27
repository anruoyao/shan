<template>
  <ElDialog
    :model-value="modelValue"
    :title="bookId ? `展示设置 · ${bookTitle || bookId}` : '复核作品展示操作'"
    width="min(680px, 94vw)"
    @update:model-value="setVisible"
  >
    <div class="display-dialog">
      <p v-if="bookId" class="display-dialog__intro">
        推荐、头条展示可能影响站内与 App
        展示，不影响外部渠道或作品发布。这里只调整置顶、推荐和头条标记，不修改作品状态、封面或章节。
      </p>

      <ElAlert
        v-if="bookId && writeConfigured !== true"
        type="warning"
        :closable="false"
        show-icon
        class="display-dialog__notice"
        :title="
          writeConfigured === false
            ? '展示写入未启用；可按操作编号查询历史，不会提交变更。'
            : '服务器未确认展示写入已启用，暂不可提交变更。'
        "
      />
      <ElAlert
        v-if="loadError"
        type="error"
        :closable="false"
        show-icon
        class="display-dialog__notice"
        :title="loadError"
      >
        <ElButton size="small" @click="loadDisplay(bookId)">重试读取</ElButton>
      </ElAlert>

      <div v-if="displayLoading" class="display-dialog__loading" role="status">
        正在读取展示标记…
      </div>
      <template v-else-if="currentDisplay">
        <p v-if="!currentDisplay.ownerId" class="display-dialog__muted">
          未取得作品所有者标识，不能安全提交展示变更。
        </p>
        <section
          v-for="item in flagItems"
          :key="item.flag"
          class="display-flag"
          :aria-labelledby="`flag-title-${item.flag}`"
        >
          <div class="display-flag__heading">
            <div>
              <h3 :id="`flag-title-${item.flag}`">{{ item.label }}</h3>
              <p>{{ item.description }}</p>
            </div>
            <ElTag :type="flagTagType(currentDisplay.flags[item.flag])" effect="plain">
              {{ flagText(currentDisplay.flags[item.flag]) }}
            </ElTag>
          </div>
          <div class="display-flag__action">
            <span class="display-dialog__muted">
              当前：{{ flagText(currentDisplay.flags[item.flag]) }}
            </span>
            <ElButton
              v-if="currentDisplay.flags[item.flag] !== null"
              :type="currentDisplay.flags[item.flag] === 1 ? 'warning' : 'primary'"
              plain
              :disabled="!canStageChange"
              :aria-label="`${item.label}：${currentDisplay.flags[item.flag] === 1 ? '取消展示' : '设为展示'}`"
              @click="stageChange(item.flag)"
            >
              {{ currentDisplay.flags[item.flag] === 1 ? '取消展示' : '设为展示' }}
            </ElButton>
            <span v-else class="display-dialog__muted">状态未知，暂不可更改</span>
          </div>
        </section>
      </template>

      <section v-if="pendingChange" class="display-confirm" aria-live="polite">
        <h3>确认展示变更</h3>
        <p>
          {{ flagLabel(pendingChange.flag) }}：{{ flagText(pendingChange.expected) }}
          <span aria-hidden="true">→</span>
          {{ flagText(pendingChange.value) }}。确认后只提交这一个标记。
        </p>
        <p v-if="Number(pendingChange.ownerId) > 4">变更成功后，系统会通过站内信通知作者。</p>
        <div class="display-confirm__actions">
          <ElButton :disabled="writeBusy" @click="pendingChange = undefined">取消</ElButton>
          <ElButton
            type="primary"
            :loading="writeBusy"
            :disabled="!canConfirmChange"
            @click="confirmChange"
          >
            确认并提交
          </ElButton>
        </div>
      </section>

      <ElAlert
        v-if="currentOperation"
        :type="operationAlertType(currentOperation.state)"
        :closable="false"
        show-icon
        class="display-dialog__notice"
      >
        <template #title>{{ operationStateText(currentOperation.state) }}</template>
        <p v-if="currentOperation.message" class="display-dialog__operation-message">
          {{ currentOperation.message }}
        </p>
        <p>
          操作编号：<code class="display-dialog__operation-id">{{
            currentOperation.operationId
          }}</code>
          <ElButton link type="primary" @click="copyOperationId(currentOperation.operationId)">
            复制编号
          </ElButton>
        </p>
        <p
          >作品编号：{{ currentOperation.bookId }}；观察到的值：{{
            flagText(currentOperation.observedValue)
          }}</p
        >
        <p v-if="copyFeedback" class="display-dialog__muted" role="status">{{ copyFeedback }}</p>
        <div v-if="isUnresolved(currentOperation.state)" class="display-dialog__recovery-actions">
          <ElButton
            size="small"
            :loading="recoveryBusy"
            :disabled="writeBusy"
            @click="inspectOperation(currentOperation.bookId, currentOperation.operationId)"
          >
            查询操作结果
          </ElButton>
          <ElButton
            size="small"
            type="primary"
            plain
            :loading="recoveryBusy"
            :disabled="writeBusy"
            @click="reconcileOperation(currentOperation.bookId, currentOperation.operationId)"
          >
            手动复核
          </ElButton>
          <ElButton size="small" text :disabled="writeBusy || recoveryBusy" @click="stopTracking">
            停止本页跟踪
          </ElButton>
        </div>
      </ElAlert>

      <ElAlert
        v-if="unresolvedElsewhere"
        type="warning"
        :closable="false"
        show-icon
        class="display-dialog__notice"
        :title="`另有作品 ${unresolvedElsewhere.bookId} 的操作 ${unresolvedElsewhere.operationId} 尚未确认；请先按编号复核。`"
      />
      <ElAlert
        v-if="recoveryError"
        type="error"
        :closable="false"
        show-icon
        class="display-dialog__notice"
        :title="recoveryError"
      />

      <ElButton v-if="bookId" class="display-dialog__recovery-toggle" text @click="toggleRecovery">
        {{ recoveryVisible ? '收起按编号复核' : '按作品编号和操作编号复核' }}
      </ElButton>
      <section
        v-if="!bookId || recoveryVisible"
        class="display-recovery"
        aria-label="按编号复核展示操作"
      >
        <p class="display-dialog__muted">复核只读取当前标记及更新审计状态，不会再次写入作品。</p>
        <ElForm label-position="top" @submit.prevent="inspectRecovery">
          <ElFormItem label="作品编号">
            <ElInput
              v-model="recoveryBookId"
              :disabled="recoveryBusy"
              maxlength="19"
              inputmode="numeric"
              autocomplete="off"
            />
          </ElFormItem>
          <ElFormItem label="原操作编号">
            <ElInput
              v-model="recoveryOperationId"
              maxlength="32"
              :disabled="recoveryBusy"
              autocomplete="off"
            />
          </ElFormItem>
          <div class="display-dialog__recovery-actions">
            <ElButton
              :loading="recoveryBusy"
              :disabled="writeBusy || !canRecoverById"
              @click="inspectRecovery"
            >
              查询操作结果
            </ElButton>
            <ElButton
              type="primary"
              plain
              :loading="recoveryBusy"
              :disabled="writeBusy || !canRecoverById"
              @click="reconcileRecovery"
            >
              手动复核
            </ElButton>
          </div>
        </ElForm>
        <ElAlert
          v-if="manualOperation"
          :type="operationAlertType(manualOperation.state)"
          :closable="false"
          show-icon
          class="mt-3"
        >
          <template #title>{{ operationStateText(manualOperation.state) }}</template>
          <p
            >作品 #{{ manualOperation.bookId }} · {{ flagLabel(manualOperation.flag) }} ·
            {{ flagText(manualOperation.observedValue) }}</p
          >
          <p>{{ manualOperation.message }}</p>
          <code class="display-dialog__operation-id">{{ manualOperation.operationId }}</code>
        </ElAlert>
      </section>
    </div>

    <template #footer>
      <ElButton @click="setVisible(false)">关闭</ElButton>
    </template>
  </ElDialog>
</template>

<script setup lang="ts">
  import {
    fetchV2BookDisplay,
    fetchV2BookDisplayOperation,
    reconcileV2BookDisplayOperation,
    updateV2BookDisplay,
    type V2BinaryFlag,
    type V2BookDisplay,
    type V2BookDisplayChange,
    type V2BookDisplayFlag,
    type V2BookDisplayOperation
  } from '@/api/admin-v2'
  import { ElMessageBox } from 'element-plus'
  import { HttpError } from '@/utils/http/error'

  type StagedDisplayChange = {
    ownerId: string
    flag: V2BookDisplayFlag
    expected: V2BinaryFlag
    value: V2BinaryFlag
  }

  const props = defineProps<{
    modelValue: boolean
    bookId: string
    bookTitle?: string
    writeConfigured?: boolean
  }>()
  const emit = defineEmits<{ 'update:modelValue': [visible: boolean] }>()

  const flagItems: Array<{
    flag: V2BookDisplayFlag
    label: string
    description: string
  }> = [
    { flag: 'pinned', label: '置顶', description: '控制作品是否进入置顶展示位。' },
    { flag: 'recommended', label: '推荐', description: '控制作品是否显示为推荐内容。' },
    { flag: 'headline', label: '头条', description: '控制作品是否显示为头条内容。' }
  ]
  const display = ref<V2BookDisplay>()
  const displayLoading = ref(false)
  const loadError = ref('')
  const pendingChange = ref<StagedDisplayChange>()
  const operationByBook = reactive<Record<string, V2BookDisplayOperation>>({})
  const writeBusyBookId = ref('')
  const recoveryBusy = ref(false)
  const recoveryError = ref('')
  const recoveryVisible = ref(false)
  const manualOperation = ref<V2BookDisplayOperation>()
  const recoveryBookId = ref('')
  const recoveryOperationId = ref('')
  const copyFeedback = ref('')
  let displayRequest: AbortController | undefined
  let recoveryReadRequest: AbortController | undefined

  const currentDisplay = computed(() =>
    display.value?.bookId === props.bookId ? display.value : undefined
  )
  const currentOperation = computed(() => operationByBook[props.bookId])
  const unresolvedElsewhere = computed(() =>
    Object.values(operationByBook).find(
      (operation) => operation.bookId !== props.bookId && isUnresolved(operation.state)
    )
  )
  const hasUnresolvedOperation = computed(() =>
    Object.values(operationByBook).some((operation) => isUnresolved(operation.state))
  )
  const writeBusy = computed(() => writeBusyBookId.value !== '')
  const canStageChange = computed(
    () =>
      props.writeConfigured === true &&
      Boolean(currentDisplay.value?.ownerId) &&
      !writeBusy.value &&
      !recoveryBusy.value &&
      !hasUnresolvedOperation.value
  )
  const canConfirmChange = computed(() => {
    const staged = pendingChange.value
    const current = currentDisplay.value
    return (
      canStageChange.value &&
      staged !== undefined &&
      current !== undefined &&
      current.ownerId === staged.ownerId &&
      current.flags[staged.flag] === staged.expected
    )
  })
  const canRecoverById = computed(
    () =>
      /^[1-9][0-9]{0,18}$/.test(recoveryBookId.value.trim()) &&
      /^[a-f0-9]{32}$/.test(recoveryOperationId.value.trim())
  )

  watch(
    () => [props.modelValue, props.bookId] as const,
    ([visible, bookId]) => {
      pendingChange.value = undefined
      recoveryError.value = ''
      copyFeedback.value = ''
      manualOperation.value = undefined
      loadError.value = ''
      if (visible && !bookId) {
        const unresolved = unresolvedElsewhere.value
        recoveryBookId.value = unresolved?.bookId ?? ''
        recoveryOperationId.value = unresolved?.operationId ?? ''
      }
      if (!visible || !bookId) {
        displayRequest?.abort()
        displayRequest = undefined
        recoveryReadRequest?.abort()
        recoveryReadRequest = undefined
        displayLoading.value = false
        return
      }
      recoveryBookId.value = bookId
      recoveryOperationId.value = operationByBook[bookId]?.operationId ?? ''
      void loadDisplay(bookId)
    },
    { immediate: true }
  )

  function setVisible(visible: boolean) {
    emit('update:modelValue', visible)
  }

  async function loadDisplay(bookId: string, refreshAfterOperation = false) {
    if (!bookId || (!props.modelValue && !refreshAfterOperation)) return
    displayRequest?.abort()
    const controller = new AbortController()
    displayRequest = controller
    displayLoading.value = true
    loadError.value = ''
    if (props.bookId === bookId) display.value = undefined
    try {
      const result = await fetchV2BookDisplay(bookId, controller.signal)
      if (controller.signal.aborted || props.bookId !== bookId) return
      if (result.bookId !== bookId) throw new Error('展示标记未返回所选作品，请重试。')
      display.value = result
    } catch (error) {
      if (controller.signal.aborted || props.bookId !== bookId) return
      loadError.value = error instanceof Error ? error.message : '展示标记读取失败，请重试。'
    } finally {
      if (displayRequest === controller) {
        displayRequest = undefined
        displayLoading.value = false
      }
    }
  }

  function flagLabel(flag: V2BookDisplayFlag) {
    return flagItems.find((item) => item.flag === flag)?.label ?? flag
  }

  function flagText(value: V2BinaryFlag | null) {
    if (value === 1) return '展示'
    if (value === 0) return '不展示'
    return '未知'
  }

  function flagTagType(value: V2BinaryFlag | null) {
    if (value === 1) return 'success'
    if (value === 0) return 'info'
    return 'warning'
  }

  function stageChange(flag: V2BookDisplayFlag) {
    const current = currentDisplay.value
    if (!current || !canStageChange.value) return
    const expected = current.flags[flag]
    if (expected !== 0 && expected !== 1) return
    pendingChange.value = {
      ownerId: current.ownerId,
      flag,
      expected,
      value: expected === 1 ? 0 : 1
    }
  }

  function makeOperationId() {
    const cryptoApi = globalThis.crypto
    if (!cryptoApi?.getRandomValues) throw new Error('当前环境无法安全生成操作编号，请稍后重试。')
    const bytes = cryptoApi.getRandomValues(new Uint8Array(16))
    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
  }

  function isUnresolved(state: V2BookDisplayOperation['state']) {
    return state === 'pending' || state === 'uncertain'
  }

  function operationStateText(state: V2BookDisplayOperation['state']) {
    return {
      pending: '操作已受理，结果仍待确认',
      applied: '展示变更已应用',
      conflict: '检测到并发冲突，请核对观察到的当前值',
      uncertain: '操作结果尚不确定，请复核后再继续',
      reconciled: '操作已复核'
    }[state]
  }

  function operationAlertType(state: V2BookDisplayOperation['state']) {
    if (state === 'applied' || state === 'reconciled') return 'success'
    if (state === 'conflict' || state === 'uncertain') return 'warning'
    return 'info'
  }

  async function confirmChange() {
    const change = pendingChange.value
    const current = currentDisplay.value
    if (!change || !current || !canConfirmChange.value || writeBusy.value) return

    let operationId: string
    try {
      operationId = makeOperationId()
    } catch (error) {
      recoveryError.value = error instanceof Error ? error.message : '无法安全生成操作编号。'
      return
    }

    const bookId = props.bookId
    const input: V2BookDisplayChange = {
      operationId,
      ownerId: current.ownerId,
      flag: change.flag,
      expected: change.expected,
      value: change.value
    }
    const startedAt = new Date().toISOString()
    operationByBook[bookId] = {
      operationId,
      bookId,
      ownerId: current.ownerId,
      flag: change.flag,
      expected: change.expected,
      value: change.value,
      state: 'pending',
      observedValue: null,
      message: '展示设置请求处理中；关闭窗口不会取消已发出的请求。',
      updatedAt: startedAt
    }
    writeBusyBookId.value = bookId
    pendingChange.value = undefined
    recoveryError.value = ''

    try {
      const operation = await updateV2BookDisplay(bookId, input)
      if (
        operation.operationId !== operationId ||
        operation.bookId !== bookId ||
        operation.ownerId !== input.ownerId ||
        operation.flag !== input.flag ||
        operation.expected !== input.expected ||
        operation.value !== input.value
      ) {
        throw new Error('服务器返回的操作编号或作品编号不匹配；请按编号复核，勿重复提交。')
      }
      operationByBook[bookId] = operation
      if (!isUnresolved(operation.state) && props.bookId === bookId) {
        await loadDisplay(bookId, true)
      }
    } catch (error) {
      if (error instanceof HttpError && [401, 403, 404, 409, 422, 423].includes(error.code)) {
        // These explicit API rejections occur before the legacy write, not after a committed CAS.
        delete operationByBook[bookId]
        if (props.bookId === bookId) {
          recoveryError.value =
            error.code === 409
              ? '原标记或作品归属已变化，本次没有写入。请核对重新读取的值。'
              : `请求未执行：${error.message}`
          if (error.code === 409) await loadDisplay(bookId, true)
        }
        return
      }
      operationByBook[bookId] = {
        operationId,
        bookId,
        ownerId: current.ownerId,
        flag: change.flag,
        expected: change.expected,
        value: change.value,
        state: 'uncertain',
        observedValue: null,
        message:
          error instanceof Error
            ? `请求未能返回可确认结果：${error.message} 请先复核此操作编号，不要重复提交。`
            : '请求未能返回可确认结果；请先复核此操作编号，不要重复提交。',
        updatedAt: new Date().toISOString()
      }
    } finally {
      if (writeBusyBookId.value === bookId) writeBusyBookId.value = ''
    }
  }

  async function inspectOperation(bookId: string, operationId: string) {
    await recoverOperation(bookId, operationId, false)
  }

  async function reconcileOperation(bookId: string, operationId: string) {
    await recoverOperation(bookId, operationId, true)
  }

  async function inspectRecovery() {
    await recoverOperation(recoveryBookId.value.trim(), recoveryOperationId.value.trim(), false)
  }

  async function reconcileRecovery() {
    await recoverOperation(recoveryBookId.value.trim(), recoveryOperationId.value.trim(), true)
  }

  async function recoverOperation(bookId: string, operationId: string, reconcile: boolean) {
    if (
      !/^[1-9][0-9]{0,18}$/.test(bookId) ||
      !/^[a-f0-9]{32}$/.test(operationId) ||
      recoveryBusy.value ||
      writeBusy.value
    )
      return
    let controller: AbortController | undefined
    if (!reconcile) {
      recoveryReadRequest?.abort()
      controller = new AbortController()
      recoveryReadRequest = controller
    }
    recoveryBusy.value = true
    recoveryError.value = ''
    try {
      const operation = reconcile
        ? await reconcileV2BookDisplayOperation(bookId, operationId)
        : await fetchV2BookDisplayOperation(bookId, operationId, controller?.signal)
      if (controller?.signal.aborted) return
      if (operation.bookId !== bookId || operation.operationId !== operationId) {
        throw new Error('复核结果与输入的作品或操作编号不匹配。')
      }
      const tracked = operationByBook[bookId]
      if (tracked?.operationId === operationId || (!tracked && props.bookId === bookId)) {
        operationByBook[bookId] = operation
      } else {
        // Viewing a different operation must not clear an outstanding write guard.
        manualOperation.value = operation
      }
      if (!isUnresolved(operation.state) && props.bookId === bookId) {
        await loadDisplay(bookId, true)
      }
    } catch (error) {
      if (controller?.signal.aborted) return
      recoveryError.value =
        error instanceof Error ? error.message : '操作复核失败，请保留编号后重试。'
    } finally {
      if (controller && recoveryReadRequest === controller) recoveryReadRequest = undefined
      recoveryBusy.value = false
    }
  }

  async function stopTracking() {
    const operation = currentOperation.value
    if (!operation || writeBusy.value || recoveryBusy.value || !isUnresolved(operation.state))
      return
    try {
      await ElMessageBox.confirm(
        `请保存作品 #${operation.bookId} 的编号 ${operation.operationId} 并线下核对。停止跟踪不会取消请求或删除审计；之后仍可按编号复核。`,
        '停止本页跟踪',
        { type: 'warning', confirmButtonText: '仅停止本页跟踪', cancelButtonText: '继续跟踪' }
      )
    } catch {
      return
    }
    if (
      operationByBook[operation.bookId]?.operationId !== operation.operationId ||
      recoveryBusy.value ||
      writeBusy.value
    )
      return
    recoveryBookId.value = operation.bookId
    recoveryOperationId.value = operation.operationId
    recoveryVisible.value = true
    delete operationByBook[operation.bookId]
    await loadDisplay(operation.bookId, true)
  }

  function toggleRecovery() {
    recoveryVisible.value = !recoveryVisible.value
    if (recoveryVisible.value) {
      recoveryBookId.value = props.bookId
      recoveryOperationId.value = currentOperation.value?.operationId ?? ''
      recoveryError.value = ''
    }
  }

  async function copyOperationId(operationId: string) {
    copyFeedback.value = ''
    try {
      if (!navigator.clipboard?.writeText)
        throw new Error('当前环境不支持自动复制，请手动选择编号。')
      await navigator.clipboard.writeText(operationId)
      copyFeedback.value = '操作编号已复制。'
    } catch (error) {
      copyFeedback.value = error instanceof Error ? error.message : '复制失败，请手动选择操作编号。'
    }
  }
  onBeforeUnmount(() => {
    displayRequest?.abort()
    recoveryReadRequest?.abort()
  })
</script>

<style scoped>
  .display-dialog__intro {
    margin: 0 0 14px;
    color: var(--el-text-color-secondary);
  }

  .display-dialog__notice {
    margin-bottom: 14px;
  }

  .display-dialog__loading {
    padding: 24px 0;
    color: var(--el-text-color-secondary);
    text-align: center;
  }

  .display-dialog__muted {
    color: var(--el-text-color-secondary);
  }

  .display-flag {
    padding: 14px 16px;
    border: 1px solid var(--el-border-color-light);
    border-radius: var(--el-border-radius-base);
  }

  .display-flag + .display-flag {
    margin-top: 10px;
  }

  .display-flag__heading,
  .display-flag__action,
  .display-confirm__actions,
  .display-dialog__recovery-actions {
    display: flex;
    gap: 10px;
    align-items: center;
    justify-content: space-between;
  }

  .display-flag__heading h3,
  .display-confirm h3 {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  .display-flag__heading p {
    margin: 4px 0 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  .display-flag__action {
    justify-content: flex-end;
    margin-top: 12px;
  }

  .display-confirm,
  .display-recovery {
    padding: 14px 16px;
    margin-top: 14px;
    background: var(--el-color-primary-light-9);
    border: 1px solid var(--el-color-primary-light-7);
    border-radius: var(--el-border-radius-base);
  }

  .display-confirm p,
  .display-dialog__operation-message {
    margin: 8px 0;
    color: var(--el-text-color-regular);
    overflow-wrap: anywhere;
  }

  .display-dialog__operation-id {
    overflow-wrap: anywhere;
    user-select: all;
  }

  .display-dialog__recovery-actions {
    flex-wrap: wrap;
    justify-content: flex-start;
  }

  .display-dialog__recovery-toggle {
    margin-top: 12px;
  }

  @media (width <= 520px) {
    .display-flag__heading,
    .display-flag__action,
    .display-confirm__actions {
      flex-direction: column;
      align-items: flex-start;
    }

    .display-flag__action {
      width: 100%;
    }
  }
</style>
