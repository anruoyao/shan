<!-- 登录页面 -->
<template>
  <div class="flex w-full h-screen">
    <LoginLeftView />

    <div class="relative flex-1">
      <AuthTopBar />

      <div class="auth-right-wrap">
        <div class="form">
          <h3 class="title">{{ $t('login.title') }}</h3>
          <p class="sub-title">使用原后台的管理员账号和密码登录</p>
          <ElAlert
            v-if="handoffError"
            class="mt-4"
            type="warning"
            :title="handoffError"
            :closable="false"
          />
          <div v-if="session?.confirm" class="mt-4">
            <ElButton
              class="w-full custom-height"
              plain
              type="primary"
              :loading="loading"
              @click="signIn('resume')"
              >使用当前已登录的管理员账号</ElButton
            >
            <ElDivider>或切换账号</ElDivider>
          </div>
          <ElForm
            ref="formRef"
            :model="formData"
            :rules="rules"
            :key="formKey"
            @submit.prevent="handleSubmit"
            style="margin-top: 25px"
          >
            <ElFormItem prop="username">
              <ElInput
                class="custom-height"
                placeholder="管理员账号"
                aria-label="管理员账号"
                name="username"
                autocomplete="username"
                v-model.trim="formData.username"
              />
            </ElFormItem>
            <ElFormItem prop="password">
              <ElInput
                class="custom-height"
                :placeholder="$t('login.placeholder.password')"
                v-model="formData.password"
                type="password"
                name="password"
                aria-label="密码"
                autocomplete="current-password"
                show-password
              />
            </ElFormItem>

            <!-- 推拽验证 -->
            <div class="relative pb-5 mt-6">
              <div
                class="relative z-[2] overflow-hidden select-none rounded-lg border border-transparent tad-300"
                :class="{ '!border-[#FF4E4F]': !isPassing && isClickPass }"
              >
                <ArtDragVerify
                  ref="dragVerify"
                  v-model:value="isPassing"
                  :text="$t('login.sliderText')"
                  textColor="var(--art-gray-700)"
                  :successText="$t('login.sliderSuccessText')"
                  progressBarBg="var(--main-color)"
                  :background="isDark ? '#26272F' : '#F1F1F4'"
                  handlerBg="var(--default-box-color)"
                />
              </div>
              <p
                class="absolute top-0 z-[1] px-px mt-2 text-xs text-[#f56c6c] tad-300"
                :class="{ 'translate-y-10': !isPassing && isClickPass }"
              >
                {{ $t('login.placeholder.slider') }}
              </p>
            </div>

            <div class="mt-3">
              <ElButton
                class="w-full custom-height"
                type="primary"
                native-type="submit"
                :loading="loading"
                v-ripple
              >
                {{ loading ? '正在登录…' : $t('login.btnText') }}
              </ElButton>
            </div>
          </ElForm>
          <p class="sub-title text-center">两版后台共用账号，无需另行开通</p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { useUserStore } from '@/store/modules/user'
  import { useI18n } from 'vue-i18n'
  import { exchangeLogin, fetchLogin, getLoginForm } from '@/api/auth'
  import type { FormInstance, FormRules } from 'element-plus'
  import { useSettingStore } from '@/store/modules/setting'

  defineOptions({ name: 'Login' })

  const settingStore = useSettingStore()
  const { isDark } = storeToRefs(settingStore)
  const { t, locale } = useI18n()
  const formKey = ref(0)

  // 监听语言切换，重置表单
  watch(locale, () => {
    formKey.value++
  })

  const dragVerify = ref()

  const userStore = useUserStore()
  const route = useRoute()
  const isPassing = ref(false)
  const isClickPass = ref(false)

  const formRef = ref<FormInstance>()

  const formData = reactive({
    username: '',
    password: ''
  })

  const rules = computed<FormRules>(() => ({
    username: [{ required: true, message: t('login.placeholder.username'), trigger: 'blur' }],
    password: [{ required: true, message: t('login.placeholder.password'), trigger: 'blur' }]
  }))

  const loading = ref(false)
  const session = shallowRef<Awaited<ReturnType<typeof getLoginForm>>>()
  const handoffError = ref('')
  onMounted(async () => {
    if (location.hostname === 'www.shbook.top') {
      location.replace('https://shbook.top/admin-v2/#/auth/login')
      return
    }
    if (route.query.via === 'legacy') {
      await signIn('exchange')
      return
    }
    try {
      session.value = await getLoginForm()
    } catch {
      handoffError.value = '暂时无法连接原后台，提交时将重新连接。'
    }
  })

  async function signIn(kind: 'password' | 'exchange' | 'resume') {
    if (loading.value) return
    loading.value = true
    handoffError.value = ''
    const redirect = route.query.redirect
    if (kind === 'exchange') history.replaceState(null, '', location.pathname + '#/auth/login')
    try {
      const credentials =
        kind === 'password'
          ? { userName: formData.username, password: formData.password }
          : undefined
      const result =
        kind === 'exchange' ? await exchangeLogin() : await fetchLogin(credentials, session.value)
      formData.password = ''
      userStore.info = {}
      userStore.refreshToken = ''
      userStore.setToken(result.token)
      userStore.setLoginStatus(true)
      userStore.isLock = false
      userStore.lockPassword = ''
      userStore.searchHistory = []
      userStore.getWorktabState.opened = []
      await nextTick()
      const target = typeof redirect === 'string' && redirect.startsWith('/admin/') ? redirect : '/'
      history.replaceState(null, '', location.pathname + '#' + target)
      location.reload()
    } catch (e) {
      handoffError.value =
        e instanceof Error && !(e instanceof TypeError) ? e.message : '连接失败，请检查网络后重试。'
      session.value = undefined
      if (kind === 'password') formData.password = ''
    } finally {
      loading.value = false
      dragVerify.value?.reset()
      isClickPass.value = false
    }
  }

  // 登录
  const handleSubmit = async () => {
    if (!formRef.value || loading.value) return

    const valid = await formRef.value.validate().catch(() => false)
    if (!valid) return
    if (!isPassing.value) {
      isClickPass.value = true
      return
    }
    await signIn('password')
  }
</script>

<style scoped>
  @import './style.css';
</style>

<style lang="scss" scoped>
  :deep(.el-select__wrapper) {
    height: 40px !important;
  }
</style>
