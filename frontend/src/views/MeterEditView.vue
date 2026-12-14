<script setup lang="ts">
import CardTabLabel from '../components/ui/CardTabLabel.vue';
import { formatDate } from '../use/dateFormat';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import { entityColor } from '../store/colors';
import FormBackButton from '../components/ui/FormBackButton.vue';
import type { FormState } from '../types/components/FormState';
import Badge from '../components/ui/Badge.vue';
import EntityPreviewBadge from '../components/ui/EntityPreviewBadge.vue';
import useCreateNavigation from '../use/createNavigation';
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter, onBeforeRouteLeave } from 'vue-router';
import MeterFields from '../components/MeterFields.vue';
import MeterInstallation from '../components/MeterInstallation.vue';
import MeterRecords from '../components/MeterRecords.vue';
import MeterReadingCreateModal from '../components/MeterReadingCreateModal.vue';
import { useAuthStore } from '../store/auth';
import { useServiceSettingsStore } from '../store/serviceSettings';
import useApi, { ApiError } from '../use/api';
import { meterErrors } from '../use/meterValidation';
import type { Meter } from '../types/models/Meter';
import type { MeterDraft } from '../types/forms/Meter';
import { DATA_SAVED_MESSAGE } from '../messages';

const { returnTarget, returnAfterCreate, returnAfterSave } = useCreateNavigation();
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const settings = useServiceSettingsStore();
const { api, errorText } = useApi();
const record = ref<Meter>();
const readingOpen = ref(false);
const installation = ref<InstanceType<typeof MeterInstallation> | null>(null);
const readingModal = ref<Pick<FormState, 'saving'> | null>(null);
const draft = ref<MeterDraft>({
  utilityId: null,
  createDate: '',
  startRead: '',
  serialNumber: '',
  model: '',
  comment: '',
  nextVerificationDate: '',
  verificationDate: '',
  readingDay: '',
});
const original = ref('');
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const errors = ref<Record<string, string>>({});
const editing = computed(() => !!route.params.id);
const backRoute = computed(() => returnTarget('/meters'));
const title = computed(() =>
  editing.value ? 'Счетчик ' + (record.value?.name ?? 'Загрузка…') : 'Добавить счетчик',
);
const tab = computed(() =>
  route.query.tab === 'verifications' || (settings.meterReadingsEnabled && route.query.tab === 'readings')
    ? String(route.query.tab)
    : 'main',
);
const validation = computed(() => meterErrors(draft.value));
const payload = computed(() => ({
  utilityId: draft.value.utilityId,
  createDate: draft.value.createDate,
  startRead: Number(draft.value.startRead),
  serialNumber: draft.value.serialNumber.trim() || null,
  model: draft.value.model.trim() || null,
  comment: draft.value.comment.trim() || null,
  nextVerificationDate: draft.value.nextVerificationDate,
  verificationDate: draft.value.verificationDate || null,
  readingDay: draft.value.readingDay ? Number(draft.value.readingDay) : null,
}));
const canEdit = computed(() => (editing.value ? auth.canManageMeters : auth.canInstallMeters));
const showReadingDay = computed(() => settings.meterReadingsEnabled && (editing.value || auth.canManageMeters));
const disabled = computed(() => saving.value || !!installation.value?.saving || !canEdit.value);
const canSave = computed(
  () =>
    !disabled.value &&
    !Object.values(validation.value).some(Boolean) &&
    !Object.values(errors.value).some(Boolean) &&
    JSON.stringify(payload.value) !== original.value,
);
const saveLabel = computed(() =>
  saving.value ? 'Сохраняем…' : editing.value ? 'Сохранить' : 'Создать',
);
const readingDayPlaceholder = computed(() => {
  const day = record.value?.installation?.object.readingDay;

  return day ? 'День передачи: ' + day : 'По графику объекта';
});
const objectBadgeColor = computed(
  () => entityColor(record.value?.installation?.object.landLord?.color),
);
const readingDateLabel = computed(
  () => record.value?.nextReadingDueDate ? formatDate(record.value.nextReadingDueDate) : 'Не требуется',
);
const verificationDateLabel = computed(
  () => formatDate(record.value?.nextVerificationDate),
);
const verificationBadgeColor = computed(() => (record.value?.verificationExpired ? 'orange' : undefined));
const verificationBadgeLabel = computed(
  () => (record.value?.verificationExpired ? 'Требуется поверка' : 'Поверка') + ': ' + verificationDateLabel.value,
);
const tabs = computed(() =>
  [
    { id: 'main' as const, label: 'Основное' },
    ...(settings.meterReadingsEnabled ? [{ id: 'readings' as const, label: 'Показания' }] : []),
    { id: 'verifications' as const, label: 'Поверки' },
  ].map((item) => ({ ...item, current: tab.value === item.id ? ('page' as const) : undefined })),
);

function assign(recordValue: Meter) {
  record.value = recordValue;
  draft.value = {
    utilityId: recordValue.utility.id,
    createDate: recordValue.createDate,
    startRead: String(recordValue.startRead),
    serialNumber: recordValue.serialNumber ?? '',
    model: recordValue.model ?? '',
    comment: recordValue.comment ?? '',
    nextVerificationDate: recordValue.nextVerificationDate,
    verificationDate: recordValue.verificationDate ?? '',
    readingDay: recordValue.readingDay === null ? '' : String(recordValue.readingDay),
  };
  original.value = JSON.stringify(payload.value);
}

async function load() {
  loading.value = true;
  error.value = '';

  try {
    if (editing.value) {
      assign(await api<Meter>('/api/meters/' + route.params.id));
    }
  } catch (e) {
    error.value = errorText(e);
  } finally {
    loading.value = false;
  }
}

function utilityChanged() {
  clearErrors();
}

function clearErrors() {
  errors.value = {};
}

async function save() {
  if (!canSave.value) return;

  saving.value = true;
  error.value = '';

  try {
    const meter = await api<Meter>('/api/meters' + (editing.value ? '/' + route.params.id : ''), {
      method: editing.value ? 'PUT' : 'POST',
      body: JSON.stringify(payload.value),
    });

    showNotice(DATA_SAVED_MESSAGE);
    saving.value = false;

    if (!editing.value) {
      await returnAfterCreate('/meters');

      return;
    } else {
      assign(meter);
    }

    saving.value = false;
    await returnAfterSave();
  } catch (e) {
    error.value = errorText(e);

    if (e instanceof ApiError) errors.value = e.errors;
  } finally {
    saving.value = false;
  }
}

function selectTab(id: string) {
  void router.replace({ query: { ...route.query, tab: id } });
}

async function readingCreated() {
  readingOpen.value = false;
  await load();
}

onBeforeRouteLeave(
  () => !auth.user || (!saving.value && !readingModal.value?.saving && !installation.value?.saving),
);
onMounted(load);
</script>

<template>
  <div class="page-heading">
    <div>
      <h1>
        {{ title }}
      </h1>
      <p>
        Параметры прибора, место установки и сроки поверки.
      </p>
    </div>
    <RouterLink
      :to="backRoute"
      class="btn"
    >
      К списку
    </RouterLink>
  </div>
  <ReportNotice
    v-if="error"
    :message="error"
  />
  <ReportNotice
    v-if="record?.verificationExpired"
    tone="warning"
    :message="`Требуется поверка: срок истёк ${verificationDateLabel}. Прибор можно использовать с предупреждением до проведения поверки.`"
  />
  <ReportNotice
    v-if="settings.meterReadingsEnabled && record?.readingSubmittedLate"
    tone="warning"
    message="Показания за текущий месяц переданы с просрочкой: дата снятия позже установленного срока."
  />
  <p
    v-if="loading"
    role="status"
  >
    Загрузка…
  </p>
  <section
    v-if="!loading && (!editing || record)"
    class="card"
  >
    <div
      v-if="editing"
      class="card-header"
    >
      <nav
        class="nav nav-tabs card-header-tabs"
        aria-label="Карточка прибора"
      >
        <button
          v-for="item in tabs"
          :key="item.id"
          type="button"
          class="nav-link"
          :class="{ active: tab === item.id }"
          :aria-current="item.current"
          @click="selectTab(item.id)"
        >
          <CardTabLabel
            :icon="item.id"
            :label="item.label"
          />
        </button>
      </nav>
    </div>
    <div
      v-if="record"
      class="card-body d-flex flex-wrap align-items-center gap-2 py-2 flex-grow-0"
    >
      <EntityPreviewBadge
        v-if="record.installation"
        :to="'/objects/' + record.installation.object.id"
        :entity-color="objectBadgeColor"
        wrap
      >
        Объект: {{ record.installation.object.name }}
      </EntityPreviewBadge>
      <EntityPreviewBadge
        v-if="record.installation?.type === 'space'"
        :to="'/spaces/' + record.installation.id"
        wrap
      >
        Помещение: {{ record.installation.name }}
      </EntityPreviewBadge>
      <Badge
        v-if="!record.installation"
        color="green"
      >
        Не установлен
      </Badge>
      <Badge v-if="settings.meterReadingsEnabled">
        Показания: {{ readingDateLabel }}
      </Badge>
      <Badge :color="verificationBadgeColor">
        {{ verificationBadgeLabel }}
      </Badge>
    </div>
    <div
      v-if="tab === 'main' || !editing"
      class="card-body"
    >
      <form
        novalidate
        @submit.prevent="save"
        @input="clearErrors"
        @change="clearErrors"
      >
        <MeterFields
          v-model="draft"
          :initial-utility="record?.utility"
          :disabled="disabled"
          :readonly-verification="editing"
          :show-reading-day="showReadingDay"
          :reading-day-placeholder="readingDayPlaceholder"
          :errors="errors"
          :validation="validation"
          @utility-changed="utilityChanged"
          @changed="clearErrors"
        />
        <div class="d-flex flex-wrap gap-2 mt-3">
          <button
            v-if="canEdit"
            type="submit"
            class="btn btn-primary"
            :disabled="!canSave"
            :title="saveLabel"
          >
            {{ saveLabel }}
          </button>
          <MeterInstallation
            v-if="record"
            ref="installation"
            :meter="record"
            :disabled="saving"
            @updated="assign"
            @create-reading="readingOpen = true"
          />
          <FormBackButton :to="backRoute" />
        </div>
      </form>
    </div>
    <MeterRecords
      v-else-if="record && tab === 'readings'"
      :meter-id="record.id"
      :meter="record"
      kind="readings"
      @create-reading="readingOpen = true"
    />
    <MeterRecords
      v-else-if="record && tab === 'verifications'"
      :meter-id="record.id"
      :meter="record"
      kind="verifications"
    />
  </section>
  <MeterReadingCreateModal
    ref="readingModal"
    v-if="auth.canEditMeterReadings && readingOpen && record"
    :meter="record"
    @close="readingOpen = false"
    @saved="readingCreated"
  />
</template>
