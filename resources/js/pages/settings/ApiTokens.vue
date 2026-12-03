<script setup lang="ts">
import EmptyState from '@/components/EmptyState.vue';
import { trans } from 'laravel-vue-i18n';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Copy, KeyRound } from '@lucide/vue';
import { useClipboard } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import AppButton from '@/components/AppButton.vue';
import CardAction from '@/components/CardAction.vue';
import CardHeader from '@/components/CardHeader.vue';
import CardPadding from '@/components/CardPadding.vue';
import CardWrapper from '@/components/CardWrapper.vue';
import AppFieldset from '@/components/forms/AppFieldset.vue';
import { CheckboxListField, InputField } from '@/components/forms/fields';
import ConfirmationModal from '@/components/modals/ConfirmationModal.vue';
import Modal from '@/components/modals/Modal.vue';
import SettingsNav from '@/components/SettingsNav.vue';
import Table from '@/components/tables/Table.vue';
import Tbody from '@/components/tables/Tbody.vue';
import Td from '@/components/tables/Td.vue';
import Th from '@/components/tables/Th.vue';
import Thead from '@/components/tables/Thead.vue';
import { formatDate } from '@/lib/dates';
import { docs } from '@/routes/api';
import { destroy, store } from '@/routes/api-tokens';

defineOptions({ layout: { title: trans('API tokens') } });

const { workspaces, mcpUrl } = defineProps<{
  mcpUrl: string;
  workspaces: App.Data.Workspaces.WorkspaceData[];
  tokens: App.Data.ApiTokens.ApiTokenData[];
}>();

const page = usePage();

const form = useForm({
  name: '',
  workspaces: workspaces.length === 1 ? [workspaces[0].id] : ([] as string[]),
} satisfies App.Data.ApiTokens.CreatePersonalAccessTokenData);

const { copy } = useClipboard({ legacy: true });
const copied = ref('');

const snippets = computed(() => [
  {
    key: 'claude',
    label: 'Claude',
    caption: trans('Connector URL'),
    text: mcpUrl,
  },
  {
    key: 'claude-code',
    label: 'Claude Code',
    caption: null,
    text: `claude mcp add --transport http harbor ${mcpUrl}`,
  },
  {
    key: 'cursor',
    label: 'Cursor',
    caption: '.cursor/mcp.json',
    text: JSON.stringify({ mcpServers: { harbor: { url: mcpUrl } } }, null, 2),
  },
  {
    key: 'vscode',
    label: 'VS Code',
    caption: '.vscode/mcp.json',
    text: JSON.stringify(
      { servers: { harbor: { type: 'http', url: mcpUrl } } },
      null,
      2,
    ),
  },
]);

const client = ref('claude');
const snippet = computed(() =>
  snippets.value.find((item) => item.key === client.value)!,
);

async function copySnippet(key: string, text: string): Promise<void> {
  await copy(text);
  copied.value = key;
}

const revoking = ref<App.Data.ApiTokens.ApiTokenData | null>(null);
const revokeLoading = ref(false);

/** The new token, kept here until its dialog is dismissed. */
const issuedToken = ref<string | null>(null);

watch(
  () => page.flash.apiToken,
  (value) => {
    if (value) {
      issuedToken.value = value;
    }
  },
  { immediate: true },
);

function revoke(close: () => void): void {
  router.delete(destroy(revoking.value!.id).url, {
    preserveScroll: true,
    onStart: () => (revokeLoading.value = true),
    onFinish: () => (revokeLoading.value = false),
    onSuccess: close,
  });
}
</script>

<template>
  <Head :title="$t('API tokens')" />

  <SettingsNav />

  <div class="space-y-6">
    <CardWrapper>
      <CardPadding>
        <CardHeader class="mb-2">{{
          $t('Connect an AI assistant')
        }}</CardHeader>
        <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
          <i18n-t
            keypath="Harbor Help has an MCP server, so AI assistants can read and update tickets as you. Most clients open a browser to sign in with OAuth. Alternatively, create a personal token below and send it as an :header header."
            tag="span"
          >
            <template #header>
              <code
                class="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-800 dark:bg-gray-950 dark:text-gray-200"
                >Authorization: Bearer &lt;token&gt;</code
              >
            </template>
          </i18n-t>
        </p>
        <div
          role="radiogroup"
          :aria-label="$t('Client')"
          class="mb-3 inline-flex flex-wrap gap-1 rounded-lg bg-gray-100 p-1 dark:bg-gray-800"
        >
          <button
            v-for="item in snippets"
            :key="item.key"
            type="button"
            role="radio"
            :aria-checked="client === item.key"
            :class="[
              'rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
              client === item.key
                ? 'bg-white text-gray-900 shadow-xs dark:bg-gray-700 dark:text-gray-100'
                : 'text-gray-500 hover:bg-gray-200/60 hover:text-gray-900 dark:text-gray-400 dark:hover:bg-gray-700/60 dark:hover:text-gray-100',
            ]"
            @click="client = item.key"
          >
            {{ item.label }}
          </button>
        </div>
        <div
          class="rounded-lg bg-gray-50 ring-1 ring-gray-200 dark:bg-gray-950 dark:ring-gray-800"
        >
          <div
            class="flex items-center justify-between gap-2 border-b border-gray-200 py-2 pr-2 pl-4 dark:border-gray-800"
          >
            <span class="font-mono text-xs text-gray-500 dark:text-gray-400">
              {{ snippet.caption }}
            </span>
            <AppButton
              type="button"
              size="xs"
              color="white"
              @click="copySnippet(snippet.key, snippet.text)"
            >
              <Check
                v-if="copied === snippet.key"
                class="size-3"
                aria-hidden="true"
              />
              <Copy v-else class="size-3" aria-hidden="true" />
              {{ copied === snippet.key ? $t('Copied') : $t('Copy') }}
            </AppButton>
          </div>
          <pre
            class="overflow-x-auto p-4 font-mono text-xs leading-relaxed break-all whitespace-pre-wrap text-gray-800 dark:text-gray-200"
            >{{ snippet.text }}</pre>
        </div>
      </CardPadding>
    </CardWrapper>

    <CardWrapper>
      <form
        @submit.prevent="
          form.submit(store(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
          })
        "
      >
        <CardPadding>
          <CardHeader class="mb-2">{{ $t('Create token') }}</CardHeader>
          <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
            {{ $t('Tokens also work with the REST API.') }}
            <a
              :href="docs.url()"
              target="_blank"
              rel="noopener"
              class="font-medium underline"
              >{{ $t('API reference') }}</a
            >
          </p>
          <AppFieldset>
            <InputField
              v-model="form.name"
              :label="$t('Name')"
              :error="form.errors.name"
              required
            />
            <CheckboxListField
              v-model="form.workspaces"
              :label="$t('Workspaces')"
              :options="workspaces"
              :error="form.errors.workspaces"
              required
            />
          </AppFieldset>
        </CardPadding>
        <CardAction>
          <AppButton type="submit" :loading="form.processing">
            {{ $t('Create token') }}
          </AppButton>
        </CardAction>
      </form>
    </CardWrapper>

    <Table v-if="tokens.length">
      <Thead>
        <tr>
          <Th>{{ $t('Name') }}</Th>
          <Th>{{ $t('Workspaces') }}</Th>
          <Th>{{ $t('Created') }}</Th>
          <Th>{{ $t('Expires') }}</Th>
          <Th right
            ><span class="sr-only">{{ $t('Actions') }}</span></Th
          >
        </tr>
      </Thead>
      <Tbody>
        <tr v-for="token in tokens" :key="token.id">
          <Td darker>{{ token.name }}</Td>
          <Td>{{ token.workspaces.join(', ') }}</Td>
          <Td>{{ formatDate(token.created_at) }}</Td>
          <Td>{{ formatDate(token.expires_at) }}</Td>
          <Td class="text-end">
            <AppButton
              type="button"
              size="xs"
              color="red"
              @click="revoking = token"
            >
              {{ $t('Revoke') }}
            </AppButton>
          </Td>
        </tr>
      </Tbody>
    </Table>
    <EmptyState v-else :icon="KeyRound">
      <template #title>{{ $t("You don't have any API tokens yet.") }}</template>
    </EmptyState>
  </div>

  <ConfirmationModal
    v-if="revoking"
    :loading="revokeLoading"
    @close="revoking = null"
    @confirmed="revoke"
  >
    <template #headline>{{
      $t('Revoke “:name”?', { name: revoking.name ?? '' })
    }}</template>
    {{ $t('Anything using this token will lose access immediately.') }}
    <template #actionText>{{ $t('Revoke token') }}</template>
  </ConfirmationModal>

  <Modal
    v-if="issuedToken"
    :headline="$t('Your new API token')"
    size="2xl"
    hide-actions
    @close="issuedToken = null"
  >
    <div class="space-y-3">
      <p class="text-sm text-gray-600 dark:text-gray-300">
        {{ $t("Copy your new token now. It won't be shown again.") }}
      </p>
      <pre
        class="max-h-64 overflow-y-auto rounded-lg bg-gray-100 p-3 text-xs break-all whitespace-pre-wrap dark:bg-gray-900"
        >{{ issuedToken }}</pre>
      <AppButton
        type="button"
        color="white"
        @click="copySnippet('token', issuedToken)"
      >
        <Check v-if="copied === 'token'" class="size-4" aria-hidden="true" />
        <Copy v-else class="size-4" aria-hidden="true" />
        {{ copied === 'token' ? $t('Copied') : $t('Copy token') }}
      </AppButton>
    </div>
  </Modal>
</template>
