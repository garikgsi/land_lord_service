<script setup lang="ts">
import { IconDeviceFloppy, IconDownload, IconUpload } from '@tabler/icons-vue';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import type { ObjectTax } from '../types/models/ObjectTax';
import type { ObjectTaxFile, ObjectTaxFileList } from '../types/models/ObjectTaxFile';
import useApi, { ApiError } from '../use/api';
import FormModal from './ui/FormModal.vue';

const props = defineProps<{ assignment: ObjectTax }>();
const emit = defineEmits<{ close: [] }>();
const { api, request, errorText } = useApi();
const endpoint = '/api/objects/' + props.assignment.objectId + '/taxes/' + props.assignment.id + '/files';
const maxFileBytes = 20 * 1024 * 1024;
const input = ref<HTMLInputElement>();
const nameId = useId();
const selectedFile = ref<File>();
const fileToRename = ref<ObjectTaxFile>();
const editingName = computed(() => !!selectedFile.value || !!fileToRename.value);
const subtitle = computed(() => props.assignment.objectName + ' · ' + props.assignment.name);
const name = ref('');
const extension = ref('');
const fullName = computed(() => name.value + extension.value);
const nameMaxLength = computed(() => Math.max(1, 255 - extension.value.length));
const nameError = ref('');
const nameValidation = computed(() => {
  const value = name.value.trim();

  if (!value) return 'Введите название файла.';

  if (value === '.' || value === '..' || /[/\\]/.test(value)) return 'Введите название файла без указания пути.';

  return '';
});
const list = ref<ObjectTaxFileList>();
const nameOrder = new Intl.Collator('ru-RU', { numeric: true, sensitivity: 'base' });
const sortedFiles = computed(() => [...(list.value?.items ?? [])].sort((left, right) => nameOrder.compare(left.name, right.name)));
const loading = ref(true);
const saving = ref(false);
const canSave = computed(() => !!list.value?.canUpload && !saving.value && !nameValidation.value
  && (!!selectedFile.value || (!!fileToRename.value && fullName.value !== fileToRename.value.name)));
const uploadLabel = computed(() => saving.value ? 'Загрузка…' : 'Загрузить');
const inlineError = computed(() => nameError.value || nameValidation.value);
const nameErrorId = nameId + '-error';
const listError = ref('');
const actionError = ref('');
const controller = new AbortController();

async function load() {
  loading.value = true;
  listError.value = '';

  try {
    list.value = await api<ObjectTaxFileList>(endpoint, { signal: controller.signal });
  } catch (error) {
    if (!controller.signal.aborted) listError.value = errorText(error);
  } finally {
    loading.value = false;
  }
}

async function chooseFile(event: Event) {
  const element = event.target as HTMLInputElement;
  const file = element.files?.[0];

  element.value = '';

  if (!file || !list.value?.canUpload || saving.value) return;

  actionError.value = '';

  if (file.size > maxFileBytes) {
    actionError.value = 'Размер файла не должен превышать 20 МБ.';

    return;
  }

  selectedFile.value = file;
  await openNameEditor(file.name);
}

async function rename(file: ObjectTaxFile) {
  fileToRename.value = file;
  await openNameEditor(file.name);
}

async function openNameEditor(filename: string) {
  const dot = filename.lastIndexOf('.');

  extension.value = dot > 0 && dot < filename.length - 1 ? filename.slice(dot) : '';
  name.value = filename.slice(0, filename.length - extension.value.length);
  nameError.value = '';
  actionError.value = '';
  await nextTick();
  document.getElementById(nameId)?.focus();
}

function renameButtonId(file: ObjectTaxFile) {
  return nameId + '-rename-' + file.id;
}

async function closeNameEditor(restoreFocus = true) {
  const target = fileToRename.value;

  selectedFile.value = undefined;
  fileToRename.value = undefined;
  name.value = '';
  extension.value = '';
  nameError.value = '';
  actionError.value = '';

  if (target && restoreFocus) {
    await nextTick();
    document.getElementById(renameButtonId(target))?.focus();
  }
}

function cancelNameEditor() {
  if (!saving.value) void closeNameEditor();
}

function cancelRenameOnFocusOut(event: FocusEvent) {
  const editor = event.currentTarget as HTMLFormElement;

  if (!saving.value && !editor.contains(event.relatedTarget as Node | null)) {
    void closeNameEditor(false);
  }
}

async function save() {
  const file = selectedFile.value;
  const target = fileToRename.value;
  const currentList = list.value;

  if (!currentList || !canSave.value) return;

  actionError.value = '';
  nameError.value = '';
  saving.value = true;

  try {
    if (file) {
      const body = new FormData();

      body.append('file', file);
      body.append('name', fullName.value);
      await api<ObjectTaxFile>(endpoint, { method: 'POST', body });
    } else if (target) {
      const updated = await api<ObjectTaxFile>(fileUrl(target) + '/name', {
        method: 'PUT',
        body: JSON.stringify({ name: fullName.value }),
      });

      currentList.items = currentList.items.map((row) => row.id === updated.id ? updated : row);
    }

    await closeNameEditor();

    if (file && !controller.signal.aborted) await load();
  } catch (error) {
    if (error instanceof ApiError && error.errors.name) {
      nameError.value = error.errors.name;
    } else {
      actionError.value = errorText(error);
    }
  } finally {
    saving.value = false;
  }
}

function fileUrl(file: ObjectTaxFile) {
  return endpoint + '/' + file.id;
}

async function download(file: ObjectTaxFile) {
  actionError.value = '';

  try {
    const response = await request(fileUrl(file));
    const url = URL.createObjectURL(await response.blob());
    const link = document.createElement('a');

    link.href = url;
    link.download = file.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  } catch (error) {
    actionError.value = errorText(error);
  }
}

onMounted(load);
onBeforeUnmount(() => controller.abort());
</script>

<template>
  <FormModal
    title="Файлы"
    :subtitle="subtitle"
    :busy="saving"
    @close="emit('close')"
  >
    <div class="modal-body">
      <div v-if="listError"
           class="alert alert-danger"
           role="alert">
        <p>
          {{ listError }}
        </p>
        <button class="btn btn-outline-secondary"
                type="button"
                @click="load">
          Повторить
        </button>
      </div>
      <div v-if="actionError"
           class="alert alert-danger"
           role="alert">
        {{ actionError }}
      </div>
      <p v-if="loading"
         class="mb-0 text-secondary"
         role="status">
        Загрузка файлов…
      </p>
      <ul v-else-if="sortedFiles.length"
          class="list-group list-group-flush list-group-sm object-tax-file-list"
          aria-label="Файлы обязательства"
          tabindex="0">
        <li v-for="file in sortedFiles"
            :key="file.id"
            class="list-group-item flex-shrink-0 px-0 py-1">
          <form
            v-if="fileToRename?.id === file.id"
            class="list-group-item-content"
            @submit.prevent="save"
            @focusout="cancelRenameOnFocusOut"
            @keydown.esc.stop.prevent="cancelNameEditor"
          >
            <div class="input-group">
              <input
                :id="nameId"
                v-model="name"
                class="form-control"
                :class="{ 'is-invalid': inlineError }"
                type="text"
                :maxlength="nameMaxLength"
                aria-label="Название файла"
                :aria-invalid="!!inlineError"
                :aria-describedby="nameErrorId"
                :disabled="saving"
                required
                @input="nameError = ''"
              >
              <button
                class="btn py-1"
                type="submit"
                aria-label="Сохранить название"
                title="Сохранить название"
                :disabled="!canSave"
                @pointerdown.prevent
              >
                <IconDeviceFloppy :size="32"
                                  :stroke-width="1"
                                  aria-hidden="true" />
              </button>
            </div>
            <div :id="nameErrorId"
                 class="invalid-feedback"
                 :class="{ 'd-block': inlineError }">
              {{ inlineError }}
            </div>
          </form>
          <div v-else
               class="list-group-item-content text-break">
            <button
              v-if="list?.canUpload"
              :id="renameButtonId(file)"
              class="btn btn-link p-0 border-0 text-start text-wrap text-break"
              type="button"
              :disabled="editingName"
              :aria-label="'Переименовать ' + file.name"
              title="Переименовать"
              @click="rename(file)"
            >
              {{ file.name }}
            </button>
            <template v-else>
              {{ file.name }}
            </template>
          </div>
          <a
            v-if="fileToRename?.id !== file.id"
            class="btn btn-icon btn-outline-secondary flex-shrink-0"
            :href="fileUrl(file)"
            :download="file.name"
            :aria-label="'Скачать ' + file.name"
            title="Скачать"
            @click.prevent="download(file)"
          >
            <IconDownload :size="18"
                          aria-hidden="true" />
          </a>
        </li>
      </ul>
      <p v-else-if="!listError"
         class="mb-0 text-secondary">
        Файлы пока не прикреплены.
      </p>
    </div>
    <form v-if="selectedFile"
          class="modal-body border-top"
          @submit.prevent="save">
      <label :for="nameId"
             class="form-label required">
        Название файла
      </label>
      <div class="input-group">
        <input
          :id="nameId"
          v-model="name"
          class="form-control"
          :class="{ 'is-invalid': inlineError }"
          type="text"
          :maxlength="nameMaxLength"
          :aria-invalid="!!inlineError"
          :aria-describedby="nameErrorId"
          :disabled="saving"
          required
          @input="nameError = ''"
        >
      </div>
      <div :id="nameErrorId"
           class="invalid-feedback"
           :class="{ 'd-block': inlineError }">
        {{ inlineError }}
      </div>
      <div class="d-flex justify-content-between gap-2 mt-3">
        <button class="btn btn-secondary"
                type="submit"
                :disabled="!canSave">
          <IconUpload :size="18"
                      aria-hidden="true" />
          {{ uploadLabel }}
        </button>
        <button class="btn"
                type="button"
                :disabled="saving"
                @click="cancelNameEditor">
          Отмена
        </button>
      </div>
    </form>
    <div class="modal-footer justify-content-between">
      <div v-if="list?.canUpload && !editingName">
        <input ref="input"
               type="file"
               class="d-none"
               :disabled="loading"
               @change="chooseFile">
        <button class="btn btn-secondary"
                type="button"
                :disabled="loading"
                @click="input?.click()">
          <IconUpload :size="18"
                      aria-hidden="true" />
          Выбрать файл
        </button>
      </div>
      <button class="btn ms-auto"
              type="button"
              :disabled="saving"
              @click="emit('close')">
        Закрыть
      </button>
    </div>
  </FormModal>
</template>

<style scoped>
.object-tax-file-list {
  max-height: min(18rem, 40dvh);
  overflow-y: auto;
  overscroll-behavior-y: contain;
}
</style>
