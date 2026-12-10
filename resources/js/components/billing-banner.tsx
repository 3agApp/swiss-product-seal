import { Link, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { formatDay } from '@/lib/format';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { show as billing } from '@/routes/organizations/billing';

/**
 * Reminds a distributor without a plan to choose one: gently while the
 * grace period lasts, plainly once the organization has gone read-only.
 */
export function BillingBanner() {
    const { billing: summary, currentOrganization } = usePage().props;
    const banner = summary?.banner;

    if (!banner || !currentOrganization) {
        return null;
    }

    const readOnly = banner.state === 'read_only';

    return (
        <div
            data-test="billing-banner"
            className={cn(
                'flex flex-wrap items-center justify-center gap-x-3 gap-y-1 px-4 py-2 text-sm',
                readOnly
                    ? 'bg-red-100 text-red-900 dark:bg-red-500/15 dark:text-red-200'
                    : 'bg-sky-100 text-sky-900 dark:bg-sky-500/15 dark:text-sky-200',
            )}
        >
            <span>
                {readOnly
                    ? t(
                          'Your organization is read-only until a plan is chosen. Nothing has been removed.',
                      )
                    : t('Choose a plan for your organization by :date.', {
                          date: formatDay(banner.graceEndsAt),
                      })}
            </span>
            {summary.canView ? (
                <Button size="sm" variant="outline" className="h-7" asChild>
                    <Link
                        href={billing(currentOrganization.slug)}
                        data-test="billing-banner-link"
                    >
                        {t('See plans')}
                    </Link>
                </Button>
            ) : (
                <span className="opacity-80">
                    {t('Ask the owner of your organization to choose one.')}
                </span>
            )}
        </div>
    );
}
