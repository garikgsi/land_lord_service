export interface LoginCredentials {
  email: string;
  password: string;
}

export interface AndroidPasswords {
  pick(): Promise<LoginCredentials | undefined>;
  save(credentials: LoginCredentials): Promise<void>;
}
