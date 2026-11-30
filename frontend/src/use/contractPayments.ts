import { computed, ref } from 'vue';
import type { ContractDraft } from '../types/forms/Contract';
import { compareDecimal } from './decimal.ts';

export default function useContractPayments(
  form: Pick<ContractDraft, 'monthlyPayment' | 'securityPayment'>,
) {
  const linked = ref(true);
  const monthlyPayment = computed({
    get: () => form.monthlyPayment,
    set(value: string) {
      form.monthlyPayment = value;

      if (linked.value) form.securityPayment = value;
    },
  });
  const securityMatchesMonthly = computed({
    get: () => linked.value,
    set(value: boolean) {
      linked.value = value;

      if (value) form.securityPayment = form.monthlyPayment;
    },
  });

  function loadPayments(monthly: string, security: string = monthly) {
    form.monthlyPayment = monthly;
    form.securityPayment = security;
    securityMatchesMonthly.value = compareDecimal(monthly, security) === 0;
  }

  return { monthlyPayment, securityMatchesMonthly, loadPayments };
}
