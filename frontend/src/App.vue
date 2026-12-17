<script setup lang="ts">
import { androidSession } from './use/androidSession';
import AndroidClient from './components/ui/AndroidClient.vue';
import { RouterView } from 'vue-router';
import AppNotices from './components/ui/AppNotices.vue';
</script>

<template>
  <AppNotices />
  <AndroidClient v-if="androidSession" />
  <RouterView />
</template>
