<script setup lang="ts">
import { computed } from "vue";
import type { ChatomExtensionNode, MessageExtension } from "@axiomasoft/chatom";

const props = defineProps<{ node: ChatomExtensionNode; resolved?: MessageExtension }>();
const title = computed(() => {
  const value = (props.resolved?.data ?? props.node.attrs.data)?.title;
  return typeof value === "string" ? value : props.node.attrs.fallbackText ?? "[Badge]";
});
</script>

<template><span class="acme-badge" data-badge>{{ title }}</span></template>
