<script setup lang="ts">
import { IconArrowLeft } from '@tabler/icons-vue';
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import useCreateNavigation from '../../use/createNavigation';
import type { FormBackButtonProps } from '../../types/components/ui/FormBackButton';

const props = defineProps<FormBackButtonProps>();
const { returnTarget } = useCreateNavigation();
const target = computed(() => returnTarget(props.to));
</script>

<template>
  <RouterLink
    :to="target"
    class="btn ms-auto"
    :class="{ 'page-heading-back align-self-start flex-shrink-0 text-nowrap': header }"
    title="Вернуться к списку записей"
  >
    <IconArrowLeft
      v-if="header"
      :size="18"
      aria-hidden="true"
    />
    К списку
  </RouterLink>
</template>
