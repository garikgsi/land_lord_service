<script setup lang="ts">
import { IconCalculator, IconChevronRight, IconGauge } from '@tabler/icons-vue';
import { computed, onMounted, ref } from 'vue';
import FormModal from '../components/ui/FormModal.vue';
import ModalFormActions from '../components/ui/ModalFormActions.vue';
import NotificationChannelSchedules from '../components/ui/NotificationChannelSchedules.vue';
import PaymentDueDay from '../components/ui/PaymentDueDay.vue';
import PaymentOrderSelect from '../components/ui/PaymentOrderSelect.vue';
import { contractPaymentOrderLabels } from '../store/contracts';
import type { UtilityPaymentSettings } from '../types/models/ServiceSettings';
import { validPaymentDay } from '../use/contractValidation';
import { DATA_SAVED_MESSAGE } from '../messages';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi from '../use/api';
import { showNotice } from '../use/notice';

const settings = useServiceSettingsStore();
const { api, errorText } = useApi();
const utilityPath = '/api/settings/utility-payment';
const utilityLabel = 'Расчёт коммуналки';
const utility = ref<UtilityPaymentSettings | null>(null);
const utilityDraft = ref<{ order: UtilityPaymentSettings['paymentOrder']; day: string; lastDay: boolean } | null>(null);
const savingUtility = ref(false);
const utilityValue = computed(() => {
  if (!utility.value) return '';

  const { paymentOrder, paymentDueDay } = utility.value;
  const day = paymentDueDay === null ? 'последний день' : paymentDueDay + '-е число';
  const month = paymentOrder === 'credit' ? 'следующего месяца' : 'месяца начисления';

  return contractPaymentOrderLabels[paymentOrder] + ' · ' + day + ' ' + month;
});
const utilityInput = computed<UtilityPaymentSettings | null>(() => {
  const value = utilityDraft.value;

  if (!value || (!value.lastDay && !validPaymentDay(value.day))) return null;

  return { paymentOrder: value.order, paymentDueDay: value.lastDay ? null : Number(value.day) };
});
const exampleDueDate = computed(() => {
  if (!utilityInput.value) return '';

  const { paymentOrder, paymentDueDay } = utilityInput.value;

  // Пример всегда за январь 2026 года.
  if (paymentOrder === 'credit') return (paymentDueDay ?? 28) + '\u00a0февраля\u00a02026\u00a0года';

  return (paymentDueDay ?? 31) + '\u00a0января\u00a02026\u00a0года';
});
const dayError = computed(() => utilityInput.value ? '' : 'Укажите число месяца от 1 до 28.');
const canSaveUtility = computed(() => utilityInput.value !== null && (
  utilityInput.value.paymentOrder !== utility.value?.paymentOrder ||
  utilityInput.value.paymentDueDay !== utility.value?.paymentDueDay
));

function editUtility() {
  if (!utility.value) return;

  saveError.value = '';
  const { paymentOrder, paymentDueDay } = utility.value;

  utilityDraft.value = { order: paymentOrder, day: String(paymentDueDay ?? ''), lastDay: paymentDueDay === null };
}

async function saveUtility() {
  if (!canSaveUtility.value || savingUtility.value) return;

  saveError.value = '';
  savingUtility.value = true;

  try {
    utility.value = await api<UtilityPaymentSettings>(utilityPath, {
      method: 'PUT',
      body: JSON.stringify(utilityInput.value),
    });
    utilityDraft.value = null;
    showNotice(DATA_SAVED_MESSAGE);
  } catch (cause) {
    saveError.value = errorText(cause);
  } finally {
    savingUtility.value = false;
  }
}

const meterReadingsLabel = 'Вести учёт передачи показаний счётчиков';
const draft = ref<boolean | null>(null);
const loading = ref(true);
const loadError = ref('');
const saveError = ref('');
const currentValue = computed(() => settings.meterReadingsEnabled ? 'Включено' : 'Выключено');
const canSave = computed(() => draft.value !== null && draft.value !== settings.meterReadingsEnabled);

async function load() {
  loading.value = true;
  loadError.value = '';

  try {
    const [terms] = await Promise.all([api<UtilityPaymentSettings>(utilityPath), settings.refresh()]);

    utility.value = terms;
  } catch (cause) {
    loadError.value = errorText(cause);
  } finally {
    loading.value = false;
  }
}

function beginEdit() {
  saveError.value = '';
  draft.value = settings.meterReadingsEnabled;
}

function closeEditor() {
  draft.value = null;
}

async function save() {
  if (draft.value === null || !canSave.value || settings.saving) return;

  saveError.value = '';

  try {
    await settings.save(draft.value);
    closeEditor();
    showNotice(DATA_SAVED_MESSAGE);
  } catch (cause) {
    saveError.value = errorText(cause);
  }
}

onMounted(load);
</script>

<template>
  <div class="page-heading">
    <h1>
      Настройки
    </h1>
  </div>

  <div class="d-grid gap-3">
    <section class="card">
      <div class="card-header">
        <h2 class="card-title fs-2 fw-semibold">
          Общие настройки
        </h2>
      </div>
      <div
        v-if="loading"
        class="card-body text-secondary"
        role="status"
      >
        Загружаем настройки…
      </div>
      <div
        v-else-if="loadError"
        class="card-body"
      >
        <div
          class="alert alert-danger"
          role="alert"
        >
          {{ loadError }}
        </div>
        <button
          type="button"
          class="btn btn-outline-secondary"
          @click="load"
        >
          Повторить загрузку
        </button>
      </div>
      <div
        v-else
        class="list-group list-group-flush"
      >
        <button
          type="button"
          class="list-group-item list-group-item-action"
          aria-haspopup="dialog"
          @click="beginEdit"
        >
          <span class="list-group-item-media text-secondary">
            <IconGauge
              :size="20"
              aria-hidden="true"
            />
          </span>
          <span class="list-group-item-content">
            <span class="list-group-item-title text-wrap fw-medium">
              {{ meterReadingsLabel }}
            </span>
            <span class="list-group-item-description small">
              {{ currentValue }}
            </span>
          </span>
          <IconChevronRight
            class="list-group-item-meta"
            :size="18"
            aria-hidden="true"
          />
        </button>
        <button
          type="button"
          class="list-group-item list-group-item-action"
          aria-haspopup="dialog"
          @click="editUtility"
        >
          <span class="list-group-item-media text-secondary">
            <IconCalculator
              :size="20"
              aria-hidden="true"
            />
          </span>
          <span class="list-group-item-content">
            <span class="list-group-item-title text-wrap fw-medium">
              {{ utilityLabel }}
            </span>
            <span class="list-group-item-description small text-wrap">
              {{ utilityValue }}
            </span>
          </span>
          <IconChevronRight
            class="list-group-item-meta"
            :size="18"
            aria-hidden="true"
          />
        </button>
      </div>
    </section>

    <NotificationChannelSchedules />
  </div>

  <FormModal
    v-if="utilityDraft"
    :title="utilityLabel"
    :busy="savingUtility"
    compact
    @close="utilityDraft = null"
  >
    <form @submit.prevent="saveUtility">
      <div class="modal-body">
        <div
          v-if="saveError"
          class="alert alert-danger"
          role="alert"
        >
          {{ saveError }}
        </div>
        <PaymentDueDay
          id="utility-payment-day"
          v-model="utilityDraft.day"
          v-model:last-day="utilityDraft.lastDay"
          :disabled="savingUtility"
          :validation-error="dayError"
        />
        <div class="mt-3">
          <PaymentOrderSelect
            id="utility-payment-order"
            v-model="utilityDraft.order"
            :disabled="savingUtility"
          />
        </div>
        <p class="form-hint mt-3 mb-0">
          При кредитном расчёте оплатить нужно в следующем месяце, при авансовом — в месяце начисления.
        </p>
        <p
          v-if="exampleDueDate"
          class="form-hint mt-2 mb-0"
          aria-live="polite"
        >
          Период: <span class="text-blue">
            январь&nbsp;2026&nbsp;года
          </span>
          <br />
          оплата до <span class="text-blue">
            {{ exampleDueDate }}
          </span>.
        </p>
      </div>
      <ModalFormActions
        :saving="savingUtility"
        :can-save="canSaveUtility"
        @close="utilityDraft = null"
      />
    </form>
  </FormModal>

  <FormModal
    v-if="draft !== null"
    :title="meterReadingsLabel"
    :busy="settings.saving"
    compact
    @close="closeEditor"
  >
    <form @submit.prevent="save">
      <div class="modal-body">
        <div
          v-if="saveError"
          class="alert alert-danger"
          role="alert"
        >
          {{ saveError }}
        </div>
        <label class="form-check form-switch mb-0">
          <input
            v-model="draft"
            class="form-check-input"
            type="checkbox"
            role="switch"
            :disabled="settings.saving"
            autofocus
          />
          <span class="form-check-label">
            Вести учёт показаний
          </span>
        </label>
      </div>
      <ModalFormActions
        :saving="settings.saving"
        :can-save="canSave"
        @close="closeEditor"
      />
    </form>
  </FormModal>
</template>
