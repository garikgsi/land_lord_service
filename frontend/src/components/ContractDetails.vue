<script setup lang="ts">
import { entityColor } from '../store/colors';
import { computed } from 'vue';
import Badge from './ui/Badge.vue';
import DetailsGrid from './ui/DetailsGrid.vue';
import { contractPaymentAmountLabels, contractPaymentOrderLabels, contractPaymentPeriodLabels, contractStatusColors, contractStatusLabels, contractUtilityPaymentLabels } from '../store/contracts';
import { formatDate } from '../use/dateFormat';
import { formatRubles } from '../use/moneyFormat';
import type { ContractDetailsProps } from '../types/components/ContractDetails';
import type { DetailField } from '../types/components/ui/DetailsGrid';

const props = defineProps<ContractDetailsProps>();
const status = computed(() => contractStatusLabels[props.contract.status]);
const statusColor = computed(() => contractStatusColors[props.contract.status]);
const signedLabel = computed(() => (props.contract.isSigned ? 'Подписан' : 'Не подписан'));
const signedColor = computed(() => (props.contract.isSigned ? 'green' : 'secondary'));
const fields = computed<DetailField[]>(() => {
  const contract = props.contract;
  const landLordColor = entityColor(contract.landLord.color);

  return [
    { label: 'Номер', value: contract.contractNum },
    { label: 'Тип договора', value: contract.contractType.name },
    {
      label: 'Объект',
      value: contract.space.object.name,
      to: '/objects/' + contract.space.object.id,
      entityColor: landLordColor,
    },
    { label: 'Помещение', value: contract.space.name, to: '/spaces/' + contract.space.id, entityColor: landLordColor },
    ...(contract.contractType.usesArea
      ? [{ label: 'Площадь', value: contract.space.square.replace('.', ',') + ' м²' }]
      : []),
    {
      label: 'Арендодатель',
      value: contract.landLord.name,
      to: '/objects/land-lords/' + contract.landLord.id,
      entityColor: landLordColor,
    },
    { label: 'Арендатор', value: contract.renter.name, to: '/renters/' + contract.renter.id },
    { label: 'Начало аренды', value: formatDate(contract.contractDate) },
    { label: 'Окончание аренды', value: formatDate(contract.expiryDate) },
    {
      label: 'Дата аннулирования',
      value: contract.annulmentDate ? formatDate(contract.annulmentDate) : '—',
    },
    { label: 'Оплата коммуналки', value: contractUtilityPaymentLabels[contract.utilityPayment] },
    {
      label: contractPaymentAmountLabels[contract.paymentPeriod ?? 'month'],
      value: formatRubles(contract.monthlyPayment),
    },
    { label: 'Порядок оплаты', value: contractPaymentOrderLabels[contract.paymentOrder ?? 'advance'] },
    { label: 'Периодичность', value: contractPaymentPeriodLabels[contract.paymentPeriod ?? 'month'] },
    { label: 'Оплатить до', value: contract.paymentDueLastDay ? 'Последний день месяца' : String(contract.paymentDueDay ?? 5) },
    { label: 'Индексация при перезаключении', value: contract.indexationOnRenewal ? 'Да' : 'Нет' },
    { label: 'Обеспечительный платёж', value: formatRubles(contract.securityPayment) },
    {
      label: 'Дата индексации',
      value: contract.increaseDate ? formatDate(contract.increaseDate) : '—',
    },
    {
      label: 'Процент индексации',
      value:
        contract.increasePercent === null ? '—' : contract.increasePercent.replace('.', ',') + ' %',
    },
    {
      label: 'Последняя индексация',
      value: contract.lastIndexationDate ? formatDate(contract.lastIndexationDate) : '—',
    },
    {
      label: 'Период напоминания об индексации',
      value: contract.increaseIntervalMonths
        ? String(contract.increaseIntervalMonths) + ' мес.'
        : '—',
    },
    {
      label: 'Следующее напоминание',
      value: contract.nextIndexationReminderDate
        ? formatDate(contract.nextIndexationReminderDate)
        : '—',
    },
  ];
});
</script>

<template>
  <div class="d-flex flex-wrap gap-2 mb-3">
    <Badge :color="statusColor">
      {{ status }}
    </Badge>
    <Badge :color="signedColor">
      {{ signedLabel }}
    </Badge>
  </div>
  <DetailsGrid :fields="fields" />
</template>
