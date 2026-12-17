export interface AndroidSession {
  save(options: { value: string }): Promise<void>;
  read(): Promise<{ value?: string }>;
  clear(): Promise<void>;
  pushStatus(): Promise<{ configured: boolean; enabled: boolean }>;
}
