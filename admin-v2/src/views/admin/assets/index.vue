<template><ResourceDesk title="运营资源" :groups="['assets', 'orders', 'system']" /></template>
<script setup lang="ts">
  import ResourceDesk from '../catalog/ResourceDesk.vue'
  defineOptions({ name: 'AdminAssets' })
</script>
