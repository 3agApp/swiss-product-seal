import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Flag, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import PrintPdfButton from '@/components/print-pdf-button';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatLocale, t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { edit } from '@/routes/products';
import { pdf } from '@/routes/products/label-batches';
import type { LabelUnitOverview, LabelUnitReport } from '@/types';

type Props = {
    product: { id: number; name: string };
    batch: {
        id: number;
        quantity: number;
        issuedFor: string;
        note: string | null;
        createdAt: string | null;
        createdBy: string | null;
        revokedAt: string | null;
    };
    summary: {
        checked: number;
        checks: number;
        unusual: number;
        reported: number;
    };
    unusualThreshold: number;
    units: LabelUnitOverview[];
};

type Filter = 'all' | 'checked' | 'unusual' | 'reported';

function onDay(timestamp: string | null, withTime = false): string {
    return timestamp
        ? new Date(timestamp).toLocaleString(formatLocale(), {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
              ...(withTime ? { hour: '2-digit', minute: '2-digit' } : {}),
          })
        : '—';
}

/**
 * How one run's labels are being checked.
 *
 * Every box in the run with how often its serial was checked and from how
 * many devices, most-checked first. A buyer checks a new box once or
 * twice; a serial checked far more often than that is a label that was
 * copied onto other boxes or handed round, and the run says where it went.
 */
export default function LabelBatchOverview({
    product,
    batch,
    summary,
    unusualThreshold,
    units,
}: Props) {
    const { currentOrganization } = usePage().props;
    const organizationSlug = currentOrganization?.slug ?? '';
    const [filter, setFilter] = useState<Filter>(
        summary.reported > 0
            ? 'reported'
            : summary.unusual > 0
              ? 'unusual'
              : 'all',
    );

    const shown = units.filter((unit) =>
        filter === 'reported'
            ? unit.reports.length > 0
            : filter === 'unusual'
              ? unit.checks >= unusualThreshold
              : filter === 'checked'
                ? unit.checks > 0
                : true,
    );

    return (
        <>
            <Head title={t('Labels for :name', { name: batch.issuedFor })} />

            <div className="workspace-page">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="page-heading">
                        <Button
                            variant="ghost"
                            size="sm"
                            className="-ml-2"
                            asChild
                        >
                            <Link href={edit([organizationSlug, product.id])}>
                                <ArrowLeft className="h-4 w-4" /> {product.name}
                            </Link>
                        </Button>
                        <h1 className="page-title break-words">
                            {t('Labels for :name', { name: batch.issuedFor })}
                        </h1>
                        <p className="text-muted-foreground text-sm">
                            {[
                                tc('1 box|:count boxes', batch.quantity),
                                batch.createdBy
                                    ? t('issued :date by :name', {
                                          date: onDay(batch.createdAt),
                                          name: batch.createdBy,
                                      })
                                    : t('issued :date', {
                                          date: onDay(batch.createdAt),
                                      }),
                                batch.revokedAt
                                    ? t('withdrawn :date', {
                                          date: onDay(batch.revokedAt),
                                      })
                                    : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                        {batch.note ? (
                            <p className="text-sm whitespace-pre-line">
                                {batch.note}
                            </p>
                        ) : null}
                    </div>

                    {batch.revokedAt ? null : (
                        <PrintPdfButton
                            url={
                                pdf([organizationSlug, product.id, batch.id])
                                    .url
                            }
                            data-test="label-batch-pdf"
                            variant="outline"
                            size="sm"
                        >
                            {t('Print labels')}
                        </PrintPdfButton>
                    )}
                </div>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                    <Stat label={t('Labels')} value={batch.quantity} />
                    <Stat
                        label={t('Checked at least once')}
                        value={summary.checked}
                        hint={t(':percent% of the run', {
                            percent: Math.round(
                                (summary.checked /
                                    Math.max(batch.quantity, 1)) *
                                    100,
                            ),
                        })}
                    />
                    <Stat label={t('Checks in total')} value={summary.checks} />
                    <Stat
                        label={t('Unusual')}
                        value={summary.unusual}
                        hint={t('Checked :count+ times', {
                            count: unusualThreshold,
                        })}
                        alarming={summary.unusual > 0}
                        testId="label-batch-unusual-count"
                    />
                    <Stat
                        label={t('Reported by buyers')}
                        value={summary.reported}
                        hint={t('Checks a buyer says were not theirs')}
                        alarming={summary.reported > 0}
                        testId="label-batch-reported-count"
                    />
                </div>

                {summary.unusual > 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-100"
                        data-test="label-batch-unusual-warning"
                    >
                        <TriangleAlert className="mt-0.5 h-4 w-4 shrink-0" />
                        <p>
                            {tc(
                                '1 serial in this run has been checked :threshold or more times. A buyer checks a new box once or twice, so this label has most likely been copied onto other boxes or passed around. Consider withdrawing the run and asking :name where these boxes went.|:count serials in this run have been checked :threshold or more times. A buyer checks a new box once or twice, so these labels have most likely been copied onto other boxes or passed around. Consider withdrawing the run and asking :name where these boxes went.',
                                summary.unusual,
                                {
                                    threshold: unusualThreshold,
                                    name: batch.issuedFor,
                                },
                            )}
                        </p>
                    </div>
                ) : null}

                <section className="workspace-panel overflow-hidden">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b p-4">
                        <h2 className="text-sm font-medium">{t('Serials')}</h2>
                        <div
                            className="bg-muted inline-flex rounded-lg p-0.5 text-xs"
                            role="tablist"
                        >
                            {(
                                [
                                    [
                                        'all',
                                        t('All (:count)', {
                                            count: units.length,
                                        }),
                                    ],
                                    [
                                        'checked',
                                        t('Checked (:count)', {
                                            count: summary.checked,
                                        }),
                                    ],
                                    [
                                        'unusual',
                                        t('Unusual (:count)', {
                                            count: summary.unusual,
                                        }),
                                    ],
                                    [
                                        'reported',
                                        t('Reported (:count)', {
                                            count: summary.reported,
                                        }),
                                    ],
                                ] as [Filter, string][]
                            ).map(([value, label]) => (
                                <button
                                    key={value}
                                    type="button"
                                    role="tab"
                                    aria-selected={filter === value}
                                    onClick={() => setFilter(value)}
                                    data-test={`label-filter-${value}`}
                                    className={cn(
                                        'rounded-md px-2.5 py-1 font-medium transition-colors',
                                        filter === value
                                            ? 'bg-background shadow-sm'
                                            : 'text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>
                    </div>

                    {shown.length > 0 ? (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="pl-4">
                                        {t('Serial')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Checks')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Devices')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Networks')}
                                    </TableHead>
                                    <TableHead>{t('First checked')}</TableHead>
                                    <TableHead className="pr-4">
                                        {t('Last checked')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shown.map((unit) => {
                                    const unusual =
                                        unit.checks >= unusualThreshold;
                                    const reported = unit.reports.length > 0;

                                    return (
                                        <TableRow
                                            key={unit.id}
                                            data-test="label-unit-row"
                                            data-unusual={unusual}
                                            data-reported={reported}
                                            className={cn(
                                                (unusual || reported) &&
                                                    'bg-red-50/60 dark:bg-red-500/5',
                                            )}
                                        >
                                            <TableCell className="pl-4 font-mono text-xs">
                                                <span
                                                    className={cn(
                                                        unit.revoked &&
                                                            'text-muted-foreground line-through',
                                                    )}
                                                >
                                                    {unit.serial}
                                                </span>
                                                {unusual ? (
                                                    <TriangleAlert
                                                        className="ml-2 inline h-3.5 w-3.5 text-red-600"
                                                        aria-label={t(
                                                            'Unusual',
                                                        )}
                                                    />
                                                ) : null}
                                                {reported ? (
                                                    <UnitReports
                                                        reports={unit.reports}
                                                    />
                                                ) : null}
                                            </TableCell>
                                            <TableCell
                                                className={cn(
                                                    'text-right tabular-nums',
                                                    unusual &&
                                                        'font-semibold text-red-700 dark:text-red-300',
                                                )}
                                            >
                                                {unit.checks}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {unit.devices}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {unit.networks}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground text-xs">
                                                {onDay(
                                                    unit.firstCheckedAt,
                                                    true,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground pr-4 text-xs">
                                                {onDay(
                                                    unit.lastCheckedAt,
                                                    true,
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    ) : (
                        <p
                            className="text-muted-foreground p-6 text-center text-sm"
                            data-test="label-units-empty"
                        >
                            {filter === 'reported'
                                ? t(
                                      'No buyer has reported a serial in this run.',
                                  )
                                : filter === 'unusual'
                                  ? t(
                                        'No serial in this run has been checked unusually often.',
                                    )
                                  : t(
                                        'No serial in this run has been checked yet.',
                                    )}
                        </p>
                    )}
                </section>
            </div>
        </>
    );
}

/**
 * What buyers said about one serial: that it had been checked before, and
 * not by them. What they wrote and how to reach them, if they said.
 */
function UnitReports({ reports }: { reports: LabelUnitReport[] }) {
    return (
        <div
            className="mt-2 space-y-1.5 font-sans"
            data-test="label-unit-reports"
        >
            <p className="inline-flex items-center gap-1 rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-medium text-red-800 dark:bg-red-500/20 dark:text-red-200">
                <Flag className="h-3 w-3" aria-hidden />
                {tc(
                    'Reported by 1 buyer|Reported by :count buyers',
                    reports.length,
                )}
            </p>
            {reports.map((report) => (
                <div
                    key={report.id}
                    className="text-muted-foreground max-w-md text-xs whitespace-normal"
                    data-test="label-unit-report"
                >
                    <span className="tabular-nums">
                        {onDay(report.createdAt, true)}
                    </span>
                    {report.message ? (
                        <p className="text-foreground mt-0.5 break-words whitespace-pre-line">
                            {report.message}
                        </p>
                    ) : null}
                    {report.contactEmail ? (
                        <a
                            href={`mailto:${report.contactEmail}`}
                            className="mt-0.5 inline-block underline"
                        >
                            {report.contactEmail}
                        </a>
                    ) : null}
                </div>
            ))}
        </div>
    );
}

function Stat({
    label,
    value,
    hint,
    alarming = false,
    testId,
}: {
    label: string;
    value: number;
    hint?: string;
    alarming?: boolean;
    testId?: string;
}) {
    return (
        <div
            className={cn(
                'workspace-panel space-y-1 p-4',
                alarming &&
                    'border-red-200 bg-red-50 dark:border-red-500/30 dark:bg-red-500/10',
            )}
            data-test={testId}
        >
            <p className="text-muted-foreground text-xs">{label}</p>
            <p
                className={cn(
                    'text-2xl font-semibold tabular-nums',
                    alarming && 'text-red-700 dark:text-red-300',
                )}
            >
                {value}
            </p>
            {hint ? (
                <p className="text-muted-foreground text-xs">{hint}</p>
            ) : null}
        </div>
    );
}
