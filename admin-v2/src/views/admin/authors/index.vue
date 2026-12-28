<template>
  <div class="page-wrap shan-admin">
    <ElPageHeader content="作者管理" @back="$router.back()" />
    <div class="mt-2 mb-4 flex flex-wrap items-center justify-between gap-2">
      <p class="record-note">查看作者档案及月度创作。账号启停、作者初审和作品签约分别处理。</p>
      <ElButton
        v-if="canMessage"
        type="primary"
        plain
        @click="router.push('/admin/author-messages')"
      >
        向全站作者发信
      </ElButton>
      <ElButton v-if="canManageStatus" :disabled="statusSaving" @click="openRecoveryDialog">
        按编号复核
      </ElButton>
    </div>

    <ElAlert
      v-if="canManageStatus && statusWriteConfigured === false"
      type="warning"
      :closable="false"
      show-icon
      title="作者账号状态写入连接未配置。当前作者列表仍可读取，但启用/停用不可用。"
      class="mb-3"
    />
    <ElAlert
      v-if="canManageStatus && statusWriteConfigured === null && connected"
      type="warning"
      :closable="false"
      show-icon
      title="服务器未返回作者账号状态写入连接状态；为避免误操作，启用/停用已禁用。"
      class="mb-3"
    />
    <ElAlert
      v-if="canManageStatus && unresolvedStatusOperation"
      type="warning"
      :closable="false"
      show-icon
      class="mb-3 unresolved-operation"
    >
      <template #title>请先复核上一次状态操作，或保存编号后结束本页跟踪。</template>
      <div class="operation-summary">
        <span>目标账号标识：{{ statusUcode }}</span>
        <span
          >操作编号：<code>{{ statusPayload?.operationId }}</code></span
        >
        <span>状态：{{ operationStateText(statusOperation?.state) }}</span>
        <ElButton size="small" type="primary" plain @click="reopenStatusDialog">
          打开并复核
        </ElButton>
        <ElButton size="small" :disabled="statusSaving" @click="dismissTracking">
          结束本页跟踪
        </ElButton>
      </div>
    </ElAlert>

    <ElCard shadow="never">
      <ElForm inline @submit.prevent="search">
        <ElFormItem label="关键词"
          ><ElInput v-model="keyword" clearable placeholder="账号、昵称或作者编号"
        /></ElFormItem>
        <ElFormItem
          ><ElSelect v-model="sign" aria-label="作者状态" style="width: 132px" @change="search"
            ><ElOption value="" label="全部作者" /><ElOption
              v-for="(label, value) in stages"
              :key="value"
              :label="label"
              :value="String(value)" /></ElSelect
        ></ElFormItem>
        <ElFormItem
          ><ElSelect v-model="status" aria-label="登录状态" style="width: 108px" @change="search"
            ><ElOption value="" label="全部账号" /><ElOption value="1" label="已启用" /><ElOption
              value="0"
              label="已停用" /></ElSelect
        ></ElFormItem>
        <ElFormItem
          ><ElButton type="primary" native-type="submit">查询</ElButton
          ><ElButton @click="reset">重置</ElButton></ElFormItem
        >
      </ElForm>
      <ElAlert v-if="loadError" type="error" :title="loadError" :closable="false" class="mb-3">
        <ElButton size="small" @click="load">重试</ElButton>
      </ElAlert>
      <ElAlert
        v-if="!connected && !loading && !loadError"
        type="warning"
        :closable="false"
        title="尚未配置旧站只读连接；新后台自身已连接，但当前数据库没有可读取的作者表。"
        class="mb-3"
      />
      <div v-if="compact" class="record-list" v-loading="loading">
        <ElEmpty
          v-if="!loading && !loadError && connected && !rows.length"
          description="没有匹配的作者"
        />
        <article v-for="row in rows" :key="row.id" class="record">
          <div class="record-head"
            ><strong>{{ row.nickname || row.username || '未署名' }}</strong
            ><ElTag :type="normalizedStatus(row.status) === 1 ? 'success' : 'warning'">{{
              statusText(row.status)
            }}</ElTag></div
          >
          <div>{{ row.username }} · #{{ row.id }}</div
          ><div class="record-note"
            >作者标识 {{ row.ucode || '—' }} · {{ stages[row.sign || 0] || '其他' }}</div
          >
          <div class="record-actions">
            <ElButton v-if="row.ucode" type="primary" plain @click="openAuthor(row)"
              >作者档案</ElButton
            >
            <ElButton v-if="row.messageManageable" plain @click="openAuthor(row, true)"
              >发送站内信</ElButton
            >
            <ElButton v-if="canReadBooks && row.ucode" plain @click="showBooks(row)"
              >关联作品</ElButton
            >
            <ElButton
              v-if="canManageStatus"
              :disabled="!canStartStatusChange(row)"
              @click="openStatusDialog(row)"
              >{{ normalizedStatus(row.status) === 1 ? '停用账号' : '启用账号' }}</ElButton
            >
          </div>
          <small
            v-if="canManageStatus && statusWriteConfigured && statusActionReason(row)"
            class="record-note"
            >{{ statusActionReason(row) }}</small
          >
        </article>
      </div>
      <ElTable v-else :data="rows" v-loading="loading" row-key="id" stripe>
        <ElTableColumn label="作者 / 档案" min-width="165"
          ><template #default="{ row }"
            ><button
              type="button"
              class="text-theme cursor-pointer text-left wrap-anywhere"
              @click="openAuthor(row)"
              >{{ row.nickname || row.username || '未署名' }}</button
            ><p class="record-note">#{{ row.id }} · {{ row.ucode }}</p></template
          ></ElTableColumn
        >
        <ElTableColumn v-if="wide" prop="username" label="登录账号" min-width="150" />
        <ElTableColumn label="作者状态" width="115"
          ><template #default="{ row }">{{ stages[row.sign] || '其他' }}</template></ElTableColumn
        >
        <ElTableColumn label="登录状态" width="98">
          <template #default="{ row }">{{ statusText(row.status) }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="canReadBooks" label="作品" width="110"
          ><template #default="{ row }"
            ><ElButton v-if="row.ucode" link type="primary" @click="showBooks(row)"
              >关联作品</ElButton
            ></template
          ></ElTableColumn
        >
        <ElTableColumn v-if="rows.some((row) => row.messageManageable)" label="站内信" width="105">
          <template #default="{ row }">
            <ElButton
              v-if="row.messageManageable"
              link
              type="primary"
              @click="openAuthor(row, true)"
              >发送站内信</ElButton
            >
          </template>
        </ElTableColumn>
        <ElTableColumn
          v-if="canManageStatus"
          label="会员账号"
          :fixed="wide ? 'right' : false"
          width="130"
        >
          <template #default="{ row }">
            <ElTooltip :content="statusActionReason(row)" :disabled="!statusActionReason(row)">
              <span>
                <ElButton
                  link
                  :type="normalizedStatus(row.status) === 1 ? 'warning' : 'primary'"
                  :disabled="!canStartStatusChange(row)"
                  @click="openStatusDialog(row)"
                >
                  {{ normalizedStatus(row.status) === 1 ? '停用账号' : '启用账号' }}
                </ElButton>
              </span>
            </ElTooltip>
          </template>
        </ElTableColumn>
        <template #empty>
          <ElEmpty
            v-if="!loading && !loadError"
            :description="connected ? '没有匹配的作者' : '暂无可读取的作者数据'"
          />
        </template>
      </ElTable>
      <div v-if="!loadError" class="mt-4 flex justify-end">
        <ElPagination
          v-model:current-page="current"
          v-model:page-size="size"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          :layout="pager"
          @current-change="load"
          @size-change="search"
          ><span>{{ current }} / {{ Math.max(1, Math.ceil(total / size)) }}</span></ElPagination
        >
      </div>
    </ElCard>

    <AuthorProfile
      v-if="inspecting"
      :key="inspecting"
      :code="inspecting"
      :stages="stages"
      :compose-on-open="composingOnOpen"
      @closed="inspecting = ''"
      @updated="load"
    />
    <ElDialog
      v-model="statusDialogVisible"
      :title="statusPayload || recoveryMode ? '复核作者账号状态操作' : '确认会员账号状态变更'"
      width="min(540px, 94vw)"
      :show-close="!statusSaving"
      :close-on-click-modal="!statusSaving"
      :close-on-press-escape="!statusSaving"
    >
      <ElForm v-if="recoveryMode" label-position="top" @submit.prevent="verifyStatusChange">
        <ElFormItem label="作者标识（ucode）">
          <ElInput
            v-model="recoveryUcode"
            maxlength="19"
            inputmode="numeric"
            :disabled="statusSaving"
          />
        </ElFormItem>
        <ElFormItem label="原操作编号">
          <ElInput v-model="recoveryId" maxlength="32" :disabled="statusSaving" />
        </ElFormItem>
        <p class="text-gray-500">复核只读取当前账号状态，不会重新提交启用或停用操作。</p>
      </ElForm>
      <div v-if="statusTarget" class="status-confirmation">
        <div class="status-facts">
          <div>
            <span>作者记录编号</span>
            <strong>{{ statusTarget.id }}</strong>
          </div>
          <div>
            <span>目标账号标识（ucode）</span>
            <strong>{{ statusUcode }}</strong>
          </div>
          <div>
            <span>{{ statusPayload ? '请求状态变更' : '状态变更' }}</span>
            <strong>
              {{ statusText(statusPayload?.expectedStatus ?? statusTarget.status) }}
              <span aria-hidden="true">→</span>
              {{ statusText(statusPayload?.status ?? targetStatus) }}
            </strong>
          </div>
        </div>
        <ElAlert
          v-if="!statusPayload"
          type="warning"
          :closable="false"
          show-icon
          title="此操作会影响该会员账号的登录及作者 API 访问。"
          class="mt-4"
        />
        <div v-if="statusPayload" class="operation-id-line">
          操作编号：<code>{{ statusPayload.operationId }}</code>
        </div>
      </div>

      <ElAlert
        v-if="statusOperation"
        :type="operationAlertType"
        :closable="false"
        show-icon
        class="mt-4"
        :title="operationMessage"
      >
        <div v-if="statusOperation.observedStatus !== null">
          上次观察到的状态：{{ statusText(statusOperation.observedStatus) }}
        </div>
        <div>记录更新：{{ localTime(statusOperation.updatedAt) }}</div>
      </ElAlert>
      <ElAlert
        v-if="statusActionError"
        type="error"
        :closable="false"
        show-icon
        class="mt-4"
        :title="statusActionError"
      />

      <template #footer>
        <ElButton :disabled="statusSaving" @click="statusDialogVisible = false">关闭</ElButton>
        <ElButton
          v-if="!statusPayload && !recoveryMode"
          type="primary"
          :loading="statusSaving"
          :disabled="!canConfirmStatusChange"
          @click="confirmStatusChange"
        >
          确认{{ targetStatus === 1 ? '启用' : '停用' }}账号
        </ElButton>
        <ElButton
          v-else-if="unresolvedStatusOperation || recoveryMode"
          type="primary"
          :loading="statusSaving"
          :disabled="statusSaving || !canVerify"
          @click="verifyStatusChange"
        >
          复核当前状态
        </ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<script setup lang="ts">
  import { ElMessage, ElMessageBox } from 'element-plus'
  import {
    fetchV2AuthorStatusOperation,
    fetchV2Authors,
    reconcileV2AuthorStatusOperation,
    updateV2AuthorStatus,
    type V2Author,
    type V2AuthorStatusOperation,
    type V2AuthorStatusRequest
  } from '@/api/admin-v2'
  import { useUserStore } from '@/store/modules/user'
  import { useConsoleLayout } from '../useConsoleLayout'
  import { useRouter } from 'vue-router'
  import AuthorProfile from './AuthorProfile.vue'

  defineOptions({ name: 'AdminAuthors' })

  const { compact, wide, pager } = useConsoleLayout()
  const userStore = useUserStore()
  const router = useRouter()
  const canMessage = computed(() => userStore.info.buttons?.includes('authors.message') === true)
  const canReadBooks = computed(
    () =>
      userStore.info.roles?.includes('super_admin') ||
      userStore.info.buttons?.includes('books.read')
  )
  const showBooks = (row: V2Author) =>
    router.push({ path: '/admin/books', query: { owner: row.ucode } })
  const canManageStatus = computed(
    () =>
      userStore.info.roles?.includes('super_admin') === true ||
      userStore.info.buttons?.includes('authors.status.manage') === true
  )
  const loading = ref(false)
  const keyword = ref('')
  const sign = ref(''),
    status = ref(''),
    inspecting = ref(''),
    composingOnOpen = ref(false)
  function openAuthor(row: V2Author, compose = false) {
    if (!row.ucode) return
    if (compose && canMessage.value) {
      void router.push({ path: '/admin/author-messages', query: { author: row.ucode } })
      return
    }
    composingOnOpen.value = compose
    inspecting.value = row.ucode
  }
  const stages: Record<number, string> = {
    1: '待审作者',
    2: '普通作者',
    3: '签约作者',
    4: '签约审核中'
  }
  const rows = ref<V2Author[]>([])
  const current = ref(1)
  const size = ref(20)
  const total = ref(0)
  const connected = ref(true)
  const statusWriteConfigured = ref<boolean | null>(null)
  const loadError = ref('')
  const statusDialogVisible = ref(false)
  const statusSaving = ref(false)
  const statusTarget = ref<V2Author | null>(null)
  const statusUcode = ref('')
  const statusPayload = ref<V2AuthorStatusRequest | null>(null)
  const statusOperation = ref<V2AuthorStatusOperation | null>(null)
  const statusActionError = ref('')
  const recoveryMode = ref(false)
  const recoveryUcode = ref('')
  const recoveryId = ref('')
  const pageActive = ref(true)
  let activeRequest: AbortController | undefined
  let skipInitialActivation = true

  const normalizedStatus = (status: unknown): 0 | 1 | null => {
    if (status === 0 || status === '0') return 0
    if (status === 1 || status === '1') return 1
    return null
  }
  const statusText = (status: unknown) => {
    const normalized = normalizedStatus(status)
    if (normalized === 1) return '启用'
    if (normalized === 0) return '停用'
    return '未知'
  }
  const isUnresolvedOperation = (operation: V2AuthorStatusOperation | null) =>
    operation === null || operation.state === 'pending' || operation.state === 'uncertain'
  const unresolvedStatusOperation = computed(
    () => statusPayload.value !== null && isUnresolvedOperation(statusOperation.value)
  )
  const targetStatus = computed<0 | 1>(() => {
    const status = normalizedStatus(statusTarget.value?.status)
    return status === 1 ? 0 : 1
  })
  const canConfirmStatusChange = computed(
    () =>
      !statusSaving.value &&
      canManageStatus.value &&
      statusPayload.value === null &&
      statusTarget.value !== null &&
      canStartStatusChange(statusTarget.value)
  )
  const operationStateText = (state?: V2AuthorStatusOperation['state']) => {
    if (state === 'pending') return '等待核对'
    if (state === 'uncertain') return '结果待核实'
    if (state === 'applied') return '已完成'
    if (state === 'conflict') return '状态冲突'
    if (state === 'reconciled') return '复核时已达目标，归属未确认'
    return '请求结果待核对'
  }
  const operationMessage = computed(() => {
    if (statusOperation.value?.state === 'applied') {
      return `操作已完成：账号 ${statusOperation.value.authorUcode} 已${statusOperation.value.status === 1 ? '启用' : '停用'}。`
    }
    if (statusOperation.value?.state === 'conflict') {
      return statusOperation.value.message || '状态冲突：账号状态未按本次请求变更。'
    }
    if (statusOperation.value?.state === 'reconciled') {
      return '复核时账号已处于目标状态，但无法确认原写入是否由本次操作完成。'
    }
    if (statusOperation.value?.state === 'pending') {
      return '操作已登记，最终状态尚未确认；请保留操作编号并继续复核。'
    }
    return '操作结果仍不确定。复核可读取当前状态，但不会再次写入。'
  })
  const operationAlertType = computed<'success' | 'error' | 'warning'>(() => {
    if (statusOperation.value?.state === 'applied') return 'success'
    if (statusOperation.value?.state === 'conflict') return 'error'
    if (statusOperation.value?.state === 'pending') return 'warning'
    return 'warning'
  })

  const errorMessage = (error: unknown, fallback: string) =>
    error instanceof Error ? error.message : fallback
  const localTime = (value: string) =>
    new Date(value).toLocaleString('zh-CN', { timeZone: 'Asia/Shanghai', hour12: false })
  const errorCode = (error: unknown) => {
    if (typeof error !== 'object' || error === null || !('code' in error)) return undefined
    return typeof error.code === 'number' ? error.code : undefined
  }
  const isPositiveId = (id: string) =>
    /^[1-9]\d{0,18}$/.test(id) && (id.length < 19 || id <= '9223372036854775807')
  const getAuthorUcode = (author: V2Author) => String(author.ucode ?? '')
  const recoveryKey = computed(() =>
    recoveryMode.value
      ? { ucode: recoveryUcode.value.trim(), id: recoveryId.value.trim() }
      : { ucode: statusUcode.value, id: statusPayload.value?.operationId ?? '' }
  )
  const canVerify = computed(
    () =>
      canManageStatus.value &&
      isPositiveId(recoveryKey.value.ucode) &&
      /^[a-f0-9]{32}$/.test(recoveryKey.value.id)
  )
  const canStartStatusChange = (author: V2Author) =>
    !statusSaving.value &&
    statusWriteConfigured.value === true &&
    connected.value &&
    author.statusManageable === true &&
    isPositiveId(getAuthorUcode(author)) &&
    isPositiveId(String(author.id)) &&
    normalizedStatus(author.status) !== null &&
    !unresolvedStatusOperation.value
  const statusActionReason = (author: V2Author) => {
    if (!connected.value) return '作者只读连接不可用；当前无法确认账号状态。'
    if (statusWriteConfigured.value === false) return '作者账号状态写入连接未配置。'
    if (statusWriteConfigured.value === null) return '服务器未确认作者账号状态写入连接状态。'
    if (unresolvedStatusOperation.value) return '请先复核尚未核实的操作。'
    if (author.statusManageable !== true) return '该作者不在当前状态管理范围内。'
    if (!isPositiveId(getAuthorUcode(author)) || !isPositiveId(String(author.id)))
      return '作者记录编号或标识不受支持。'
    if (normalizedStatus(author.status) === null) return '只有状态明确为启用或停用时才能操作。'
    return ''
  }

  const load = async () => {
    activeRequest?.abort()
    const controller = new AbortController()
    activeRequest = controller
    loading.value = true
    loadError.value = ''
    rows.value = []

    try {
      const result = await fetchV2Authors(
        {
          current: current.value,
          size: size.value,
          keyword: keyword.value,
          sign: sign.value,
          status: status.value
        },
        controller.signal
      )
      if (controller.signal.aborted) return
      rows.value = result.records
      total.value = result.total
      connected.value = result.connected !== false
      statusWriteConfigured.value =
        typeof result.statusWriteConfigured === 'boolean' ? result.statusWriteConfigured : null
    } catch (error) {
      if (controller.signal.aborted) return
      loadError.value = errorMessage(error, '作者加载失败，请重试。')
    } finally {
      if (activeRequest === controller) loading.value = false
    }
  }
  const search = () => {
    current.value = 1
    void load()
  }
  const reset = () => {
    keyword.value = sign.value = status.value = ''
    search()
  }
  const openStatusDialog = (author: V2Author) => {
    if (!canStartStatusChange(author)) return
    recoveryMode.value = false
    statusTarget.value = { ...author }
    statusUcode.value = getAuthorUcode(author)
    statusPayload.value = null
    statusOperation.value = null
    statusActionError.value = ''
    statusDialogVisible.value = true
  }
  const reopenStatusDialog = () => {
    if (statusPayload.value) statusDialogVisible.value = true
  }
  const openRecoveryDialog = () => {
    if (unresolvedStatusOperation.value) {
      reopenStatusDialog()
      return
    }
    recoveryMode.value = true
    statusTarget.value = null
    statusPayload.value = null
    statusOperation.value = null
    statusActionError.value = ''
    statusDialogVisible.value = true
  }
  const dismissTracking = async () => {
    const operationId = statusPayload.value?.operationId
    if (!operationId || statusSaving.value) return
    try {
      await ElMessageBox.confirm(
        `请先保存作者标识 ${statusUcode.value} 和操作编号 ${operationId}。此操作仅关闭本页提醒，不取消服务器请求或删除审计。`,
        '结束本页跟踪',
        { type: 'warning', confirmButtonText: '已保存，结束跟踪', cancelButtonText: '继续跟踪' }
      )
    } catch {
      return
    }
    if (statusSaving.value || statusPayload.value?.operationId !== operationId) return
    recoveryUcode.value = statusUcode.value
    recoveryId.value = operationId
    statusPayload.value = null
    statusTarget.value = null
    statusOperation.value = null
    statusActionError.value = ''
    statusDialogVisible.value = false
    refreshAfterMutation()
  }
  const refreshAfterMutation = () => {
    if (pageActive.value) void load()
  }
  const applyOperation = (operation: V2AuthorStatusOperation) => {
    statusOperation.value = operation
    statusActionError.value = ''

    if (operation.state === 'applied') {
      if (pageActive.value) ElMessage.success(operationMessage.value)
      refreshAfterMutation()
    } else if (operation.state === 'conflict') {
      if (pageActive.value) ElMessage.error(operationMessage.value)
      refreshAfterMutation()
    } else if (operation.state === 'reconciled') {
      refreshAfterMutation()
    }
  }
  const makeOperationId = () => {
    if (typeof crypto === 'undefined' || typeof crypto.getRandomValues !== 'function') {
      throw new Error('当前环境无法生成安全操作编号。')
    }
    const bytes = crypto.getRandomValues(new Uint8Array(16))
    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
  }
  const inspectAfterTransportError = async () => {
    const payload = statusPayload.value
    if (!payload) return
    try {
      const operation = await fetchV2AuthorStatusOperation(statusUcode.value, payload.operationId)
      applyOperation(operation)
    } catch (error) {
      if (errorCode(error) === 404) {
        statusActionError.value = `${statusActionError.value}；暂未找到可见的登记，未重发状态变更。`
      } else {
        statusActionError.value = `请求结果尚未核实（${errorMessage(error, '状态查询失败')}）；请保留操作编号以便复核。`
      }
    }
  }
  const confirmStatusChange = async () => {
    if (!canConfirmStatusChange.value || !statusTarget.value) return
    let operationId: string
    try {
      operationId = makeOperationId()
    } catch (error) {
      statusActionError.value = errorMessage(error, '无法生成安全操作编号。')
      return
    }

    const expectedStatus = normalizedStatus(statusTarget.value.status)
    if (expectedStatus === null) return
    const payload: V2AuthorStatusRequest = {
      memberId: String(statusTarget.value.id),
      status: targetStatus.value,
      expectedStatus,
      operationId
    }
    statusPayload.value = payload
    statusOperation.value = null
    statusActionError.value = ''
    statusSaving.value = true
    try {
      const operation = await updateV2AuthorStatus(statusUcode.value, payload)
      applyOperation(operation)
    } catch (error) {
      statusActionError.value = `请求未能确认：${errorMessage(error, '网络或服务错误')}`
      await inspectAfterTransportError()
    } finally {
      statusSaving.value = false
    }
  }
  const verifyStatusChange = async () => {
    if (!canVerify.value || statusSaving.value) return
    const { ucode, id } = recoveryKey.value
    statusSaving.value = true
    statusActionError.value = ''
    if (recoveryMode.value) statusOperation.value = null
    try {
      applyOperation(await reconcileV2AuthorStatusOperation(ucode, id))
    } catch (error) {
      statusActionError.value = `复核失败：${errorMessage(error, '网络或服务错误')}。未重发状态变更。`
    } finally {
      statusSaving.value = false
    }
  }
  const abortActiveRequest = () => {
    pageActive.value = false
    inspecting.value = ''
    activeRequest?.abort()
    activeRequest = undefined
    loading.value = false
  }

  onMounted(() => void load())
  watch([recoveryUcode, recoveryId], () => {
    if (!recoveryMode.value) return
    statusOperation.value = null
    statusActionError.value = ''
  })
  onActivated(() => {
    pageActive.value = true
    if (skipInitialActivation) {
      skipInitialActivation = false
      return
    }
    if (!activeRequest) void load()
  })
  onDeactivated(abortActiveRequest)
  onBeforeUnmount(abortActiveRequest)
</script>

<style scoped>
  .page-wrap {
    padding: 4px;
  }

  .operation-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 18px;
    align-items: center;
    margin-top: 8px;
  }

  .operation-summary code,
  .operation-id-line code {
    padding: 2px 6px;
    font-family: var(--el-font-family);
    overflow-wrap: anywhere;
    background: var(--el-fill-color-light);
    border-radius: 4px;
  }

  .status-facts {
    display: grid;
    gap: 12px;
  }

  .status-facts > div {
    display: flex;
    gap: 16px;
    justify-content: space-between;
    padding-bottom: 10px;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  .status-facts span {
    color: var(--el-text-color-secondary);
  }

  .status-facts strong {
    text-align: right;
  }

  .operation-id-line {
    margin-top: 14px;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
</style>
