<script setup lang="ts">
import CardTabLabel from '../components/ui/CardTabLabel.vue';
import ReportNotice from '../components/ui/ReportNotice.vue';
import { showNotice } from '../use/notice';
import { entityColor } from '../store/colors';
import FormBackButton from '../components/ui/FormBackButton.vue';
import Badge from '../components/ui/Badge.vue';
import EntityPreviewBadge from '../components/ui/EntityPreviewBadge.vue';
import useCreateNavigation from '../use/createNavigation';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import TextInput from '../components/ui/TextInput.vue';
import IntInput from '../components/ui/IntInput.vue';
import ConfirmModal from '../components/ui/ConfirmModal.vue';
import type { ContractSigningPreview } from '../types/api/ContractSigningPreview';
import ReferenceSelect from '../components/ui/ReferenceSelect.vue';
import ContractFiles from '../components/ContractFiles.vue';
import ContractActions from '../components/ContractActions.vue';
import ContractHistory from '../components/ContractHistory.vue';
import ContractMeters from '../components/ContractMeters.vue';
import ContractAccruals from '../components/ContractAccruals.vue';
import type { ContractTab } from '../types/components/ContractTabs';
import { useAuthStore } from '../store/auth';
import { contractPaymentAmountLabels, contractPaymentOrderLabels, contractPaymentPeriodLabels, contractStatusColors, contractStatusLabels, contractUtilityPaymentLabels } from '../store/contracts';
import useApi, { ApiError } from '../use/api';
import { compareDecimal, signedAreaLimit } from '../use/decimal';
import { formatMoney, formatRubles } from '../use/moneyFormat';
import type { SpaceAvailability } from '../types/api/SpaceAvailability';
import useContractPayments from '../use/contractPayments';
import useContractValidation from '../use/contractValidation';
import type { Contract, SecurityDepositBalance } from '../types/models/Contract';
import type { ContractDraft } from '../types/forms/Contract';
import type { Renter } from '../types/models/Renter';
import type { ContractType } from '../types/models/ContractType';
import type { ReferenceOption } from '../types/components/ui/ReferenceInput';
import type { NamedRecord } from '../types/models/NamedRecord';
import type { RegistryList } from '../types/api/Registry';
import type { ApiErrors } from '../types/use/Api';
import { DATA_SAVED_MESSAGE } from '../messages';

const { returnAfterCreate, returnAfterSave } = useCreateNavigation();
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const { api, errorText } = useApi();
const validation = useContractValidation();
const creating = computed(() => !route.params.id);
const fixedObject = computed(() => creating.value && Number(route.query.objectId) > 0);
const partyColumnClass = computed(() =>
  fixedObject.value ? 'col-12 col-lg-6' : 'col-12 col-lg-4',
);
const record = ref<Contract>();
const previous = ref<Contract>();
const initialObject = ref<NamedRecord>();
const initialRenter = ref<Renter>();
const contractTypes = ref<ContractType[]>([]);
const loading = ref(true);
const loadError = ref('');
const error = ref('');
const saving = ref(false);
const activeTab = computed<ContractTab>(() => {
  if (record.value && route.query.tab === 'meters') return 'meters';

  if (record.value && route.query.tab === 'accruals') return 'accruals';

  if (record.value?.isSigned && route.query.tab === 'history') return 'history';

  return 'main';
});
const meters = ref<InstanceType<typeof ContractMeters> | null>(null);
const actions = ref<InstanceType<typeof ContractActions> | null>(null);
const history = ref<InstanceType<typeof ContractHistory> | null>(null);
const accruals = ref<InstanceType<typeof ContractAccruals> | null>(null);

watch(activeTab, (tab) => {
  if (tab === 'history') void history.value?.reload();
});
const errors = ref<ApiErrors>({});
const signedErrorId = computed(() => (errors.value.isSigned ? 'contract-signed-error' : undefined));
const attachments = ref<InstanceType<typeof ContractFiles> | null>(null);
const original = ref('');
const signingPreview = ref<ContractSigningPreview | null>(null);
const availability = ref<SpaceAvailability>();
const availabilityLoading = ref(false);
const availabilityError = ref('');
const form = reactive<ContractDraft>({
  objectId: Number(route.query.objectId) || null,
  renterId: null,
  contractTypeId: 1,
  isSigned: true,
  contractNum: '',
  contractDate: '',
  expiryDate: '',
  monthlyPayment: '',
  paymentOrder: 'advance',
  paymentPeriod: 'month',
  paymentDueDay: '5',
  paymentDueLastDay: false,
  utilityPayment: 'variable',
  hasHoliday: false,
  holidayUntil: '',
  securityPayment: '',
  indexationOnRenewal: false,
  square: '',
  spaceName: '',
  increaseDate: '',
  increasePercent: '',
});
const utilityPayment = computed({
  get: () => form.paymentPeriod === 'month' ? form.utilityPayment : 'not_accrued',
  set: (value: ContractDraft['utilityPayment']) => { form.utilityPayment = value; },
});
const { monthlyPayment, securityMatchesMonthly, loadPayments } = useContractPayments(form);
const lockedSpace = computed(() => creating.value && !!previous.value);
const disabled = computed(
  () => !auth.canManageRentalRegistry || saving.value || !!signingPreview.value,
);
const signedFieldsLocked = computed(() => disabled.value || !!record.value?.isSigned);
const initialContractType = computed(() =>
  contractTypes.value.find((type) => type.id === form.contractTypeId),
);
const usesArea = computed(() => initialContractType.value?.usesArea ?? false);
const renewalTypeError = computed(() =>
  previous.value && initialContractType.value && previous.value.contractType.usesArea !== usesArea.value
    ? 'Для смены режима учёта площади оформите отдельный договор.'
    : undefined,
);
const title = computed(() =>
  creating.value
    ? previous.value
      ? 'Новый договор на прежнее помещение'
      : 'Добавить договор'
    : record.value
      ? 'Договор № ' + record.value.contractNum
      : 'Загрузка…',
);
const generatedSpaceName = computed(() => {
  if (!usesArea.value) return initialRenter.value?.name ?? 'Будет создано из названия арендатора';

  return form.square && initialRenter.value
    ? form.square + ' кв.м ' + initialRenter.value.name
    : 'Будет создано из площади и названия арендатора';
});
const securityBadge = computed(() => {
  const balance = record.value?.securityBalance;

  if (!balance) return null;

  const debt = compareDecimal(balance.debt, '0') > 0;
  const amount = debt ? '-' + balance.debt : balance.available;
  const belowRequiredAmount = compareDecimal(balance.available, balance.charged) < 0;

  return {
    label: 'Обеспечительный платёж ' + formatRubles(amount, true),
    color: debt || belowRequiredAmount ? 'red' as const : 'green' as const,
  };
});

function updateSecurityBalance(balance: SecurityDepositBalance | null) {
  if (record.value) record.value.securityBalance = balance;
}

const statusLabel = computed(() => (record.value ? contractStatusLabels[record.value.status] : ''));
const statusColor = computed(() => (record.value ? contractStatusColors[record.value.status] : ''));
const objectRoute = computed(() =>
  record.value ? '/objects/' + record.value.space.object.id : '/objects',
);
const objectCaption = computed(() => record.value?.space.object.name ?? '');
const spaceRoute = computed(() => (record.value ? '/spaces/' + record.value.space.id : '/objects'));
const spaceBadgeColor = computed(() => entityColor(record.value?.landLord.color));
const reminderCaption = computed(() => {
  if (!record.value?.increaseIntervalMonths) return '';

  const next = record.value.nextIndexationReminderDate;

  return (
    'Напоминание каждые ' +
    record.value.increaseIntervalMonths +
    ' мес.' +
    (next ? ' · Следующее: ' + next : '')
  );
});
const spaceCaption = computed(() => record.value?.space.name ?? previous.value?.space.name ?? '');
const areaLimit = computed(() => {
  if (!usesArea.value || !availability.value || lockedSpace.value) return undefined;

  if (record.value?.isSigned) {
    return signedAreaLimit(record.value.space.square, availability.value.availableSquare);
  }

  const end =
    record.value?.annulmentDate && record.value.annulmentDate < form.expiryDate
      ? record.value.annulmentDate
      : form.expiryDate;

  if (end < availability.value.today || end < form.contractDate) return undefined;

  const sameSpace =
    record.value?.space.active &&
    form.objectId === record.value.space.object.id &&
    validation.decimal(form.square.replace(',', '.')) &&
    compareDecimal(form.square, record.value.space.square) === 0;

  return sameSpace ? undefined : availability.value.availableSquare;
});
const needsAvailability = computed(() => {
  if (!usesArea.value || lockedSpace.value) return false;

  const saved = record.value;

  return (
    !saved?.isSigned ||
    form.objectId !== saved.space.object.id ||
    form.contractDate !== saved.contractDate ||
    form.expiryDate !== saved.expiryDate ||
    (validation.decimal(form.square.replace(',', '.')) &&
      compareDecimal(form.square, saved.space.square) !== 0)
  );
});
const validationErrors = computed(() => {
  const issues = validation.contract(form, usesArea.value && !lockedSpace.value, areaLimit.value, creating.value, creating.value);

  if (!creating.value && !form.spaceName.trim()) issues.spaceName = 'Укажите название помещения.';

  return issues;
});
const scheduledIndexationDate = computed({
  get: () => (form.indexationOnRenewal ? '' : form.increaseDate),
  set: (value: string) => {
    form.increaseDate = value;
  },
});
const scheduledIndexationDateError = computed(() =>
  form.indexationOnRenewal ? undefined : errors.value.increaseDate || validationErrors.value.increaseDate,
);
const payload = computed(() => ({
  isSigned: form.isSigned,
  indexationOnRenewal: form.indexationOnRenewal,
  objectId: form.objectId,
  renterId: form.renterId,
  contractTypeId: form.contractTypeId,
  contractNum: form.contractNum.trim(),
  contractDate: form.contractDate,
  expiryDate: form.expiryDate,
  monthlyPayment: form.monthlyPayment.trim().replace(',', '.'),
  paymentOrder: form.paymentOrder,
  paymentPeriod: form.paymentPeriod,
  paymentDueDay: form.paymentDueLastDay ? null : Number(form.paymentDueDay),
  paymentDueLastDay: form.paymentDueLastDay,
  utilityPayment: utilityPayment.value,
  hasHoliday: form.hasHoliday,
  holidayUntil: form.hasHoliday ? form.holidayUntil : null,
  securityPayment: form.securityPayment.trim().replace(',', '.'),
  square: usesArea.value && !lockedSpace.value ? form.square.trim().replace(',', '.') : null,
  spaceName: lockedSpace.value || form.spaceName.trim() === record.value?.space.name ? '' : form.spaceName.trim(),
  previousContractId: creating.value ? (previous.value?.id ?? null) : null,
  increaseDate: scheduledIndexationDate.value || null,
  increasePercent: form.increasePercent.trim().replace(',', '.') || null,
}));
const dirty = computed(
  () => !loading.value && !loadError.value && JSON.stringify(payload.value) !== original.value,
);
const canSave = computed(
  () =>
    !disabled.value &&
    !loading.value &&
    !!initialContractType.value &&
    !renewalTypeError.value &&
    (!needsAvailability.value || (!availabilityLoading.value && !availabilityError.value)) &&
    dirty.value &&
    !Object.keys(validationErrors.value).length &&
    !Object.keys(errors.value).length,
);
const saveLabel = computed(() =>
  saving.value ? 'Сохраняем…' : creating.value ? 'Создать договор' : 'Сохранить',
);
const signingPreviewPath = computed(
  () => '/api/contracts' + (creating.value ? '' : '/' + route.params.id) + '/signing-preview',
);
const signingMessage = computed(() => {
  if (!signingPreview.value) return '';

  const amount = formatMoney(signingPreview.value.totalAmount);

  return 'По договору будут созданы начисления на сумму ' + amount + ' руб. Продолжить?';
});
let controller: AbortController | undefined;
let renterController: AbortController | undefined;
let availabilityController: AbortController | undefined;
let typeController: AbortController | undefined;

async function selectTab(tab: ContractTab) {
  if (meters.value?.saving || attachments.value?.saving) return;

  await router.replace({ query: { ...route.query, tab } });
}

function clearErrors() {
  errors.value = {};
}

function clearErrorsFromInput(event: Event) {
  // Vue updates these controls on change. Clearing errors on input can reset the selection first.
  if (
    event.target instanceof HTMLSelectElement ||
    (event.target instanceof HTMLInputElement && event.target.type === 'checkbox')
  ) return;

  clearErrors();
}

async function loadAvailability(id: number | null) {
  availabilityController?.abort();
  availability.value = undefined;
  availabilityError.value = '';

  if (!id || !usesArea.value || lockedSpace.value) {
    availabilityLoading.value = false;

    return;
  }

  const current = new AbortController();

  availabilityController = current;
  availabilityLoading.value = true;

  try {
    const query = record.value && !record.value.isSigned ? '?contractId=' + record.value.id : '';

    const result = await api<SpaceAvailability>('/api/objects/' + id + '/availability' + query, {
      signal: current.signal,
    });

    if (!current.signal.aborted) availability.value = result;
  } catch (e) {
    if (!current.signal.aborted) availabilityError.value = errorText(e);
  } finally {
    if (!current.signal.aborted) availabilityLoading.value = false;
  }
}

function objectSelected(id: number | null) {
  clearErrors();
  void loadAvailability(id);
}

function rememberContractType(type: ReferenceOption) {
  if ('usesArea' in type && typeof type.usesArea === 'boolean') {
    contractTypes.value = [
      ...contractTypes.value.filter((option) => option.id !== type.id),
      { ...type, usesArea: type.usesArea },
    ];
  }
}

async function contractTypeSelected(id: number | null) {
  typeController?.abort();
  clearErrors();

  if (id && !initialContractType.value) {
    const current = new AbortController();

    typeController = current;

    try {
      const type = await api<ContractType>('/api/contract-types/' + id, { signal: current.signal });

      if (current.signal.aborted) return;

      rememberContractType(type);
    } catch (e) {
      if (!current.signal.aborted) errors.value.contractTypeId = errorText(e);

      return;
    }
  }

  await loadAvailability(form.objectId);
}

async function renterSelected(id: number | null) {
  renterController?.abort();
  clearErrors();
  initialRenter.value = undefined;

  if (!id) return;

  const current = new AbortController();

  renterController = current;

  try {
    const renter = await api<Renter>('/api/renters/' + id, { signal: current.signal });

    if (!current.signal.aborted) initialRenter.value = renter;
  } catch (e) {
    if (!current.signal.aborted) error.value = errorText(e);
  }
}

async function load() {
  controller?.abort();
  const current = new AbortController();

  controller = current;
  loading.value = true;
  loadError.value = '';

  try {
    contractTypes.value = (
      await api<RegistryList<ContractType>>('/api/contract-types', { signal: current.signal })
    ).items;
    let source: Contract | undefined;

    if (!creating.value) {
      source = await api<Contract>('/api/contracts/' + route.params.id, { signal: current.signal });
      record.value = source;
    } else if (route.query.previousContractId) {
      source = await api<Contract>('/api/contracts/' + Number(route.query.previousContractId), {
        signal: current.signal,
      });

      if (!source.canRecontract)
        throw new Error(
          'Этот договор уже завершён или имеет следующий договор. Создайте новый Space.',
        );

      previous.value = source;
    }

    if (source) {
      form.objectId = source.space.object.id;
      form.renterId = source.renter.id;
      rememberContractType(source.contractType);
      form.contractTypeId = source.contractType.id;
      form.square = source.contractType.usesArea ? source.space.square : '';
      form.spaceName = source.space.name;
      form.isSigned = creating.value ? true : source.isSigned;
      form.contractNum = creating.value ? '' : source.contractNum;
      form.contractDate = creating.value
        ? validation.nextDay(source.effectiveEnd)
        : source.contractDate;
      form.expiryDate = creating.value ? '' : source.expiryDate;
      loadPayments(source.monthlyPayment, creating.value ? undefined : source.securityPayment);
      form.hasHoliday = !creating.value && source.hasHoliday;
      form.holidayUntil = creating.value ? '' : (source.holidayUntil ?? '');
      form.utilityPayment = creating.value ? 'variable' : source.utilityPayment;
      form.paymentOrder = source.paymentOrder ?? 'advance';
      form.paymentPeriod = source.paymentPeriod ?? 'month';
      form.paymentDueDay = String(source.paymentDueDay ?? 5);
      form.paymentDueLastDay = source.paymentDueLastDay ?? false;
      form.indexationOnRenewal = !creating.value && source.indexationOnRenewal;
      form.increaseDate = creating.value ? '' : (source.increaseDate ?? '');
      form.increasePercent = creating.value ? '' : (source.increasePercent ?? '');
      initialObject.value = source.space.object;
      initialRenter.value = source.renter;
    } else if (form.objectId) {
      initialObject.value = await api<NamedRecord>('/api/objects/' + form.objectId, {
        signal: current.signal,
      });
    }

    if (current.signal.aborted) return;

    await loadAvailability(form.objectId);
    original.value = JSON.stringify(payload.value);
  } catch (e) {
    if (!current.signal.aborted)
      loadError.value = e instanceof Error && !(e instanceof ApiError) ? e.message : errorText(e);
  } finally {
    if (!current.signal.aborted) loading.value = false;
  }
}

function saveError(e: unknown) {
  signingPreview.value = null;
  error.value = errorText(e);

  if (e instanceof ApiError) {
    errors.value = { ...e.errors };
    delete errors.value.signingConfirmation;
  }
}

async function save() {
  if (!canSave.value) return;

  saving.value = true;
  error.value = '';

  try {
    if (form.isSigned && !record.value?.isSigned) {
      const preview = await api<ContractSigningPreview>(signingPreviewPath.value, {
        method: 'POST',
        body: JSON.stringify(payload.value),
      });

      if (preview.monthCount > 0) {
        signingPreview.value = preview;

        return;
      }
    }

    await persist();
  } catch (e) {
    saveError(e);
  } finally {
    saving.value = false;
  }
}

async function persist(confirmation?: string) {
  const result = await api<Contract>(
    '/api/contracts' + (creating.value ? '' : '/' + route.params.id),
    {
      method: creating.value ? 'POST' : 'PUT',
      body: JSON.stringify({ ...payload.value, signingConfirmation: confirmation ?? null }),
    },
  );

  showNotice(DATA_SAVED_MESSAGE);
  signingPreview.value = null;
  saving.value = false;

  if (creating.value) {
    await returnAfterCreate('/contracts');

    return;
  }

  record.value = result;
  form.spaceName = result.space.name;
  form.square = result.contractType.usesArea ? result.space.square : '';
  initialObject.value = result.space.object;
  original.value = JSON.stringify(payload.value);
  await loadAvailability(form.objectId);
  await returnAfterSave();
}

async function confirmSigning() {
  if (!signingPreview.value || saving.value) return;

  saving.value = true;

  try {
    await persist(signingPreview.value.confirmation);
  } catch (e) {
    saveError(e);
  } finally {
    saving.value = false;
  }
}

function cancelSigning() {
  if (saving.value) return;

  signingPreview.value = null;

  if (record.value?.isSigned === false) form.isSigned = false;
}

async function updated(result: Contract) {
  record.value = result;
  form.renterId = result.renter.id;
  initialRenter.value = result.renter;
  form.expiryDate = result.expiryDate;
  loadPayments(result.monthlyPayment, result.securityPayment);
  form.utilityPayment = result.utilityPayment;
  form.indexationOnRenewal = result.indexationOnRenewal;
  form.increaseDate = result.increaseDate ?? '';
  form.increasePercent = result.increasePercent ?? '';
  showNotice(DATA_SAVED_MESSAGE);
  original.value = JSON.stringify(payload.value);
  void history.value?.reload();
  void accruals.value?.reload();
  await returnAfterSave();
}

onBeforeRouteLeave(
  () =>
    !auth.user ||
    (!saving.value && !actions.value?.busy && !attachments.value?.saving && !meters.value?.saving),
);
onMounted(load);
onBeforeUnmount(() => {
  controller?.abort();
  renterController?.abort();
  availabilityController?.abort();
  typeController?.abort();
});
</script>

<template>
  <div class="page-heading">
    <div class="contract-heading-title">
      <h1>
        {{ title }}
      </h1>
      <p>
        Условия аренды, начисления и документы по договору.
      </p>
    </div>
    <div class="contract-heading-controls d-flex flex-column flex-md-row-reverse align-items-end align-items-md-start align-self-start flex-shrink-0 gap-2">
      <FormBackButton
        to="/contracts"
        header
      />
      <ContractActions
        v-if="record?.isSigned && auth.canManageRentalRegistry"
        ref="actions"
        :contract="record"
        @updated="updated"
      />
    </div>
  </div>
  <p
    v-if="loading"
    role="status"
  >
    Загрузка…
  </p>
  <ReportNotice
    v-else-if="loadError"
    :message="loadError"
    action-label="Повторить"
    action-title="Повторить загрузку данных договора"
    @action="load"
  />
  <template v-else>
    <ReportNotice
      v-if="error"
      :message="error"
    />
    <section class="card">
      <div
        v-if="record"
        class="card-header"
      >
        <div
          class="nav nav-tabs card-header-tabs"
          role="tablist"
          aria-label="Договор"
        >
          <button
            id="contract-main-tab"
            type="button"
            class="nav-link"
            :class="{ active: activeTab === 'main' }"
            role="tab"
            :aria-selected="activeTab === 'main'"
            aria-controls="contract-main-panel"
            @click="selectTab('main')"
          >
            <CardTabLabel
              icon="main"
              label="Основное"
            />
          </button>
          <button
            id="contract-accruals-tab"
            type="button"
            class="nav-link"
            :class="{ active: activeTab === 'accruals' }"
            role="tab"
            :aria-selected="activeTab === 'accruals'"
            aria-controls="contract-accruals-panel"
            @click="selectTab('accruals')"
          >
            <CardTabLabel
              icon="accruals"
              label="Начисления и оплата"
            />
          </button>
          <button
            id="contract-meters-tab"
            type="button"
            class="nav-link"
            :class="{ active: activeTab === 'meters' }"
            role="tab"
            :aria-selected="activeTab === 'meters'"
            aria-controls="contract-meters-panel"
            @click="selectTab('meters')"
          >
            <CardTabLabel
              icon="meters"
              label="Счетчики"
            />
          </button>
          <button
            v-if="record.isSigned"
            id="contract-history-tab"
            type="button"
            class="nav-link"
            :class="{ active: activeTab === 'history' }"
            role="tab"
            :aria-selected="activeTab === 'history'"
            aria-controls="contract-history-panel"
            @click="selectTab('history')"
          >
            <CardTabLabel
              icon="history"
              label="История изменений"
            />
          </button>
        </div>
      </div>
      <div class="tab-content">
        <div
          v-show="activeTab === 'main'"
          id="contract-main-panel"
          role="tabpanel"
          aria-labelledby="contract-main-tab"
        >
          <form
            novalidate
            @submit.prevent="save"
            @input="clearErrorsFromInput"
            @change="clearErrors"
          >
            <div class="card-body">
              <div
                v-if="record"
                class="d-flex align-items-center flex-wrap gap-2 mb-3"
              >
                <Badge :color="statusColor">
                  {{ statusLabel }}
                </Badge>
                <EntityPreviewBadge
                  :to="objectRoute"
                  :entity-color="spaceBadgeColor"
                  wrap
                >
                  {{ objectCaption }}
                </EntityPreviewBadge>
                <EntityPreviewBadge
                  :to="spaceRoute"
                  :entity-color="spaceBadgeColor"
                  wrap
                >
                  {{ spaceCaption }}
                </EntityPreviewBadge>
                <Badge
                  v-if="securityBadge"
                  :color="securityBadge.color"
                  wrap
                >
                  {{ securityBadge.label }}
                </Badge>
              </div>
              <p
                v-if="previous"
                class="text-secondary"
              >
                {{ spaceCaption }}
              </p>
              <p
                v-if="reminderCaption"
                class="text-secondary"
              >
                {{ reminderCaption }}
              </p>
              <ReportNotice
                v-if="needsAvailability && availabilityError"
                :message="availabilityError"
                action-label="Повторить"
                action-title="Повторить проверку свободной площади"
                @action="loadAvailability(form.objectId)"
              />
              <div class="row g-3">
                <div
                  v-if="!fixedObject"
                  class="col-12 col-lg-4"
                >
                  <ReferenceSelect
                    id="contract-object"
                    v-model="form.objectId"
                    label="Объект"
                    endpoint="/api/objects"
                    :initial="initialObject"
                    :disabled="signedFieldsLocked || lockedSpace"
                    :error="errors.objectId"
                    @update:model-value="objectSelected"
                  />
                </div>
                <div :class="partyColumnClass">
                  <ReferenceSelect
                    id="contract-renter"
                    v-model="form.renterId"
                    label="Арендатор"
                    endpoint="/api/renters"
                    :initial="initialRenter"
                    :disabled="signedFieldsLocked"
                    :error="errors.renterId"
                    @update:model-value="renterSelected"
                  />
                </div>
                <div :class="partyColumnClass">
                  <ReferenceSelect
                    id="contract-type"
                    v-model="form.contractTypeId"
                    label="Тип договора"
                    endpoint="/api/contract-types"
                    :initial="initialContractType"
                    :disabled="signedFieldsLocked"
                    :error="errors.contractTypeId || renewalTypeError"
                    @update:model-value="contractTypeSelected"
                    @created="rememberContractType"
                  />
                </div>
                <div class="col-12 col-md-4">
                  <TextInput
                    id="contract-square"
                    v-model="form.square"
                    inputmode="decimal"
                    label="Площадь помещения, м²"
                    :required="usesArea"
                    :disabled="!usesArea"
                    :readonly="disabled || lockedSpace"
                    :error="errors.square"
                    :validation-error="validationErrors.square"
                  />
                </div>
                <div class="col-12 col-md-4">
                  <TextInput
                    id="contract-num"
                    v-model="form.contractNum"
                    label="Номер договора"
                    required
                    :readonly="disabled"
                    :error="errors.contractNum"
                    :validation-error="validationErrors.contractNum"
                  />
                </div>
                <div class="col-12 col-md-4">
                  <TextInput
                    id="contract-start"
                    v-model="form.contractDate"
                    type="date"
                    label="Начало аренды"
                    required
                    :readonly="disabled"
                    :error="errors.contractDate"
                    :validation-error="validationErrors.contractDate"
                  />
                </div>
              </div>
              <fieldset class="mt-6">
                <legend class="hr-text contract-divider float-none mt-0 mb-6">
                  Стоимость
                </legend>
                <div class="row g-3">
                  <div class="col-12 col-md-4">
                    <TextInput
                      id="contract-monthly"
                      v-model="monthlyPayment"
                      inputmode="decimal"
                      :label="contractPaymentAmountLabels[form.paymentPeriod] + ', ₽'"
                      required
                      :readonly="signedFieldsLocked"
                      :error="errors.monthlyPayment"
                      :validation-error="validationErrors.monthlyPayment"
                    />
                  </div>
                  <div class="col-12 col-md-4 form-checkbox-field">
                    <label class="d-flex align-items-center gap-2 mb-0">
                      <input
                        v-model="securityMatchesMonthly"
                        type="checkbox"
                        class="form-check-input m-0"
                        :disabled="disabled"
                      />
                      <span class="form-check-label">
                        Обеспечительный платёж равен платежу за период
                      </span>
                    </label>
                  </div>
                  <div class="col-12 col-md-4">
                    <TextInput
                      id="contract-security"
                      v-model="form.securityPayment"
                      inputmode="decimal"
                      label="Обеспечительный платёж, ₽"
                      required
                      :disabled="disabled || securityMatchesMonthly"
                      :error="errors.securityPayment"
                      :validation-error="validationErrors.securityPayment"
                    />
                  </div>
                </div>
                <div class="row g-3 mt-1">
                  <div class="col-12 col-md-4">
                    <label class="form-label"
                           for="contract-utility-payment">
                      Оплата коммуналки
                    </label>
                    <select
                      id="contract-utility-payment"
                      v-model="utilityPayment"
                      class="form-select"
                      :class="{ 'is-invalid': errors.utilityPayment }"
                      :aria-invalid="!!errors.utilityPayment"
                      aria-describedby="contract-utility-payment-error"
                      :disabled="disabled || form.paymentPeriod !== 'month'"
                    >
                      <option
                        v-for="(label, value) in contractUtilityPaymentLabels"
                        :key="value"
                        :value="value"
                      >
                        {{ label }}
                      </option>
                    </select>
                    <div
                      v-if="errors.utilityPayment"
                      id="contract-utility-payment-error"
                      class="invalid-feedback"
                    >
                      {{ errors.utilityPayment }}
                    </div>
                  </div>
                  <div class="col-12 col-md-4 form-checkbox-field">
                    <label class="d-flex align-items-center gap-2 mb-0">
                      <input
                        v-model="form.hasHoliday"
                        type="checkbox"
                        class="form-check-input m-0"
                        :disabled="disabled || !creating"
                      />
                      <span class="form-check-label">
                        Предоставляются каникулы
                      </span>
                    </label>
                  </div>
                  <div class="col-12 col-md-4">
                    <TextInput
                      id="contract-holiday-until"
                      v-model="form.holidayUntil"
                      type="date"
                      label="Каникулы до"
                      :required="form.hasHoliday && creating"
                      :disabled="disabled || !creating || !form.hasHoliday"
                      :error="errors.holidayUntil"
                      :validation-error="validationErrors.holidayUntil"
                    />
                  </div>
                </div>
                <div class="row g-3 mt-1">
                  <div class="col-12 col-md-6 col-lg-4">
                    <label class="form-label"
                           for="contract-payment-order">
                      Порядок оплаты
                    </label>
                    <select
                      id="contract-payment-order"
                      v-model="form.paymentOrder"
                      class="form-select"
                      :class="{ 'is-invalid': errors.paymentOrder }"
                      :disabled="disabled"
                    >
                      <option v-for="(label, value) in contractPaymentOrderLabels"
                              :key="value"
                              :value="value">
                        {{ label }}
                      </option>
                    </select>
                    <div v-if="errors.paymentOrder"
                         class="invalid-feedback">
                      {{ errors.paymentOrder }}
                    </div>
                  </div>
                  <div class="col-12 col-md-6 col-lg-4">
                    <label class="form-label"
                           for="contract-payment-period">
                      Периодичность
                    </label>
                    <select
                      id="contract-payment-period"
                      v-model="form.paymentPeriod"
                      class="form-select"
                      :class="{ 'is-invalid': errors.paymentPeriod }"
                      :disabled="disabled || !creating"
                    >
                      <option v-for="(label, value) in contractPaymentPeriodLabels"
                              :key="value"
                              :value="value">
                        {{ label }}
                      </option>
                    </select>
                    <div v-if="errors.paymentPeriod"
                         class="invalid-feedback">
                      {{ errors.paymentPeriod }}
                    </div>
                  </div>
                  <div class="col-12 col-lg-4">
                    <IntInput
                      id="contract-payment-due-day"
                      class="contract-payment-day"
                      v-model="form.paymentDueDay"
                      label="Оплатить до"
                      maxlength="2"
                      :required="!form.paymentDueLastDay"
                      :disabled="disabled || form.paymentDueLastDay"
                      :error="errors.paymentDueDay"
                      :validation-error="validationErrors.paymentDueDay"
                    >
                      <template #prepend>
                        <label class="d-flex align-items-center gap-2 mb-0">
                          <input
                            v-model="form.paymentDueLastDay"
                            type="checkbox"
                            aria-label="Последнее число месяца"
                            class="form-check-input m-0 flex-shrink-0"
                            :disabled="disabled"
                          />
                          <span class="form-check-label">
                            Последнее
                          </span>
                        </label>
                      </template>
                      <template #append>
                        <span>
                          число месяца
                        </span>
                      </template>
                    </IntInput>
                  </div>
                </div>
              </fieldset>
              <fieldset class="mt-6">
                <legend class="hr-text contract-divider float-none mt-0 mb-6">
                  Пролонгация
                </legend>
                <div class="row g-3">
                  <div class="col-12 col-md-6 col-lg-3">
                    <TextInput
                      id="contract-end"
                      v-model="form.expiryDate"
                      type="date"
                      label="Окончание аренды"
                      required
                      :readonly="disabled"
                      :error="errors.expiryDate"
                      :validation-error="validationErrors.expiryDate"
                    />
                  </div>
                  <div class="col-12 col-md-6 col-lg-3 form-checkbox-field">
                    <label class="d-flex align-items-center gap-2 mb-0">
                      <input
                        v-model="form.indexationOnRenewal"
                        type="checkbox"
                        class="form-check-input m-0"
                        :disabled="disabled"
                      />
                      <span class="form-check-label">
                        Индексация при перезаключении
                      </span>
                    </label>
                  </div>
                  <div class="col-12 col-md-6 col-lg-3">
                    <TextInput
                      id="contract-increase-date"
                      v-model="scheduledIndexationDate"
                      type="date"
                      label="Дата индексации"
                      :disabled="disabled || form.indexationOnRenewal"
                      :required="!form.indexationOnRenewal && !!form.increasePercent"
                      :error="scheduledIndexationDateError"
                    />
                  </div>
                  <div class="col-12 col-md-6 col-lg-3">
                    <TextInput
                      id="contract-increase-percent"
                      v-model="form.increasePercent"
                      inputmode="decimal"
                      label="Индексация, %"
                      :readonly="disabled"
                      :required="!!scheduledIndexationDate"
                      :error="errors.increasePercent || validationErrors.increasePercent"
                    />
                  </div>
                </div>
              </fieldset>
              <fieldset class="mt-6">
                <legend class="hr-text contract-divider float-none mt-0 mb-6">
                  Статус
                </legend>
                <div class="row g-3">
                  <div class="col-12 col-md-6">
                    <TextInput
                      id="contract-space-name"
                      v-model="form.spaceName"
                      label="Название помещения"
                      :placeholder="generatedSpaceName"
                      :readonly="disabled || lockedSpace"
                      :validation-error="validationErrors.spaceName"
                      :error="errors.spaceName"
                    />
                  </div>
                  <div class="col-12 col-md-6 form-checkbox-field">
                    <label class="d-flex align-items-center gap-2 mb-0">
                      <input
                        id="contract-signed"
                        v-model="form.isSigned"
                        type="checkbox"
                        class="form-check-input m-0"
                        :disabled="disabled || record?.isSigned"
                        :aria-invalid="!!errors.isSigned"
                        :aria-describedby="signedErrorId"
                      />
                      <span class="form-check-label">
                        Договор подписан
                      </span>
                    </label>
                    <div
                      v-if="errors.isSigned"
                      id="contract-signed-error"
                      class="text-danger mt-1"
                      role="alert"
                    >
                      {{ errors.isSigned }}
                    </div>
                  </div>
                </div>
              </fieldset>
              <div class="d-flex flex-wrap gap-2 mt-3">
                <button
                  v-if="auth.canManageRentalRegistry"
                  type="submit"
                  class="btn btn-primary"
                  :disabled="!canSave"
                  :title="saveLabel"
                >
                  {{ saveLabel }}
                </button>
              </div>
            </div>
          </form>
        </div>
        <div
          v-if="record && activeTab === 'accruals'"
          id="contract-accruals-panel"
          role="tabpanel"
          aria-labelledby="contract-accruals-tab"
        >
          <ContractAccruals
            ref="accruals"
            :key="record.id"
            :contract-id="record.id"
            mobile-list
            :monthly-payment="record.monthlyPayment"
            :payment-period="record.paymentPeriod"
            :draft="!record.isSigned"
            @balance-change="updateSecurityBalance"
          />
        </div>
        <div
          v-if="record && activeTab === 'meters'"
          id="contract-meters-panel"
          role="tabpanel"
          aria-labelledby="contract-meters-tab"
        >
          <ContractMeters
            :key="record.space.id"
            ref="meters"
            :object-id="record.space.object.id"
            :space-id="record.space.id"
          />
        </div>
        <div
          v-if="record?.isSigned"
          v-show="activeTab === 'history'"
          id="contract-history-panel"
          role="tabpanel"
          aria-labelledby="contract-history-tab"
        >
          <ContractHistory
            ref="history"
            :contract-id="record.id"
          />
        </div>
      </div>
    </section>
    <section
      v-if="record && activeTab === 'main'"
      class="card mt-3"
    >
      <ContractFiles
        ref="attachments"
        :contract-id="record.id"
      />
    </section>
  </template>
  <ConfirmModal
    v-if="signingPreview"
    title="Подтверждение начисления"
    :message="signingMessage"
    :busy="saving"
    @confirm="confirmSigning"
    @cancel="cancelSigning"
  />
</template>

<style scoped>
.contract-heading-title {
  flex: 1 1 0;
}

.contract-heading-controls :deep(.btn) {
  inline-size: 7.5rem;
  block-size: 2.625rem;
  padding-block: .5rem;
}

.contract-divider {
  color: color-mix(in oklab, var(--tblr-blue) 36%, var(--tblr-secondary));
  --tblr-border-color: color-mix(in oklab, currentColor 55%, transparent);
}

.contract-divider::before,
.contract-divider::after {
  height: 0.5px;
}

:deep(.contract-payment-day) {
  flex: none;
  inline-size: calc(2ch + 1.5rem + 2 * var(--tblr-border-width));
  padding-inline: .75rem;
  text-align: center;
  font-variant-numeric: tabular-nums;
}
</style>
