import { Form } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { store } from '@/routes/products/versions';

type Props = {
    organizationSlug: string;
    /** The version the new one is copied from: the one on the page. */
    productId: number;
    productName: string;
    /**
     * What the product on the page is called as a version, or null when it
     * has never been named -- which is when the dialog asks.
     */
    currentVersionLabel: string | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

/**
 * Add a version of the product, copied from the one on the page.
 *
 * Everything is copied except the barcode and article numbers, which a new
 * version has its own of. The papers are shared rather than copied, so the
 * ones that still hold are renewed once for both versions.
 */
export default function AddProductVersionModal({
    organizationSlug,
    productId,
    productName,
    currentVersionLabel,
    open,
    onOpenChange,
}: Props) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <Form
                    key={String(open)}
                    {...store.form([organizationSlug, productId])}
                    className="space-y-6"
                    onSuccess={() => onOpenChange(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>{t('Add a version')}</DialogTitle>
                                <DialogDescription>
                                    {t(
                                        'The new version starts as a copy of :name. Its documents are shared with this version, so a document that still applies is kept up to date once for both. Remove or replace the ones that differ.',
                                        { name: productName },
                                    )}
                                </DialogDescription>
                            </DialogHeader>

                            {currentVersionLabel === null ? (
                                <div className="grid gap-2">
                                    <Label htmlFor="current-version-label">
                                        {t('This version is called')}
                                    </Label>
                                    <Input
                                        id="current-version-label"
                                        name="current_version_label"
                                        data-test="current-version-label"
                                        placeholder={t('v1 (2024)')}
                                        maxLength={100}
                                        autoComplete="off"
                                        autoFocus
                                        required
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        {t(
                                            'The version :name is now, so the two can be told apart.',
                                            { name: productName },
                                        )}
                                    </p>
                                    <InputError
                                        message={errors.current_version_label}
                                    />
                                </div>
                            ) : null}

                            <div className="grid gap-2">
                                <Label htmlFor="version-label">
                                    {t('New version is called')}
                                </Label>
                                <Input
                                    id="version-label"
                                    name="version_label"
                                    data-test="version-label"
                                    placeholder={t('v2 (2025)')}
                                    maxLength={100}
                                    autoComplete="off"
                                    autoFocus={currentVersionLabel !== null}
                                    required
                                />
                                <p className="text-muted-foreground text-xs">
                                    {t(
                                        'The barcode and article numbers are left empty: each version has its own.',
                                    )}
                                </p>
                                <InputError message={errors.version_label} />
                            </div>

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="secondary">
                                        {t('Cancel')}
                                    </Button>
                                </DialogClose>

                                <Button
                                    type="submit"
                                    data-test="create-version"
                                    disabled={processing}
                                >
                                    {t('Create version')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
