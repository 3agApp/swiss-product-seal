import { Link, usePage } from '@inertiajs/react';
import { ArrowUpCircle } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { show as billing } from '@/routes/organizations/billing';
import type { PlanLimitKey } from '@/types/billing';

/**
 * Stands where an add button would be when the plan does not allow
 * another: says why, and points whoever can change the plan at it.
 */
export function PlanLimitNotice({ limit }: { limit: PlanLimitKey }) {
    const { billing: summary, currentOrganization } = usePage().props;
    const message = summary?.limitMessages[limit];

    if (!message || !currentOrganization) {
        return null;
    }

    return (
        <PlanLimitMessage
            limit={limit}
            message={message}
            organizationSlug={summary.canView ? currentOrganization.slug : null}
        />
    );
}

/**
 * The notice itself, for a page about an organization other than the
 * current one.
 */
export function PlanLimitMessage({
    limit,
    message,
    organizationSlug,
}: {
    limit: PlanLimitKey;
    message: string;
    organizationSlug: string | null;
}) {
    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-test={`plan-limit-${limit}`}
        >
            <span className="text-muted-foreground max-w-sm text-sm">
                {message}
            </span>
            {organizationSlug ? (
                <Button variant="outline" asChild>
                    <Link
                        href={billing(organizationSlug)}
                        data-test={`plan-limit-${limit}-upgrade`}
                    >
                        <ArrowUpCircle /> {t('See plans')}
                    </Link>
                </Button>
            ) : null}
        </div>
    );
}
