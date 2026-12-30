export interface PaymentFieldProps {
  id: string;
  disabled?: boolean;
  error?: string;
}

export interface PaymentDueDayProps extends PaymentFieldProps {
  optional?: boolean;
  validationError?: string;
}
