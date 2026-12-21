export interface MeterAttachModalProps {
  id: string;
  utilityId: number;
  disabled?: boolean;
  install: (meterId: number) => Promise<void>;
}
