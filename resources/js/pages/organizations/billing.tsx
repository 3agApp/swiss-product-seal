import { Form, Head, usePoll } from '@inertiajs/react';
import {
    CheckCircle2,
    CreditCard,
    ExternalLink,
    Hourglass,
    Loader2,
    Lock,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatDay } from '@/lib/format';
import { formatLocale, t, tc, tk } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { edit, index } from '@/routes/organizations';
import { checkout, portal, show } from '@/routes/organizations/billing';
import type {
    BillingPlan,
    BillingStanding,
    BillingSubscription,
    PlanLimitKey,
    PlanUsage,
} from '@/types/billing';

type Interval = 'monthly' | 'yearly';

type Props = {
    organization: { id: number; name: string; slug: string };
    standing: BillingStanding;
    graceEndsAt: string | null;
    subscription: BillingSubscription | null;
    currentPlanName: string | null;
    usage: PlanUsage[];
    plans: BillingPlan[];
    currency: string;
    canManage: boolean;
    hasBillingAccount: boolean;
};

/**
 * How long to keep asking whether Stripe has reported the payment, after
 * coming back from Checkout. The webhook usually lands within seconds.
 */
const CONFIRMATION_POLLS = 20;

export default function OrganizationBilling({
    organization,
    standing,
    graceEndsAt,
    subscription,
    currentPlanName,
    usage,
    plans,
    currency,
    canManage,
    hasBillingAccount,
}: Props) {
    const [interval, setInterval] = useState<Interval>(
        subscription?.interval ?? 'monthly',
    );

    const returnedFromCheckout =
        typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('checkout');

    const confirming =
        returnedFromCheckout === 'success' && standing !== 'subscribed';

    const [polls, setPolls] = useState(0);
    const { start, stop } = usePoll(
        3000,
        {
            only: [
                'standing',
                'subscription',
                'currentPlanName',
                'usage',
                'plans',
                'billing',
            ],
            onFinish: () => setPolls((count) => count + 1),
        },
        { autoStart: false },
    );

    useEffect(() => {
        if (confirming && polls < CONFIRMATION_POLLS) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [confirming, polls, start, stop]);

    const formatPrice = (cents: number) =>
        new Intl.NumberFormat(formatLocale(), {
            style: 'currency',
            currency,
        }).format(cents / 100);

    const offersYearly = plans.some((plan) => plan.hasYearly);

    return (
        <>
            <Head title={t('Billing')} />

            <div className="space-y-8">
                <div className="space-y-2">
                    <Heading title={t('Plan and billing')} />
                    <p className="text-muted-foreground text-sm">
                        {t(
                            'Your plan sets how many products and team members your organization can have.',
                        )}
                    </p>
                </div>

                {returnedFromCheckout === 'success' ? (
                    confirming ? (
                        <Alert data-test="billing-confirming">
                            <Loader2 className="animate-spin" />
                            <AlertTitle>
                                {t('Confirming your payment…')}
                            </AlertTitle>
                            <AlertDescription>
                                {polls < CONFIRMATION_POLLS
                                    ? t(
                                          'This takes a few seconds. You can leave this page; your plan starts as soon as Stripe confirms the payment.',
                                      )
                                    : t(
                                          'Stripe has not confirmed the payment yet. Reload this page in a minute.',
                                      )}
                            </AlertDescription>
                        </Alert>
                    ) : (
                        <Alert data-test="billing-confirmed">
                            <CheckCircle2 />
                            <AlertTitle>
                                {t('Thank you. Your plan is active.')}
                            </AlertTitle>
                        </Alert>
                    )
                ) : null}

                {returnedFromCheckout === 'cancelled' ? (
                    <Alert>
                        <AlertTitle>{t('Payment cancelled')}</AlertTitle>
                        <AlertDescription>
                            {t(
                                'Nothing was charged. Choose a plan whenever you are ready.',
                            )}
                        </AlertDescription>
                    </Alert>
                ) : null}

                <StandingSummary
                    standing={standing}
                    graceEndsAt={graceEndsAt}
                    subscription={subscription}
                    currentPlanName={currentPlanName}
                    canManage={canManage}
                    hasBillingAccount={hasBillingAccount}
                    slug={organization.slug}
                />

                <section className="space-y-4">
                    <Heading variant="small" title={t('Usage')} />
                    <div className="grid gap-4 sm:grid-cols-2">
                        {usage.map((item) => (
                            <UsageBar
                                key={item.key}
                                usage={item}
                                readOnly={standing === 'read_only'}
                            />
                        ))}
                    </div>
                </section>

                {standing !== 'exempt' ? (
                    <section className="space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <Heading variant="small" title={t('Plans')} />
                            {offersYearly ? (
                                <ToggleGroup
                                    type="single"
                                    variant="outline"
                                    size="sm"
                                    value={interval}
                                    onValueChange={(value) =>
                                        value && setInterval(value as Interval)
                                    }
                                    aria-label={t('Billing interval')}
                                >
                                    <ToggleGroupItem
                                        value="monthly"
                                        data-test="billing-interval-monthly"
                                    >
                                        {t('Monthly')}
                                    </ToggleGroupItem>
                                    <ToggleGroupItem
                                        value="yearly"
                                        data-test="billing-interval-yearly"
                                    >
                                        {t('Yearly')}
                                    </ToggleGroupItem>
                                </ToggleGroup>
                            ) : null}
                        </div>

                        {plans.length === 0 ? (
                            <p className="text-muted-foreground text-sm">
                                {t(
                                    'No plans are on offer yet. Please check back soon.',
                                )}
                            </p>
                        ) : (
                            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                                {plans.map((plan) => (
                                    <PlanCard
                                        key={plan.id}
                                        plan={plan}
                                        interval={interval}
                                        formatPrice={formatPrice}
                                        slug={organization.slug}
                                        canSubscribe={
                                            canManage && subscription === null
                                        }
                                    />
                                ))}
                            </div>
                        )}

                        {!canManage ? (
                            <p className="text-muted-foreground text-sm">
                                {t(
                                    'Only the owner of the organization can choose or change the plan.',
                                )}
                            </p>
                        ) : null}
                    </section>
                ) : null}
            </div>
        </>
    );
}

function StandingSummary({
    standing,
    graceEndsAt,
    subscription,
    currentPlanName,
    canManage,
    hasBillingAccount,
    slug,
}: {
    standing: BillingStanding;
    graceEndsAt: string | null;
    subscription: BillingSubscription | null;
    currentPlanName: string | null;
    canManage: boolean;
    hasBillingAccount: boolean;
    slug: string;
}) {
    const manageButton =
        canManage && hasBillingAccount ? (
            <Button variant="outline" asChild>
                <a href={portal.url(slug)} data-test="billing-portal">
                    <ExternalLink />
                    {t('Manage billing')}
                </a>
            </Button>
        ) : null;

    if (standing === 'exempt') {
        return (
            <Alert data-test="billing-standing">
                <CheckCircle2 />
                <AlertTitle>{t('No plan needed')}</AlertTitle>
                <AlertDescription>
                    {t(
                        'Your organization is exempt from billing and has no limits.',
                    )}
                </AlertDescription>
            </Alert>
        );
    }

    if (standing === 'subscribed' && subscription !== null) {
        return (
            <div
                className="flex flex-wrap items-center justify-between gap-4 rounded-lg border p-4"
                data-test="billing-standing"
            >
                <div className="space-y-1">
                    <div className="flex items-center gap-2">
                        <CreditCard className="text-muted-foreground size-4" />
                        <span className="font-medium">
                            {currentPlanName ?? t('Current plan')}
                        </span>
                        {subscription.interval ? (
                            <Badge variant="secondary">
                                {subscription.interval === 'yearly'
                                    ? t('Yearly')
                                    : t('Monthly')}
                            </Badge>
                        ) : null}
                    </div>
                    {subscription.endsAt ? (
                        <p className="text-muted-foreground text-sm">
                            {t('Cancelled. Your plan runs until :date.', {
                                date: formatDay(subscription.endsAt),
                            })}
                        </p>
                    ) : subscription.onTrial && subscription.trialEndsAt ? (
                        <p className="text-muted-foreground text-sm">
                            {t('Trial until :date.', {
                                date: formatDay(subscription.trialEndsAt),
                            })}
                        </p>
                    ) : null}
                </div>
                {manageButton}
            </div>
        );
    }

    if (standing === 'grace') {
        return (
            <Alert data-test="billing-standing">
                <Hourglass />
                <AlertTitle>
                    {t('Choose a plan by :date', {
                        date: formatDay(graceEndsAt),
                    })}
                </AlertTitle>
                <AlertDescription>
                    {t(
                        'Until then your organization works without limits. After that it becomes read-only until a plan is chosen.',
                    )}
                </AlertDescription>
            </Alert>
        );
    }

    return (
        <Alert variant="destructive" data-test="billing-standing">
            <Lock />
            <AlertTitle>{t('Your organization is read-only')}</AlertTitle>
            <AlertDescription>
                <p>
                    {t(
                        'You can still view and edit everything, and your public product pages stay online. Choose a plan to add products and team members again.',
                    )}
                </p>
                {manageButton}
            </AlertDescription>
        </Alert>
    );
}

function UsageBar({
    usage,
    readOnly,
}: {
    usage: PlanUsage;
    readOnly: boolean;
}) {
    /**
     * Without a plan the ceiling is nothing at all, which reads as "2 of 0".
     * What is already there is kept, so the count is shown on its own.
     */
    const percentage =
        readOnly || usage.max === null
            ? 0
            : usage.max === 0
              ? 100
              : Math.min(100, Math.round((usage.used / usage.max) * 100));
    const full = !readOnly && usage.max !== null && usage.used >= usage.max;

    return (
        <div
            className="space-y-2 rounded-lg border p-4"
            data-test={`billing-usage-${usage.key}`}
        >
            <div className="flex items-baseline justify-between gap-2 text-sm">
                <span className="font-medium">{usage.label}</span>
                <span className="text-muted-foreground tabular-nums">
                    {readOnly
                        ? t(':used (no plan yet)', { used: usage.used })
                        : usage.max === null
                          ? t(':used (no limit)', { used: usage.used })
                          : t(':used of :max', {
                                used: usage.used,
                                max: usage.max,
                            })}
                </span>
            </div>
            <div className="bg-muted h-2 overflow-hidden rounded-full">
                <div
                    className={cn(
                        'h-full rounded-full transition-all',
                        full ? 'bg-destructive' : 'bg-primary',
                    )}
                    style={{ width: `${percentage}%` }}
                />
            </div>
        </div>
    );
}

/**
 * What a plan allows of one thing, as a whole sentence so each language can
 * word it its own way.
 */
function describeLimit(key: PlanLimitKey, max: number | null): string {
    if (key === 'members') {
        return max === null
            ? t('Unlimited team members')
            : tc(':count team member|:count team members', max);
    }

    if (key === 'serial_labels') {
        return max === null
            ? t('Unlimited serialised labels')
            : tc(
                  ':count serialised label a month|:count serialised labels a month',
                  max,
              );
    }

    return max === null
        ? t('Unlimited products')
        : tc(':count product|:count products', max);
}

function PlanCard({
    plan,
    interval,
    formatPrice,
    slug,
    canSubscribe,
}: {
    plan: BillingPlan;
    interval: Interval;
    formatPrice: (cents: number) => string;
    slug: string;
    canSubscribe: boolean;
}) {
    const sold = interval === 'yearly' ? plan.hasYearly : plan.hasMonthly;
    const price = interval === 'yearly' ? plan.yearlyPrice : plan.monthlyPrice;

    return (
        <div
            className={cn(
                'flex flex-col gap-4 rounded-lg border p-5',
                plan.isCurrent && 'border-primary ring-primary/20 ring-2',
            )}
            data-test={`billing-plan-${plan.id}`}
        >
            <div className="space-y-1">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="font-semibold">{plan.name}</h3>
                    {plan.isCurrent ? <Badge>{t('Current plan')}</Badge> : null}
                </div>
                {plan.description ? (
                    <p className="text-muted-foreground text-sm">
                        {plan.description}
                    </p>
                ) : null}
            </div>

            <div className="text-2xl font-semibold tabular-nums">
                {sold && price !== null ? (
                    <>
                        {formatPrice(price)}
                        <span className="text-muted-foreground text-sm font-normal">
                            {' '}
                            {interval === 'yearly' ? t('/ year') : t('/ month')}
                        </span>
                    </>
                ) : (
                    <span className="text-muted-foreground text-base font-normal">
                        {interval === 'yearly'
                            ? t('Not available yearly')
                            : t('Not available monthly')}
                    </span>
                )}
            </div>

            <ul className="space-y-1 text-sm">
                {plan.limits.map((limit) => (
                    <li key={limit.key} className="flex items-center gap-2">
                        <CheckCircle2 className="size-4 text-emerald-600" />
                        {describeLimit(limit.key, limit.max)}
                    </li>
                ))}
            </ul>

            {canSubscribe && sold ? (
                <Form {...checkout.form(slug)} className="mt-auto">
                    {({ processing }) => (
                        <>
                            <input type="hidden" name="plan" value={plan.id} />
                            <input
                                type="hidden"
                                name="interval"
                                value={interval}
                            />
                            <Button
                                type="submit"
                                className="w-full"
                                disabled={processing}
                                data-test={`billing-choose-${plan.id}`}
                            >
                                {processing ? (
                                    <Loader2 className="animate-spin" />
                                ) : null}
                                {t('Choose :plan', { plan: plan.name })}
                            </Button>
                        </>
                    )}
                </Form>
            ) : null}
        </div>
    );
}

OrganizationBilling.layout = (props: Props) => ({
    breadcrumbs: [
        {
            title: tk('Organizations'),
            href: index(),
        },
        {
            title: props.organization.name,
            href: edit(props.organization.slug),
        },
        {
            title: tk('Billing'),
            href: show(props.organization.slug),
        },
    ],
});
