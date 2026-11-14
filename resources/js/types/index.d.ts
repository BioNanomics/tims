export interface User {
    id: number;
    name: string;
    email: string;
    email_verified_at?: string;
}

export type Theme = 'light' | 'dark' | 'system';

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
        isGlobalAdmin: boolean;
        theme: Theme | null;
    };
};

export * from './models';
