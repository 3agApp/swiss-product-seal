import { Link } from '@inertiajs/react';
import { Layers, Plus } from 'lucide-react';
import { useState } from 'react';
import AddProductVersionModal from '@/components/add-product-version-modal';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { edit } from '@/routes/products';
import type { ProductVersion } from '@/types';

type Props = {
    organizationSlug: string;
    productId: number;
    productName: string;
    /** What the product on the page is called as a version, if anything. */
    currentVersionLabel: string | null;
    versions: ProductVersion[];
    canAddVersion: boolean;
};

/**
 * The versions of the product, beside its name: one pill per version, the
 * one on the page marked, and a way to add the next.
 *
 * Each version has its own documents, review and seal, so stepping to
 * another opens its own page rather than filtering this one.
 */
export default function ProductVersionsSwitcher({
    organizationSlug,
    productId,
    productName,
    currentVersionLabel,
    versions,
    canAddVersion,
}: Props) {
    const [adding, setAdding] = useState(false);

    if (versions.length === 0 && !canAddVersion) {
        return null;
    }

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-test="product-versions"
        >
            {versions.length > 0 ? (
                <>
                    <span className="text-muted-foreground flex items-center gap-1.5 text-sm">
                        <Layers className="h-4 w-4" aria-hidden />
                        {t('Versions')}
                    </span>
                    <nav
                        aria-label={t('Versions')}
                        className="flex flex-wrap gap-1.5"
                    >
                        {versions.map((version) => (
                            <Link
                                key={version.id}
                                href={edit([organizationSlug, version.id])}
                                aria-current={
                                    version.is_current ? 'page' : undefined
                                }
                                title={version.review_status_label}
                                data-test={`product-version-${version.id}`}
                                className={cn(
                                    'rounded-full border px-3 py-0.5 text-sm transition-colors',
                                    version.is_current
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'hover:bg-accent text-foreground',
                                )}
                            >
                                {version.label}
                            </Link>
                        ))}
                    </nav>
                </>
            ) : null}

            {canAddVersion ? (
                <>
                    <Button
                        variant="ghost"
                        size="sm"
                        data-test="add-product-version"
                        onClick={() => setAdding(true)}
                    >
                        <Plus className="h-4 w-4" /> {t('Add version')}
                    </Button>
                    <AddProductVersionModal
                        organizationSlug={organizationSlug}
                        productId={productId}
                        productName={productName}
                        currentVersionLabel={currentVersionLabel}
                        open={adding}
                        onOpenChange={setAdding}
                    />
                </>
            ) : null}
        </div>
    );
}
