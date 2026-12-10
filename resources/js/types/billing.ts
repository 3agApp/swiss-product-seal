export type PlanLimitKey = 'products' | 'members' | 'serial_labels';

export type BillingBanner = {
    state: 'grace' | 'read_only';
    graceEndsAt: string | null;
};

export type BillingSummary = {
    banner: BillingBanner | null;
    limitMessages: Record<PlanLimitKey, string | null>;
    canView: boolean;
    canManage: boolean;
};

export type PlanUsage = {
    key: PlanLimitKey;
    label: string;
    used: number;
    max: number | null;
};

export type BillingPlan = {
    id: number;
    name: string;
    description: string | null;
    monthlyPrice: number | null;
    yearlyPrice: number | null;
    hasMonthly: boolean;
    hasYearly: boolean;
    limits: { key: PlanLimitKey; label: string; max: number | null }[];
    isCurrent: boolean;
};

export type BillingStanding = 'exempt' | 'subscribed' | 'grace' | 'read_only';

export type BillingSubscription = {
    status: string;
    interval: 'monthly' | 'yearly' | null;
    endsAt: string | null;
    onTrial: boolean;
    trialEndsAt: string | null;
};
