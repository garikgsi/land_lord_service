<script setup lang="ts">
import { IconChevronDown, IconChevronUp, IconPaperclip, IconPencil, IconPlus, IconX } from '@tabler/icons-vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ObjectTaxAccruals from './ObjectTaxAccruals.vue';
import ObjectTaxFilesModal from './ObjectTaxFilesModal.vue';
import Badge from './ui/Badge.vue';
import DataTableActions from './ui/DataTableActions.vue';
import DataTableColumns from './ui/DataTableColumns.vue';
import DataTableFilters from './ui/DataTableFilters.vue';
import DeleteConfirmModal from './ui/DeleteConfirmModal.vue';
import FormModal from './ui/FormModal.vue';
import ModalFormActions from './ui/ModalFormActions.vue';
import ReferenceSelect from './ui/ReferenceSelect.vue';
import TextInput from './ui/TextInput.vue';
import type { ObjectTax, ObjectTaxAccrualRow, ObjectTaxList } from '../types/models/ObjectTax';
import type { ApiErrors } from '../types/use/Api';
import useApi, { ApiError } from '../use/api';
import { dateError } from '../use/meterValidation';
import { useUserPreferencesStore } from '../store/userPreferences';
import {
  objectTaxTableColumns,
  objectTaxTableName,
  taxPaymentStatus,
  taxPaymentStatusLabels,
} from '../use/objectTaxAccrualTable';
import { objectTaxBadge } from '../use/objectTaxBadge';
import { useTableColumns } from '../use/tablePreferences';
import { showNotice } from '../use/notice';

const props = defineProps<{ objectId?: number; dashboard?: boolean }>();
const emit = defineEmits<{ summaryFiltersChange: [filters: string] }>();
const { api, errorText } = useApi();
const endpoint = props.objectId === undefined ? '/api/object-tax-accruals' : '/api/objects/' + props.objectId + '/taxes';
const availableTypesEndpoint = '/api/taxes?excludeLinkedObjectId=' + props.objectId;
const list = ref<ObjectTaxList>();
const year = ref('');
const filterTax = ref('');
const filterContractor = ref('');
const filterObject = ref('');
const filterStatus = ref<keyof typeof taxPaymentStatusLabels | ''>('');
const pendingOnly = ref(!!props.dashboard);
const pendingLabel = computed(() => props.dashboard ? 'Не начислено или не оплачено' : 'Не начислено');
const preferences = useUserPreferencesStore();
const registry = computed(() => props.objectId === undefined);

if (props.dashboard) {
  const summaryFilters = computed(() => {
    const query = new URLSearchParams();
    const filters = {
      year: year.value,
      objectId: filterObject.value,
      taxId: filterTax.value,
      contractorId: filterContractor.value,
      status: filterStatus.value,
      unpaidOrUnaccrued: pendingOnly.value ? '1' : '',
    };

    for (const [key, value] of Object.entries(filters)) {
      if (value) query.set(key, value);
    }

    return query.toString();
  });

  watch(summaryFilters, (filters) => emit('summaryFiltersChange', filters), { immediate: true });
}

const {
  columnOptions,
  sortableColumns,
  sort,
  toggleColumn,
  updateColumns,
  updateSort,
} = useTableColumns(() => objectTaxTableName(registry.value), () => objectTaxTableColumns(registry.value));
const loading = ref(false);
const error = ref('');
const open = ref(false);
const editing = ref<ObjectTax>();
const fileAssignment = ref<ObjectTax>();
const taxId = ref<number | null>(null);
const validFrom = ref('');
const validUntil = ref('');
const indefinite = ref(true);
const active = ref(true);
const contractorId = ref<number | null>(null);
const saving = ref(false);
const saveError = ref('');
const toUnlink = ref<ObjectTax>();
const unlinking = ref(false);
const unlinkError = ref('');
const errors = ref<ApiErrors>({});
let controller: AbortController | undefined;

const objectTaxes = computed(() => list.value?.items ?? []);
const years = computed(() => [...new Set(objectTaxes.value.flatMap(({ periods }) =>
  periods.map(({ periodStart }) => periodStart.slice(0, 4)),
))].sort((a, b) => b.localeCompare(a)));
const taxOptions = computed(() => [...new Map(objectTaxes.value.map((row) => [row.taxId, row.name])).entries()]);
const contractorOptions = computed(() => [...new Map(objectTaxes.value.map((row) => [row.contractorId, row.counterparty])).entries()]);
const objectOptions = computed(() => [...new Map(objectTaxes.value.map((row) => [row.objectId, row.objectName])).entries()]);
const groups = computed(() => objectTaxes.value
  .filter((row) => (!filterTax.value || String(row.taxId) === filterTax.value)
    && (!filterContractor.value || String(row.contractorId) === filterContractor.value)
    && (!filterObject.value || String(row.objectId) === filterObject.value))
  .map((objectTax) => {
    const rows = rowsFor(objectTax);

    return { objectTax, rows, badge: objectTaxBadge(rows) };
  })
  .filter(({ rows }) => !year.value || rows.length > 0));
const registryRows = computed(() => groups.value.flatMap(({ rows }) => rows)
  .filter((row) => {
    const accrual = row.accrual;
    const matchesScope = pendingOnly.value
      ? !accrual || (props.dashboard && Number(accrual.outstandingAmount) > 0)
      : !!accrual;

    if (!matchesScope) return false;

    const status = filterStatus.value;

    return status === 'debt' ? row.status === 'overdue' : !status || taxPaymentStatus(row) === status;
  })
  .sort((a, b) => b.periodStart.localeCompare(a.periodStart) || a.objectName.localeCompare(b.objectName)));
const modalTitle = computed(() => editing.value ? 'Изменить обязательство' : 'Добавить обязательство');
const initialContractor = computed(() => {
  const row = editing.value;

  return row ? { id: row.contractorId, name: row.counterparty } : undefined;
});
const startError = computed(() => dateError(validFrom.value));
const endError = computed(() => indefinite.value
  ? ''
  : dateError(validUntil.value) || (validUntil.value < validFrom.value ? 'Проверьте срок действия.' : ''));
const canSave = computed(() => contractorId.value !== null && (editing.value !== undefined || taxId.value !== null)
  && !startError.value && !endError.value);

function rowsFor(objectTax: ObjectTax): ObjectTaxAccrualRow[] {
  return objectTax.periods
    .filter((period) => !year.value || period.periodStart.startsWith(year.value + '-'))
    .map((period) => ({
      ...period,
      id: objectTax.id + ':' + period.id,
      paidAmount: period.accrual?.paidAmount ?? null,
      objectTax,
      objectName: objectTax.objectName,
      taxName: objectTax.name,
    }));
}

function expanded(id: number) {
  return preferences.values[`object-tax.${id}.expanded`] === true;
}

function toggle(id: number) {
  preferences.set(`object-tax.${id}.expanded`, !expanded(id));
}

function showEditor(row?: ObjectTax) {
  editing.value = row;
  contractorId.value = row?.contractorId ?? null;
  taxId.value = row?.taxId ?? null;
  validFrom.value = row?.validFrom ?? list.value?.today ?? '';
  validUntil.value = row?.validUntil ?? '';
  indefinite.value = !row?.validUntil;
  active.value = row?.active ?? true;
  saveError.value = '';
  errors.value = {};
  open.value = true;
}

function confirmUnlink(row: ObjectTax) {
  toUnlink.value = row;
  unlinkError.value = '';
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  error.value = '';
  loading.value = true;

  try {
    const result = await api<ObjectTaxList>(endpoint, { signal: current.signal });

    if (current.signal.aborted) return;

    list.value = result;

    if (filterTax.value && !taxOptions.value.some(([id]) => String(id) === filterTax.value)) filterTax.value = '';

    if (filterContractor.value && !contractorOptions.value.some(([id]) => String(id) === filterContractor.value)) filterContractor.value = '';

    if (filterObject.value && !objectOptions.value.some(([id]) => String(id) === filterObject.value)) filterObject.value = '';

    if (year.value && !years.value.includes(year.value)) year.value = '';
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

async function save() {
  if (saving.value || !canSave.value) return;

  saving.value = true;
  saveError.value = '';
  errors.value = {};
  const row = editing.value;
  const body = {
    taxId: taxId.value,
    contractorId: contractorId.value,
    validFrom: validFrom.value,
    validUntil: indefinite.value ? null : validUntil.value,
    active: active.value,
  };

  try {
    await api(row ? endpoint + '/' + row.id : endpoint, {
      method: row ? 'PUT' : 'POST',
      body: JSON.stringify(body),
    });
    open.value = false;
    showNotice(row ? 'Обязательство сохранено.' : 'Обязательство добавлено.');
    await load();
  } catch (e) {
    saveError.value = errorText(e);

    if (e instanceof ApiError) errors.value = e.errors;
  } finally {
    saving.value = false;
  }
}

async function unlink() {
  if (!toUnlink.value || unlinking.value) return;

  unlinking.value = true;
  unlinkError.value = '';

  try {
    await api(endpoint + '/' + toUnlink.value.id, { method: 'DELETE' });
    toUnlink.value = undefined;
    showNotice('Обязательство удалено.');
    await load();
  } catch (e) {
    unlinkError.value = errorText(e);
  } finally {
    unlinking.value = false;
  }
}

onMounted(load);
onBeforeUnmount(() => controller?.abort());
</script>

<template>
  <div class="card-body">
    <div
      v-if="error"
      class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2"
      role="alert"
    >
      <span>
        {{ error }}
      </span>
      <button
        class="btn btn-sm"
        type="button"
        @click="load"
      >
        Повторить
      </button>
    </div>
    <p
      v-if="loading && !list"
      class="text-secondary"
      role="status"
    >
      Загрузка…
    </p>
    <template v-if="list">
      <div
        class="data-table-toolbar mb-3"
        :class="{ 'align-items-xl-end': !registry }"
      >
        <div class="data-table-filter-area">
          <DataTableFilters>
            <div v-if="registry">
              <label for="object-tax-filter-object"
                     class="form-label">
                Объект
              </label>
              <select
                id="object-tax-filter-object"
                v-model="filterObject"
                class="form-select"
              >
                <option value="">
                  Все объекты
                </option>
                <option
                  v-for="[id, name] in objectOptions"
                  :key="id"
                  :value="String(id)"
                >
                  {{ name }}
                </option>
              </select>
            </div>
            <div>
              <label for="object-tax-filter-year"
                     class="form-label">
                Год
              </label>
              <select id="object-tax-filter-year"
                      v-model="year"
                      class="form-select">
                <option value="">
                  Все годы
                </option>
                <option v-for="option in years"
                        :key="option"
                        :value="option">
                  {{ option }}
                </option>
              </select>
            </div>
            <div>
              <label for="object-tax-filter-type"
                     class="form-label">
                Вид начисления
              </label>
              <select id="object-tax-filter-type"
                      v-model="filterTax"
                      class="form-select">
                <option value="">
                  Все виды
                </option>
                <option v-for="[id, name] in taxOptions"
                        :key="id"
                        :value="String(id)">
                  {{ name }}
                </option>
              </select>
            </div>
            <div>
              <label for="object-tax-filter-contractor"
                     class="form-label">
                Контрагент
              </label>
              <select id="object-tax-filter-contractor"
                      v-model="filterContractor"
                      class="form-select">
                <option value="">
                  Все контрагенты
                </option>
                <option v-for="[id, name] in contractorOptions"
                        :key="id"
                        :value="String(id)">
                  {{ name }}
                </option>
              </select>
            </div>
            <div v-if="registry">
              <label for="object-tax-filter-status"
                     class="form-label">
                Статус
              </label>
              <select
                id="object-tax-filter-status"
                v-model="filterStatus"
                class="form-select"
              >
                <option value="">
                  Все статусы
                </option>
                <option
                  v-for="(label, status) in taxPaymentStatusLabels"
                  :key="status"
                  :value="status"
                >
                  {{ label }}
                </option>
              </select>
            </div>
            <div v-if="registry">
              <label class="form-check form-switch">
                <input
                  v-model="pendingOnly"
                  type="checkbox"
                  role="switch"
                  class="form-check-input"
                />
                <span class="form-check-label">
                  {{ pendingLabel }}
                </span>
              </label>
            </div>
          </DataTableFilters>
        </div>
        <div class="data-table-actions">
          <DataTableActions :actions="[]">
            <button
              v-if="!registry && list.canLink"
              class="btn btn-secondary"
              type="button"
              :disabled="loading"
              aria-label="Добавить обязательство"
              @click="showEditor()"
            >
              <IconPlus :size="18"
                        aria-hidden="true" />
              Обязательство
            </button>
            <template #columns>
              <DataTableColumns
                class="d-none d-md-block"
                :columns="columnOptions"
                :sortable-columns="sortableColumns"
                :sort="sort"
                :busy="loading"
                @toggle="toggleColumn"
                @reset="updateColumns([])"
                @sort="updateSort"
              />
            </template>
          </DataTableActions>
        </div>
      </div>
      <ObjectTaxAccruals
        v-if="registry"
        :rows="registryRows"
        :can-post="list.canPost"
        :today="list.today"
        :loading="loading"
        global
        @saved="load"
      />
      <div
        v-else-if="groups.length"
        class="accordion"
      >
        <section
          v-for="{ objectTax, rows, badge } in groups"
          :key="objectTax.id"
          class="accordion-item"
        >
          <div
            class="accordion-header object-tax-header"
            :class="{ 'border-bottom': expanded(objectTax.id) }"
          >
            <div class="object-tax-heading">
              <h2
                :id="'object-tax-heading-' + objectTax.id"
                class="card-title mb-0"
              >
                {{ objectTax.name }}
              </h2>
              <Badge
                v-if="badge"
                :color="badge.color"
                :title="badge.title"
              >
                {{ badge.label }}
              </Badge>
            </div>
            <div class="d-flex align-items-center gap-2">
              <button
                class="btn btn-outline-secondary"
                type="button"
                title="Файлы"
                :aria-label="'Файлы · ' + objectTax.name"
                @click="fileAssignment = objectTax"
              >
                <IconPaperclip :size="18"
                               aria-hidden="true" />
                Файлы
              </button>
              <button
                v-if="list.canEditLink"
                class="btn btn-icon btn-outline-secondary"
                type="button"
                title="Редактировать обязательство"
                aria-label="Редактировать обязательство"
                @click="showEditor(objectTax)"
              >
                <IconPencil :size="18"
                            aria-hidden="true" />
              </button>
              <button
                v-if="list.canUnlink"
                class="btn btn-icon btn-outline-secondary"
                type="button"
                title="Удалить обязательство"
                aria-label="Удалить обязательство"
                @click="confirmUnlink(objectTax)"
              >
                <IconX :size="18"
                       aria-hidden="true" />
              </button>
              <button
                class="btn btn-icon btn-secondary btn-ghost"
                type="button"
                :aria-expanded="expanded(objectTax.id)"
                :aria-controls="'object-tax-periods-' + objectTax.id"
                aria-label="Свернуть или развернуть начисления"
                @click="toggle(objectTax.id)"
              >
                <IconChevronDown
                  v-if="!expanded(objectTax.id)"
                  :size="18"
                  aria-hidden="true"
                />
                <IconChevronUp
                  v-else
                  :size="18"
                  aria-hidden="true"
                />
              </button>
            </div>
          </div>
          <div
            v-show="expanded(objectTax.id)"
            :id="'object-tax-periods-' + objectTax.id"
            class="accordion-collapse"
            :aria-labelledby="'object-tax-heading-' + objectTax.id"
          >
            <ObjectTaxAccruals
              :rows="rows"
              :can-post="list.canPost"
              :today="list.today"
              :loading="loading"
              @saved="load"
            />
          </div>
        </section>
      </div>
      <p
        v-else
        class="text-secondary"
      >
        Нет обязательств по выбранным фильтрам.
      </p>
    </template>
    <ObjectTaxFilesModal
      v-if="fileAssignment"
      :assignment="fileAssignment"
      @close="fileAssignment = undefined"
    />
    <DeleteConfirmModal
      v-if="toUnlink"
      title="Удалить обязательство"
      message="Начисления и оплаты по обязательству сохранятся."
      :item-name="toUnlink.name"
      :busy="unlinking"
      :error="unlinkError"
      @cancel="toUnlink = undefined"
      @confirm="unlink"
    />
    <FormModal
      v-if="open"
      :title="modalTitle"
      :busy="saving"
      @close="open = false"
    >
      <form @submit.prevent="save">
        <div class="modal-body">
          <div v-if="saveError"
               class="alert alert-danger"
               role="alert">
            {{ saveError }}
          </div>
          <p v-if="editing"
             class="fw-medium">
            {{ editing.name }}
          </p>
          <div v-else
               class="mb-3">
            <ReferenceSelect
              id="object-tax-type"
              v-model="taxId"
              label="Тип начисления"
              :endpoint="availableTypesEndpoint"
              :allow-create="list?.canCreateTypes"
              :disabled="saving"
              :error="errors.taxId"
            />
          </div>
          <ReferenceSelect
            id="object-tax-provider"
            v-model="contractorId"
            label="Контрагент"
            endpoint="/api/contractors"
            :initial="initialContractor"
            :disabled="saving"
            :error="errors.contractorId"
          />
          <div class="row g-3 mt-1">
            <div class="col-12 col-lg-6">
              <TextInput
                id="object-tax-from"
                v-model="validFrom"
                label="Действует с"
                type="date"
                required
                :disabled="saving"
                :error="errors.validFrom"
                :validation-error="startError"
              />
            </div>
            <div class="col-12 col-lg-6">
              <div class="object-tax-end-date">
                <label class="d-flex align-items-center gap-2 mb-0">
                  <input
                    v-model="indefinite"
                    class="form-check-input m-0 flex-shrink-0"
                    type="checkbox"
                    :disabled="saving"
                  />
                  <span class="form-check-label">
                    Бессрочно
                  </span>
                </label>
                <TextInput
                  id="object-tax-until"
                  v-model="validUntil"
                  label="Действует по"
                  type="date"
                  :min="validFrom"
                  :disabled="saving || indefinite"
                  :required="!indefinite"
                  :error="errors.validUntil"
                  :validation-error="endError"
                />
              </div>
            </div>
          </div>
          <label class="form-check mt-3 mb-0">
            <input v-model="active"
                   class="form-check-input"
                   type="checkbox"
                   :disabled="saving" />
            <span class="form-check-label">
              Активен
            </span>
          </label>
        </div>
        <ModalFormActions :can-save="canSave"
                          :saving="saving"
                          @close="open = false" />
      </form>
    </FormModal>
  </div>
</template>

<style scoped>
.object-tax-header {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: .75rem;
  padding: .375rem var(--tblr-accordion-btn-padding-x);
}

.object-tax-heading {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(7rem, 3fr);
  align-items: center;
  justify-items: start;
  gap: .25rem .75rem;
}

.object-tax-heading .card-title {
  overflow-wrap: anywhere;
}

@media (max-width: 575.98px) {
  .object-tax-header,
  .object-tax-heading {
    grid-template-columns: minmax(0, 1fr);
  }
}

.object-tax-end-date {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  column-gap: .5rem;
}

.object-tax-end-date > label:first-child {
  grid-area: 2 / 1;
}

.object-tax-end-date :deep(.form-label) {
  grid-area: 1 / 1 / 2 / -1;
}

.object-tax-end-date :deep(.form-control) {
  grid-area: 2 / 2;
  min-inline-size: 0;
}

.object-tax-end-date :deep(.invalid-feedback) {
  grid-area: 3 / 1 / 4 / -1;
}
</style>
