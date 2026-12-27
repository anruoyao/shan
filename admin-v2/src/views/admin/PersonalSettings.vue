<template>
  <ElDrawer
    v-model="show"
    title="个人中心"
    append-to-body
    size="min(510px,100%)"
    @closed="emit('closed')"
  >
    <section class="shan-admin" v-loading="loading">
      <ElAlert v-if="failure" :title="failure" type="error" :closable="false"
        ><ElButton @click="reload">重新加载</ElButton></ElAlert
      >
      <template v-if="me">
        <article class="record">
          <div class="record-head"
            ><strong class="record-title">{{ me.userName }}</strong
            ><ElTag>{{ me.roles.includes('super_admin') ? '总管理员' : '统一账号' }}</ElTag></div
          >
          <p class="record-note">有效登录 {{ me.sessions }} 个 · 资料与密码由原后台统一管理</p>
          <p class="record-note"
            >角色：{{ me.legacyRoles.join('、') || '内置身份' }} · 区域：{{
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
            ><p class="record-note">{{ me.buttons.join(' · ') || '无' }}</p></details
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
        <ElDivider />
        <a
          class="text-theme"
          href="/admin.php?p=/Index/ucenter"
          target="_blank"
          rel="noopener noreferrer"
          >前往旧后台维护登录资料与密码 ↗</a
        >
      </template>
    </section>
  </ElDrawer>
</template>
<script setup lang="ts">
  import { useUserStore } from '@/store/modules/user'
  import { useMenuStore } from '@/store/modules/menu'
  import { useConsoleQuery, confirmAction } from '@/api/console'
  type Settings = {
    userName: string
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
      await confirmAction(
        `切换为${area || '全部授权区域'}并刷新本页？未提交的内容将丢失。`,
        '切换工作区域'
      )
    )
      store.switchArea(area)
  }
  const emit = defineEmits<{ closed: [] }>()
  const show = ref(true)
  const reload = () => load('/me/settings')
  onMounted(reload)
</script>
