export type Role = 'admin' | 'buyer' | 'viewer';

export type User = {
    id: number;
    name: string;
    email: string;
    role: Role;
    avatar?: string;
};

export type Auth = {
    user: User;
    /** Runs the service: may open the platform pages (companies). */
    isPlatformAdmin: boolean;
    can: {
        manageUsers: boolean;
        manageCategories: boolean;
        manageCertificateTypes: boolean;
        manageContractTypes: boolean;
        manageRatingCriteria: boolean;
        manageSettings: boolean;
        manageApiClients: boolean;
        viewAuditLog: boolean;
    };
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
