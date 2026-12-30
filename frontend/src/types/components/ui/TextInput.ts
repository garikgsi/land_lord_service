export interface IntInputProps extends TextInputProps {
  acceptValue?: (value: string) => boolean;
}

export interface TextInputProps {
  id: string;
  label: string;
  error?: string;
  validationError?: string;
  required?: boolean;
}
