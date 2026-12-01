export interface ContractFile {
  isDeleted?: boolean;
  id: number;
  name: string;
  sizeBytes: number;
  createdAt: string;
}

export interface ContractFileList {
  items: ContractFile[];
}
