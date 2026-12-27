<template>
  <ElDrawer
    v-model="show"
    title="个人中心"
    append-to-body
    size="min(510px,100%)"
    @closed="emit('closed')"
    :before-close="close"
  >
    <section class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" :title="failure" type="error" :closable="false"
        ><ElButton @click="reload">重新加载</ElButton></ElAlert
      >
      <template v-if="me">
        <article class="record">
          <div class="record-head"
            ><strong class="record-title">{{ me.userName }}</strong
            ><ElTag>{{ me.linked ? '旧后台登录' : '独立账号' }}</ElTag></div
          >
          <p class="record-note"
            >V2 角色：{{ me.roles.join('、') || '未分配' }} · 有效登录 {{ me.sessions }} 个</p
          >
          <p v-if="me.linked" class="record-note"
            >旧角色：{{ me.legacyRoles.join('、') || '内置身份' }} · 区域：{{
              me.areas.join('、')
            }}</p
          >
          <template v-if="me.areas.length > 1">
            <ElSelect aria-label="工作区域" :model-value="store.selectedArea" @change="chooseArea">
              <ElOption value="" label="全部授权区域" />
              <ElOption
                v-for="area in me.areas"
                :key="area"
                :value="area"
                :label="`区域 · ${area}`"
              />
            </ElSelect>
            <p class="record-note"
              >仅缩小本标签页作品、关联作者与分区资源的范围。全站读者活动、会员和社区不按区域拆分。</p
            >
          </template>
          <details
            ><summary class="cursor-pointer">本次请求的有效权限</summary
            ><p class="record-note">{{
              me.roles.includes('super_admin')
                ? '全部权限（仍需各业务独立授权条件）'
                : me.buttons.join(' · ') || '无'
            }}</p></details
          >
        </article>
        <details v-if="me.legacyGuides?.length" class="record">
          <summary class="cursor-pointer"
            >需在旧后台处理的事项 · {{ me.legacyGuides.length }} 项</summary
          >
          <p class="record-note"
            >只打开对应的列表，不会自动执行业务操作。旧后台另行校验登录和权限，切换工作区域后请再次核对。</p
          >
          <div v-for="item of me.legacyGuides" :key="item.path" class="record-actions">
            <a
              class="text-theme"
              :href="'/admin.php?p=' + item.path"
              target="_blank"
              rel="noopener noreferrer"
              >{{ item.title }} ↗</a
            >
            <span class="record-note">{{ item.note }}</span>
          </div>
        </details>
        <section class="record" v-if="available.length">
          <h3 class="record-title">常用菜单</h3>
          <p class="record-note">选择至多 6 项，按选择顺序排列在侧栏首页之后，仅保存在这台设备。</p>
          <ElSelect
            aria-label="常用菜单"
            multiple
            clearable
            :multiple-limit="6"
            placeholder="选择要固定的菜单"
            :model-value="menu.pins"
            @change="pickPins"
          >
            <ElOption
              v-for="item of available"
              :key="item.path"
              :label="item.meta.title"
              :value="item.path"
            />
          </ElSelect>
        </section>
        <ElForm label-position="top" class="mt-6" :disabled="busy" @submit.prevent="save(false)">
          <ElFormItem label="显示名称"><ElInput v-model.trim="name" maxlength="120" /></ElFormItem>
          <ElFormItem label="邮箱"
            ><ElInput v-model.trim="email" type="email" maxlength="190"
          /></ElFormItem>
          <ElButton
            :loading="busy"
            type="primary"
            native-type="submit"
            :disabled="!name || (name === me.nickName && email === me.email)"
            >更新 V2 资料</ElButton
          >
        </ElForm>
        <ElDivider />
        <a
          v-if="me.linked"
          class="text-theme"
          href="/admin.php?p=/Index/ucenter"
          target="_blank"
          rel="noopener noreferrer"
          >前往旧后台维护登录资料与密码 ↗</a
        >
        <ElForm v-else label-position="top" :disabled="busy" @submit.prevent="save(true)">
          <input type="text" autocomplete="username" hidden :value="me.userName" />
          <ElFormItem label="当前密码"
            ><ElInput
              v-model="current"
              type="password"
              show-password
              autocomplete="current-password"
          /></ElFormItem>
          <ElFormItem label="新密码 · 14–72 字节"
            ><ElInput v-model="next" type="password" autocomplete="new-password" show-password
          /></ElFormItem>
          <ElFormItem label="重复新密码"
            ><ElInput v-model="repeat" type="password" autocomplete="new-password"
          /></ElFormItem>
          <ElButton :loading="busy" native-type="submit" :disabled="!current || !next || !repeat"
            >改密并退出所有设备</ElButton
          >
        </ElForm>
      </template>
    </section>
  </ElDrawer>
</template>
<script setup lang="ts">
  import { useUserStore } from '@/store/modules/user'
  import { useMenuStore } from '@/store/modules/menu'
  import { useConsoleQuery, confirmAction } from '@/api/console'
  import request from '@/utils/http'
  import { fetchGetUserInfo } from '@/api/auth'
  type Settings = {
    nickName: string
    userName: string
    email: string
    linked: boolean
    areas: string[]
    legacyRoles: string[]
    legacyGuides: { path: string; title: string; note: string }[]
    roles: string[]
    buttons: string[]
    sessions: number
  }
  const { result: me, load, loading, failure } = useConsoleQuery<Settings>()
  const store = useUserStore()
  const menu = useMenuStore()
  const available = computed(() =>
    menu.menuList.filter(
      (item) =>
        item.path.startsWith('/admin/') && item.path !== '/admin/dashboard' && !item.meta.isHide
    )
  )
  function pickPins(paths: string[]) {
    menu.applyPins(Number(store.info.userId), paths)
  }
  async function chooseArea(area: string) {
    if (
      !busy.value &&
      (await confirmAction(
        `切换为${area || '全部授权区域'}并刷新本页？未提交的内容将丢失。`,
        '切换工作区域'
      ))
    )
      store.switchArea(area)
  }
  const emit = defineEmits<{ closed: [] }>()
  const busy = ref(false),
    show = ref(true),
    name = ref(''),
    email = ref(''),
    current = ref(''),
    next = ref(''),
    repeat = ref('')
  async function reload() {
    await load('/me/settings')
    name.value = me.value?.nickName || ''
    email.value = me.value?.email || ''
  }
  function close(done: () => void) {
    if (!busy.value) done()
  }
  function clearSecrets() {
    current.value = next.value = repeat.value = ''
  }
  async function save(change: boolean) {
    if (!me.value || busy.value) return
    const len = new TextEncoder().encode(next.value).length
    if (change && (len < 14 || len > 72 || repeat.value !== next.value))
      return ElMessage.warning('请核对新密码长度及两次输入。')
    busy.value = true
    try {
      if (
        change &&
        !(await confirmAction('确认修改密码？包括当前设备在内，全部 V2 登录会立即失效。'))
      )
        return
      const data = change
        ? { action: 'password', current: current.value, next: next.value }
        : { action: 'profile', email: email.value, displayName: name.value }
      const saved = await request.post<{ signedOut: boolean }>({
        url: '/api/v2/admin/me/settings',
        data
      })
      if (saved.signedOut) {
        show.value = false
        store.logOut()
        ElMessage.success('密码已修改，请重新登录。')
      } else {
        store.setUserInfo(await fetchGetUserInfo())
        await reload()
        ElMessage.success('已更新显示资料。')
      }
    } finally {
      busy.value = false
      clearSecrets()
    }
  }
  onMounted(reload)
  onBeforeUnmount(clearSecrets)
</script>
