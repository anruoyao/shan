<template>
  <div class="event-detail">
    <div
      >操作人：<template v-if="row.actor_name"
        >{{ row.actor_name_kind === 'nickname' ? '昵称 ' : ''
        }}<bdi>{{ row.actor_name }}</bdi> · </template
      >{{ actorLabel(row) }}</div
    >
    <div>当时角色：{{ row.actor_roles?.map(roleLabel).join('、') || '未记录' }}</div>
    <div>相关对象：{{ targetLabel(row) }}</div>
    <div
      v-if="
        row.object_label &&
        row.object_label !== row.object_type + ' #' + row.object_id &&
        row.object_label !== targetLabel(row)
      "
      >对象名称：{{ row.object_label }}</div
    >
    <div v-if="row.description && row.description !== actionLabel(row.action, row.description)">{{
      row.description
    }}</div>
    <div v-if="row.ip_address">来源地址：{{ row.ip_address }}</div>
    <template v-if="fields">
      <div v-for="section in sections" :key="section.label" class="change">
        <b>{{ section.label }}</b> {{ section.lines.join(' · ') }}
      </div>
    </template>
    <details>
      <summary>原始事件码与排查信息</summary>
      <div>事件码：{{ row.action }}</div>
      <div>来源及结果：{{ row.source }} · {{ row.result }}</div>
      <div>对象：{{ row.object_type || '—' }} {{ row.object_id }}</div>
      <div>身份：{{ row.actor_type }} {{ row.actor_id }}</div>
      <div>角色码：{{ row.actor_roles?.join('、') || '—' }}</div>
      <div>记录编号：{{ row.event_id }}</div>
      <div>请求编号：{{ row.request_id }}</div>
      <template v-if="fields">
        <template v-for="section in sections" :key="section.label">
          <b>{{ section.label }}</b
          ><pre>{{ JSON.stringify(section.value, null, 2) }}</pre>
        </template>
      </template>
    </details>
  </div>
</template>

<script setup lang="ts">
  import type { V2AuditEvent } from '@/api/admin-v2'
  import { actionLabel, actorLabel, changes, roleLabel, targetLabel } from './labels'

  const props = defineProps<{ row: V2AuditEvent; fields: boolean }>()
  const sections = computed(() =>
    [
      { label: '变更前', value: props.row.before_json },
      { label: '变更后', value: props.row.after_json },
      { label: '补充信息', value: props.row.detail_json }
    ]
      .filter(({ value }) => Object.keys(value ?? {}).length)
      .map((section) => {
        const lines = changes(section.value, props.row.object_type)
        return { ...section, lines: lines.length ? lines : ['详见排查信息'] }
      })
  )
</script>

<style scoped>
  .event-detail {
    padding: 8px clamp(0px, 1vw, 20px);
    line-height: 1.8;
    overflow-wrap: anywhere;
    white-space: normal;
  }
  .change,
  details {
    margin-top: 8px;
  }
  .change {
    padding: 6px 10px;
    background: var(--el-fill-color-light);
    border-radius: 6px;
  }
  summary {
    cursor: pointer;
    color: var(--el-color-primary);
  }
  pre {
    max-height: 280px;
    overflow: auto;
    white-space: pre-wrap;
  }
</style>
