export interface ObjectTaxFile {
  id: number;
  name: string;
  sizeBytes: number | null;
  createdAt: string;
}

export interface ObjectTaxFileList {
  items: ObjectTaxFile[];
  canUpload: boolean;
}
