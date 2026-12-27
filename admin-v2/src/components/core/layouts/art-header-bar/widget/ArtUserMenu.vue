<!-- 用户菜单 -->
<template>
  <ElPopover
    ref="userMenuPopover"
    placement="bottom-end"
    :width="240"
    :hide-after="0"
    :offset="10"
    trigger="click"
    :show-arrow="false"
    popper-class="user-menu-popover"
    popper-style="padding: 5px 16px;"
  >
    <template #reference>
      <button class="account-avatar" type="button" aria-label="账号菜单">{{
        (userInfo.nickName || userInfo.userName || '管').slice(0, 1)
      }}</button>
    </template>
    <template #default>
      <div class="pt-3">
        <div class="flex-c pb-1 px-0">
          <div class="w-full h-full">
            <span class="block text-sm font-medium text-g-800 truncate">{{
              userInfo.nickName || userInfo.userName
            }}</span>
            <span class="block mt-0.5 text-xs text-g-500 truncate">{{
              userInfo.roles?.includes('super_admin') ? '总管理员' : '统一管理员账号'
            }}</span>
            <span v-if="userInfo.areas?.length" class="block mt-1 text-xs text-g-500 truncate"
              >工作区域 · {{ userStore.selectedArea || userInfo.areas.join('、') }}</span
            >
          </div>
        </div>
        <ul class="py-4 mt-3 border-t border-g-300/80">
          <li
            ><button type="button" class="btn-item w-full" @click="openProfile">
              <ArtSvgIcon icon="ri:account-circle-line" /><span>个人中心</span>
            </button></li
          >
          <li
            ><button type="button" class="btn-item w-full" @click="goHome">
              <ArtSvgIcon icon="ri:home-line" />
              <span>返回管理首页</span>
            </button></li
          >
          <li v-if="userInfo.linked"
            ><a
              class="btn-item w-full"
              href="/admin.php?p=/Index/home"
              target="_blank"
              rel="noopener noreferrer"
              ><ArtSvgIcon icon="ri:arrow-right-up-line" /><span>打开旧后台</span></a
            ></li
          >
          <li
            ><button type="button" class="btn-item w-full" @click="lockScreen()">
              <ArtSvgIcon icon="ri:lock-line" />
              <span>{{ $t('topBar.user.lockScreen') }}</span>
            </button></li
          >
          <li
            ><button type="button" class="log-out c-p w-full" @click="loginOut">
              {{ $t('topBar.user.logout') }}
            </button></li
          >
        </ul>
      </div>
    </template>
  </ElPopover>
  <PersonalSettings v-if="profile" @closed="profile = false" />
</template>

<script setup lang="ts">
  import { useI18n } from 'vue-i18n'
  import { useRouter } from 'vue-router'
  import { ElMessageBox } from 'element-plus'
  import { useUserStore } from '@/store/modules/user'
  import { mittBus } from '@/utils/sys'
  import PersonalSettings from '@/views/admin/PersonalSettings.vue'

  defineOptions({ name: 'ArtUserMenu' })

  const router = useRouter()
  const { t } = useI18n()
  const userStore = useUserStore()

  const { getUserInfo: userInfo } = storeToRefs(userStore)
  const userMenuPopover = ref()
  const profile = ref(false)
  function openProfile() {
    closeUserMenu()
    profile.value = true
  }

  const goHome = () => {
    closeUserMenu()
    void router.push('/')
  }

  /**
   * 打开锁屏功能
   */
  const lockScreen = (): void => {
    mittBus.emit('openLockScreen')
  }

  /**
   * 用户登出确认
   */
  const loginOut = (): void => {
    closeUserMenu()
    setTimeout(() => {
      ElMessageBox.confirm('退出登录后，本浏览器的新版和原后台都将退出。', t('common.tips'), {
        confirmButtonText: t('common.confirm'),
        cancelButtonText: t('common.cancel'),
        customClass: 'login-out-dialog'
      }).then(
        () => userStore.signOut(),
        () => undefined
      )
    }, 200)
  }

  /**
   * 关闭用户菜单弹出层
   */
  const closeUserMenu = (): void => {
    setTimeout(() => {
      userMenuPopover.value?.hide()
    }, 100)
  }
</script>

<style scoped>
  @reference '@styles/core/tailwind.css';

  .account-avatar {
    width: 34px;
    height: 34px;
    line-height: 1;
    display: grid;
    place-items: center;
    border-radius: 50%;
    margin: 0 16px 0 3px;
    font-weight: 600;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    cursor: pointer;
    border: 1px solid var(--el-color-primary-light-7);
  }

  @layer components {
    .btn-item {
      @apply flex items-center p-2 mb-3 select-none rounded-md cursor-pointer last:mb-0;

      span {
        @apply text-sm;
      }

      .art-svg-icon {
        @apply mr-2 text-base;
      }

      &:hover {
        background-color: var(--art-gray-200);
      }
    }
  }

  .log-out {
    @apply py-1.5
    mt-5
    text-xs
    text-center
    border
    border-g-400
    rounded-md
    transition-all
    duration-200
    hover:shadow-xl;
  }
</style>
